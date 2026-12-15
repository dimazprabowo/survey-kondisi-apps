<script>
    async function authenticateWithPasskey(remember = document.getElementById('remember')?.checked ?? false) {
        const errorBox = document.getElementById('passkey-authenticate-error');

        if (errorBox) {
            errorBox.classList.add('hidden');
            errorBox.textContent = '';
        }

        try {
            const response = await fetch('{{ route('passkeys.authentication_options') }}');

            if (! response.ok) {
                throw new Error('Failed to fetch passkey authentication options.');
            }

            const options = await response.json();

            // The browser passkey prompt is about to open — release the
            // button's loading state so it can be clicked again.
            window.dispatchEvent(new CustomEvent('passkey-prompt'));

            const startAuthenticationResponse = await startAuthentication({ optionsJSON: options, });

            // Ceremony succeeded — the login form is being submitted.
            window.dispatchEvent(new CustomEvent('passkey-submitting'));

            const form = document.getElementById('passkey-login-form');

            form.addEventListener('formdata', ({formData}) => {
                formData.set('remember', remember);
                formData.set('start_authentication_response', JSON.stringify(startAuthenticationResponse));
            });

            form.submit();
        } catch (error) {
            window.dispatchEvent(new CustomEvent('passkey-error'));

            if (errorBox) {
                errorBox.textContent = '{{ __('Autentikasi passkey dibatalkan atau gagal. Silakan coba lagi.') }}';
                errorBox.classList.remove('hidden');
            }
        }
    }
</script>
