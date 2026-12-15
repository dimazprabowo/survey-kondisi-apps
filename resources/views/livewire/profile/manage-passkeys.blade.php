<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">
            {{ __('Passkeys') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __('Passkeys let you sign in with your device biometric, PIN, or security key instead of a password.') }}
        </p>
    </header>

    <form id="passkeyForm" wire:submit="validatePasskeyProperties" class="mt-6 space-y-6"
          x-data="{ ceremony: false }"
          x-on:passkey-ceremony-started.window="ceremony = true"
          x-on:passkey-ceremony-done.window="ceremony = false">
        <div>
            <x-input-label for="passkey_name" :value="__('Passkey Name')" :required="true" />
            <x-text-input wire:model="name" id="passkey_name" class="block mt-1 w-full" type="text" autocomplete="off" placeholder="e.g. My laptop fingerprint" />
            <x-input-error :messages="array_merge($errors->get('name'), $errors->passkeyForm->get('name'))" class="mt-2" />
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button wire:loading.attr="disabled" wire:target="validatePasskeyProperties,storePasskey" x-bind:disabled="ceremony">
                <span x-show="!ceremony" class="inline-flex items-center">
                    <span wire:loading.remove wire:target="validatePasskeyProperties,storePasskey">{{ __('Add Passkey') }}</span>
                </span>
                <span wire:loading.inline-flex wire:target="validatePasskeyProperties" class="inline-flex items-center gap-2">
                    <svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                    </svg>
                    {{ __('Memproses...') }}
                </span>
                <span x-show="ceremony" x-cloak class="inline-flex items-center gap-2">
                    <svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                    </svg>
                    {{ __('Waiting for device...') }}
                </span>
                <span wire:loading.inline-flex wire:target="storePasskey" class="inline-flex items-center gap-2">
                    <svg class="animate-spin h-4 w-4" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                    </svg>
                    {{ __('Menyimpan...') }}
                </span>
            </x-primary-button>
        </div>
    </form>

    @if($passkeys->isNotEmpty())
        <ul class="mt-6 space-y-3">
            @foreach($passkeys as $passkey)
                <li class="flex items-center justify-between p-4 bg-gray-50 dark:bg-gray-900/50 rounded-lg border border-gray-200 dark:border-gray-700">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">{{ $passkey->name }}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                            {{ __('Last used') }}: {{ $passkey->last_used_at?->diffForHumans() ?? __('Never') }}
                        </p>
                    </div>
                    <x-loading-button wire:click="openDeletePasskeyModal({{ $passkey->id }})"
                            target="openDeletePasskeyModal({{ $passkey->id }})"
                            variant="danger" size="sm" icon="delete"
                            wire:key="btn-delete-passkey-{{ $passkey->id }}" title="Hapus passkey">
                        {{ __('Delete') }}
                    </x-loading-button>
                </li>
            @endforeach
        </ul>
    @else
        <p class="mt-6 text-sm text-gray-500 dark:text-gray-400">{{ __('No passkeys registered yet.') }}</p>
    @endif

    <!-- Delete Confirmation Modal -->
    <x-delete-modal
        :show="$showDeletePasskeyModal"
        wire:model="showDeletePasskeyModal"
        title="Hapus Passkey"
        message="Apakah Anda yakin ingin menghapus passkey"
        :itemName="$deletingPasskeyName"
        confirmMethod="deletePasskey"
    />
</section>

@include('passkeys::livewire.partials.createScript')
