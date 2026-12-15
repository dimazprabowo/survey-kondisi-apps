<?php

namespace Tests\Feature;

use App\Actions\FindPasskeyToAuthenticate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\LaravelPasskeys\Models\Passkey;
use Tests\TestCase;

class FindPasskeyToAuthenticateTest extends TestCase
{
    use RefreshDatabase;

    private FindPasskeyToAuthenticate $action;

    protected function setUp(): void
    {
        parent::setUp();

        $this->action = app(FindPasskeyToAuthenticate::class);
    }

    private function passkeyFor(User $user): Passkey
    {
        return Passkey::factory()->create([
            'authenticatable_id' => $user->id,
        ]);
    }

    public function test_active_user_passkey_is_allowed(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $this->assertTrue($this->action->isAuthenticatableAllowed($this->passkeyFor($user)));
    }

    public function test_inactive_user_passkey_is_rejected(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $this->assertFalse($this->action->isAuthenticatableAllowed($this->passkeyFor($user)));
    }

    public function test_null_passkey_is_rejected(): void
    {
        $this->assertFalse($this->action->isAuthenticatableAllowed(null));
    }
}
