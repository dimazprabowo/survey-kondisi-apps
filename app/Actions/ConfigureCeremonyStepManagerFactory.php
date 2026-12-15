<?php

namespace App\Actions;

use Spatie\LaravelPasskeys\Actions\ConfigureCeremonyStepManagerFactoryAction;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;

/**
 * WebAuthn requires HTTPS origins — except for relying party IDs explicitly
 * marked "secured". Browsers apply the same exception for loopback hosts,
 * so registering localhost keeps http://localhost usable in development
 * while real domains still fail verification without HTTPS.
 */
class ConfigureCeremonyStepManagerFactory extends ConfigureCeremonyStepManagerFactoryAction
{
    public function execute(): CeremonyStepManagerFactory
    {
        $factory = parent::execute();

        $factory->setSecuredRelyingPartyId(
            config('passkeys.secured_relying_party_ids', [])
        );

        return $factory;
    }
}
