<?php

namespace App\Livewire\Profile;

use App\Livewire\Traits\HasNotification;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Livewire\PasskeysComponent;
use Spatie\LaravelPasskeys\Support\Config;
use Throwable;

/**
 * Passkey management for the signed-in user's profile page.
 * Inherits register/delete flow from the package component and only
 * overrides the view to match the application's design system.
 */
class ManagePasskeys extends PasskeysComponent
{
    use HasNotification;

    public bool $showDeletePasskeyModal = false;

    public int|string|null $deletingPasskeyId = null;

    public string $deletingPasskeyName = '';

    public function render(): View
    {
        return view('livewire.profile.manage-passkeys', [
            'passkeys' => $this->currentUser()->passkeys,
        ]);
    }

    public function storePasskey(string $passkey): void
    {
        $options = $this->previouslyGeneratedPasskeyOptions();

        if ($options === null) {
            throw ValidationException::withMessages([
                'name' => __('Sesi registrasi passkey kedaluwarsa. Silakan coba lagi.'),
            ])->errorBag('passkeyForm');
        }

        try {
            Config::getAction('store_passkey', StorePasskeyAction::class)->execute(
                $this->currentUser(),
                $passkey,
                $options,
                request()->getHost(),
                ['name' => $this->name]
            );
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                'name' => __('passkeys::passkeys.error_something_went_wrong_generating_the_passkey'),
            ])->errorBag('passkeyForm');
        }

        $this->clearForm();
    }

    public function openDeletePasskeyModal(int|string $passkeyId): void
    {
        $passkey = $this->currentUser()->passkeys()->findOrFail($passkeyId);

        $this->deletingPasskeyId = $passkey->id;
        $this->deletingPasskeyName = $passkey->name;
        $this->showDeletePasskeyModal = true;
    }

    public function deletePasskey(int|string|null $passkeyId = null): void
    {
        $passkeyId ??= $this->deletingPasskeyId;

        if ($passkeyId === null) {
            return;
        }

        $this->currentUser()->passkeys()->where('id', $passkeyId)->delete();

        $this->closeDeletePasskeyModal();
        $this->notifySuccess('Passkey berhasil dihapus.');
    }

    public function closeDeletePasskeyModal(): void
    {
        $this->showDeletePasskeyModal = false;
        $this->reset(['deletingPasskeyId', 'deletingPasskeyName']);
    }
}
