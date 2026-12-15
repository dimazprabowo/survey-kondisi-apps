<?php

namespace Tests\Feature;

use App\Enums\UserApprovalStatus;
use App\Models\SystemConfiguration;
use App\Models\User;
use App\Services\SocialAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Two\User as SocialiteUser;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SocialAuthServiceTest extends TestCase
{
    use RefreshDatabase;

    private SocialAuthService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['name' => 'user']);
        $this->service = app(SocialAuthService::class);
    }

    private function googleUser(array $overrides = [], bool $emailVerified = true): SocialiteUser
    {
        $user = new SocialiteUser;
        $user->setRaw(['email_verified' => $emailVerified]);
        $user->map(array_merge([
            'id' => 'google-123',
            'name' => 'Google User',
            'email' => 'google@example.com',
            'nickname' => 'googleuser',
            'avatar' => null,
        ], $overrides));

        return $user;
    }

    private function openRegistration(bool $requiresApproval): void
    {
        SystemConfiguration::set('registration.deadline', now()->addDays(7)->toDateTimeString(), 'general', 'datetime');
        SystemConfiguration::set('registration.requires_approval', $requiresApproval);
        SystemConfiguration::set('registration.default_role', 'user');
    }

    public function test_google_login_does_not_create_account_on_login_intent(): void
    {
        $this->openRegistration(requiresApproval: false);

        $user = $this->service->resolveGoogleUser($this->googleUser());

        $this->assertNull($user);
        $this->assertSame(0, User::count());
    }

    public function test_google_register_creates_approved_user_when_approval_not_required(): void
    {
        $this->openRegistration(requiresApproval: false);

        $user = $this->service->resolveGoogleUser($this->googleUser(), registerIntent: true);

        $this->assertNotNull($user);
        $this->assertSame('google@example.com', $user->email);
        $this->assertSame('google-123', $user->google_id);
        $this->assertTrue($user->is_active);
        $this->assertSame(UserApprovalStatus::Approved, $user->approval_status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('user'));
    }

    public function test_google_register_creates_pending_user_when_approval_required(): void
    {
        $this->openRegistration(requiresApproval: true);

        $user = $this->service->resolveGoogleUser($this->googleUser(), registerIntent: true);

        $this->assertNotNull($user);
        $this->assertFalse($user->is_active);
        $this->assertSame(UserApprovalStatus::Pending, $user->approval_status);
        $this->assertEmpty($user->getRoleNames());
    }

    public function test_google_register_returns_null_when_registration_closed(): void
    {
        // No registration.deadline config => registration closed
        $user = $this->service->resolveGoogleUser($this->googleUser(), registerIntent: true);

        $this->assertNull($user);
        $this->assertSame(0, User::count());
    }

    public function test_google_login_links_existing_user_by_email(): void
    {
        $existing = User::factory()->create([
            'email' => 'google@example.com',
            'google_id' => null,
            'email_verified_at' => null,
            'is_active' => true,
        ]);
        $existing->assignRole('user');

        $user = $this->service->resolveGoogleUser($this->googleUser(['name' => 'New Name']));

        $this->assertSame($existing->id, $user->id);
        $this->assertSame('google-123', $user->google_id);
        $this->assertSame('New Name', $user->name);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_google_register_resolves_existing_user_instead_of_creating(): void
    {
        $this->openRegistration(requiresApproval: false);
        $existing = User::factory()->create([
            'email' => 'google@example.com',
            'is_active' => true,
        ]);
        $existing->assignRole('user');

        $user = $this->service->resolveGoogleUser($this->googleUser(), registerIntent: true);

        $this->assertSame($existing->id, $user->id);
        $this->assertSame(1, User::count());
    }

    public function test_google_login_finds_existing_user_by_google_id(): void
    {
        $existing = User::factory()->create([
            'email' => 'old-email@example.com',
            'google_id' => 'google-123',
            'is_active' => true,
        ]);
        $existing->assignRole('user');

        $user = $this->service->resolveGoogleUser($this->googleUser());

        $this->assertSame($existing->id, $user->id);
    }

    public function test_google_register_does_not_verify_unverified_google_email(): void
    {
        $this->openRegistration(requiresApproval: false);

        $user = $this->service->resolveGoogleUser($this->googleUser(emailVerified: false), registerIntent: true);

        $this->assertNotNull($user);
        $this->assertNull($user->email_verified_at);
    }

    public function test_sso_user_bypasses_registration_gates(): void
    {
        // Registration closed (no config) — SSO must still resolve
        $user = $this->service->resolveSsoUser([
            'name' => 'SSO User',
            'email' => 'sso@example.com',
        ]);

        $this->assertTrue($user->is_active);
        $this->assertSame(UserApprovalStatus::Approved, $user->approval_status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('user'));
    }

    public function test_sso_user_updates_existing_user_and_backfills_role(): void
    {
        $existing = User::factory()->create([
            'email' => 'sso@example.com',
            'email_verified_at' => null,
        ]);

        $user = $this->service->resolveSsoUser([
            'name' => 'Updated Name',
            'email' => 'sso@example.com',
        ]);

        $this->assertSame($existing->id, $user->id);
        $this->assertSame('Updated Name', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue($user->hasRole('user'));
    }
}
