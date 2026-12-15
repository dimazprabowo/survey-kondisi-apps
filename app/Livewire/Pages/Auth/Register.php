<?php

namespace App\Livewire\Pages\Auth;

use App\Enums\UserApprovalStatus;
use App\Helpers\ConfigHelper;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Register extends Component
{
    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    public function register(): void
    {
        if (! ConfigHelper::isRegistrationOpen()) {
            $this->dispatch('notify',
                type: 'error',
                message: ConfigHelper::getRegistrationClosedMessage()
            );
            $this->redirect(route('login'), navigate: true);

            return;
        }

        try {
            $validated = $this->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
                'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
            ]);

            $requiresApproval = ConfigHelper::isRegistrationApprovalRequired();
            $defaultRole = ConfigHelper::getDefaultRegistrationRole();

            if ($requiresApproval) {
                // User pending approval — tidak auto-login, tidak assign role, tidak kirim email verifikasi dulu.
                // Email verifikasi akan dikirim setelah admin menyetujui pendaftaran (lihat UserService::approveUser).
                DB::transaction(fn () => User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                    'is_active' => false,
                    'approval_status' => UserApprovalStatus::Pending->value,
                ]));

                $this->dispatch('notify',
                    type: 'success',
                    message: 'Pendaftaran berhasil! Akun Anda menunggu approval dari administrator. Anda akan mendapat email verifikasi setelah akun disetujui.'
                );
                $this->redirect(route('login'), navigate: true);

                return;
            }

            // Buat akun + role dalam SATU transaksi, lalu login. Email
            // verifikasi dikirim SETELAH commit — bila SMTP gagal, akun
            // tetap utuh (bukan "orphan" yang memblokir daftar ulang via
            // error 'email sudah terdaftar').
            $user = DB::transaction(function () use ($validated, $defaultRole) {
                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                    'is_active' => true,
                    'approval_status' => UserApprovalStatus::Approved->value,
                ]);

                $user->assignRole($defaultRole);

                return $user;
            });

            Auth::login($user);

            try {
                event(new Registered($user));

                $this->dispatch('notify',
                    type: 'success',
                    message: 'Pendaftaran berhasil! Email verifikasi telah dikirim.'
                );
            } catch (\Throwable $e) {
                Log::warning('Gagal mengirim email verifikasi setelah registrasi', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);

                $this->dispatch('notify',
                    type: 'warning',
                    message: 'Akun berhasil dibuat, namun email verifikasi gagal dikirim. Gunakan tombol kirim ulang pada halaman verifikasi email.'
                );
            }

            $this->redirect(route('dashboard', absolute: false), navigate: true);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->dispatch('notify',
                type: 'error',
                message: 'Terjadi kesalahan saat mendaftar. Silakan coba lagi.'
            );
        }
    }

    public function render()
    {
        return view('livewire.pages.auth.register');
    }
}
