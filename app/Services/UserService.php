<?php

namespace App\Services;

use App\Enums\UserApprovalStatus;
use App\Helpers\ConfigHelper;
use App\Models\Company;
use App\Models\User;
use App\Traits\HasDynamicLike;
use App\Traits\SortsQuery;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserService
{
    use HasDynamicLike, SortsQuery;

    public function getFilteredUsers(
        ?string $search = null,
        ?string $roleFilter = null,
        ?string $isActive = null,
        ?string $approvalStatus = null,
        int $perPage = 15,
        ?string $sortField = null,
        string $sortDir = 'asc'
    ): LengthAwarePaginator {
        $query = User::with(['roles', 'company']);

        if ($search) {
            $operator = $this->getLikeOperator();
            $query->where(function ($q) use ($search, $operator) {
                $q->where('name', $operator, "%{$search}%")
                    ->orWhere('email', $operator, "%{$search}%")
                    ->orWhere('phone', $operator, "%{$search}%")
                    ->orWhere('position', $operator, "%{$search}%");
            });
        }

        if ($roleFilter) {
            $query->role($roleFilter);
        }

        if ($isActive !== null && $isActive !== '') {
            $query->where('is_active', $isActive === '1');
        }

        if ($approvalStatus !== null && $approvalStatus !== '') {
            $query->where('approval_status', $approvalStatus);
        }

        $sortable = [
            'name' => 'users.name',
            'email' => 'users.email',
            'company' => '('.Company::select('name')->whereColumn('companies.id', 'users.company_id')->limit(1)->toSql().')',
            // CASE mengurutkan mengikuti urutan workflow enum (pending ->
            // approved -> rejected), bukan alfabet nilai kolom.
            'approval_status' => 'CASE users.approval_status '.collect(UserApprovalStatus::cases())
                ->map(fn ($s, $i) => "WHEN '{$s->value}' THEN {$i}")
                ->implode(' ').' ELSE '.count(UserApprovalStatus::cases()).' END',
            'is_active' => 'users.is_active',
        ];

        $this->applySorting($query, $sortable, $sortField, $sortDir, 'name', 'asc', 'users.id');

        return $query->paginate($perPage);
    }

    public function create(array $data, array $roles): User
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'company_id' => $data['company_id'] ?? null,
            'phone' => $data['phone'] ?? null,
            'position' => $data['position'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'approval_status' => UserApprovalStatus::Approved,
            'email_verified_at' => now(),
        ]);

        $user->syncRoles($roles);

        return $user;
    }

    public function update(User $user, array $data, array $roles): User
    {
        $updateData = [
            'name' => $data['name'],
            'email' => $data['email'],
            'company_id' => $data['company_id'] ?? null,
            'phone' => $data['phone'] ?? null,
            'position' => $data['position'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];

        if (! empty($data['password'])) {
            $updateData['password'] = Hash::make($data['password']);
        }

        $user->update($updateData);
        $user->syncRoles($roles);

        if (! $user->is_active) {
            $this->invalidateSessions($user);
        }

        return $user;
    }

    public function delete(User $user): void
    {
        DB::transaction(function () use ($user) {
            // Bersihkan artefak tanpa FK cascade agar tak ada baris orphan:
            // pivot role/permission (spatie), sessions & password_reset_tokens.
            $user->syncRoles([]);
            $user->syncPermissions([]);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();

            $user->delete();
        });
    }

    public function approveUser(User $user, User $approver): User
    {
        if ($user->approval_status !== UserApprovalStatus::Pending) {
            throw new \DomainException('Hanya user dengan status menunggu approval yang dapat disetujui.');
        }

        $user = DB::transaction(function () use ($user, $approver) {
            $user->update([
                'approval_status' => UserApprovalStatus::Approved,
                'is_active' => true,
                'approved_at' => now(),
                'approved_by' => $approver->id,
                'rejected_at' => null,
                'rejected_by' => null,
                'rejection_reason' => null,
            ]);

            // Assign default role jika user belum punya role
            if ($user->roles->isEmpty()) {
                $user->assignRole(ConfigHelper::getDefaultRegistrationRole());
            }

            return $user;
        });

        // Kirim email verifikasi SETELAH transaction commit (async via queue).
        // Link verifikasi butuh login, jadi wajib tunggu akun aktif di DB dulu.
        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return $user;
    }

    public function rejectUser(User $user, User $rejecter, string $reason): User
    {
        if ($user->approval_status !== UserApprovalStatus::Pending) {
            throw new \DomainException('Hanya user dengan status menunggu approval yang dapat ditolak.');
        }

        return DB::transaction(function () use ($user, $rejecter, $reason) {
            $user->update([
                'approval_status' => UserApprovalStatus::Rejected,
                'is_active' => false,
                'rejected_at' => now(),
                'rejected_by' => $rejecter->id,
                'rejection_reason' => $reason,
                'approved_at' => null,
                'approved_by' => null,
            ]);

            $this->invalidateSessions($user);

            return $user;
        });
    }

    public function getPendingApprovalCount(): int
    {
        return User::pendingApproval()->count();
    }

    public function toggleActive(User $user): User
    {
        $user->update(['is_active' => ! $user->is_active]);

        if (! $user->is_active) {
            $this->invalidateSessions($user);
        }

        return $user;
    }

    public function resetPassword(User $user, string $newPassword): void
    {
        $user->update(['password' => Hash::make($newPassword)]);
    }

    public function isSelf(int $userId): bool
    {
        return $userId === (int) auth()->id();
    }

    private function invalidateSessions(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }
}
