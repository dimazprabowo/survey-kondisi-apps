@script
<script>
    Livewire.on('passkeyPropertiesValidated', async function (eventData) {
        const passkeyOptions = eventData[0].passkeyOptions;

        // The browser passkey prompt is about to open — the button keeps
        // its loading state through the ceremony and the save request.
        window.dispatchEvent(new CustomEvent('passkey-ceremony-started'));

        let passkey = null;

        try {
            passkey = await startRegistration({ optionsJSON: passkeyOptions });
        } catch (error) {
            window.dispatchEvent(new CustomEvent('notify', {
                detail: {
                    type: 'warning',
                    message: 'Registrasi passkey dibatalkan atau gagal. Silakan coba lagi.',
                },
            }));
        }

        window.dispatchEvent(new CustomEvent('passkey-ceremony-done'));

        if (passkey) {
            await $wire.call('storePasskey', JSON.stringify(passkey));
        }
    });
</script>
@endscript
