<?php

namespace App\Livewire\Profile;

use App\Livewire\Actions\Logout;
use App\Services\UserService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class DeleteUserForm extends Component
{
    public bool $showModal = false;

    public string $password = '';

    public function openModal(): void
    {
        $this->reset(['password']);
        $this->resetValidation();
        $this->showModal = true;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
    }

    /**
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout, UserService $service): void
    {
        $this->validate([
            'password' => ['required', 'string', 'current_password'],
        ]);

        $this->closeModal();

        $user = Auth::user();
        $logout();
        $service->delete($user);

        $this->redirect('/', navigate: true);
    }

    public function render()
    {
        return view('livewire.profile.delete-user-form');
    }
}
