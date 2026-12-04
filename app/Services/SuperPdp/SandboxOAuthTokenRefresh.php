<?php

namespace App\Services\SuperPdp;

use App\Models\Company;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\SuperPdp\Emission\SandboxEmissionAuthorization;
use App\Services\SuperPdp\Emission\SandboxEmissionContext;
use App\Services\SuperPdp\Verification\TricatelPublicationScope;
use RuntimeException;
use Throwable;

/** Sandbox entry points for the two explicitly bound owners. */
final class SandboxOAuthTokenRefresh
{
    private const BINDINGS = [
        3 => [1, 18172, '000000002'],
        4 => [2, 18171, '000000001'],
    ];

    public function __construct(private readonly SuperPdpOAuthService $oauth) {}

    public function run(User $actor, int $connectionId = 1): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Explicit sandbox refresh scope required.');
        }

        return $this->renew($actor, $connectionId);
    }

    public function runForWeb(User $actor): array
    {
        return $this->renew($actor);
    }

    public function accessForAuthorizedAction(User $actor): SuperPdpConnection
    {
        $connection = $this->ownedConnection($actor);
        if (config('superpdp_sandbox.oauth_auto_refresh_enabled') === true) {
            $connection = $this->oauth->refreshAccessToken($connection);
        }

        $this->oauth->existingAccessTokenForReadOnly($connection->company, $connection);

        return $connection;
    }

    public function webAvailable(): bool
    {
        if (config('services.superpdp.environment') !== 'sandbox'
            || config('services.superpdp.api_url') !== SandboxEmissionAuthorization::API_URL
            || config('services.superpdp.token_url') !== SandboxEmissionAuthorization::ORIGIN.'/oauth2/token') {
            return false;
        }

        try {
            SandboxDatabaseIsolation::assertConfiguredScope();
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    public function webStatus(?SuperPdpConnection $connection): ?string
    {
        if ($connection === null || ! $this->webAvailable()) {
            return null;
        }

        try {
            $connection->assertOAuthContext('sandbox', (string) config('services.superpdp.client_id'), SandboxEmissionAuthorization::API_URL);
            if ($this->oauth->sandboxRenewalInProgress($connection)) {
                return 'renewing';
            }
            if ($connection->isConnected()) {
                return ! $connection->access_token || $connection->tokenIsExpired() ? 'renew' : 'active';
            }
        } catch (Throwable) {
            // Unreadable credentials require a fresh consent.
        }

        return 'reconnect';
    }

    private function renew(User $actor, ?int $requestedConnectionId = null): array
    {
        $connection = $this->ownedConnection($actor, $requestedConnectionId);
        try {
            $renewed = $this->oauth->refreshAccessToken($connection);
        } catch (Throwable) {
            return ['status' => 'refused_or_uncertain', 'manual_action_required' => true,
                'ready_for_emission' => false];
        }

        return ['status' => $connection->getRawOriginal('refresh_token') === $renewed->getRawOriginal('refresh_token')
            ? 'already_valid' : 'refreshed',
            'connection_id' => $renewed->id, 'local_company_id' => $renewed->company_id, 'environment' => 'sandbox',
            'user_id' => $actor->id, 'provider_company_id' => $renewed->superpdp_company_id,
            'identity' => ['number_scheme' => 'sandbox', 'number' => $renewed->directory_identifier],
            'token_valid_for_documentary_test' => ! $renewed->tokenIsExpired(),
            'ready_for_emission' => false];
    }

    private function ownedConnection(User $actor, ?int $requestedConnectionId = null): SuperPdpConnection
    {
        $ownerId = $actor->getKey();
        if (! $this->webAvailable() || ! $actor->exists || auth()->id() !== $ownerId
            || ! in_array($actor->getConnectionName(), [null, SandboxDatabaseIsolation::CONNECTION], true)
            || ! isset(self::BINDINGS[$ownerId])) {
            throw new RuntimeException('Explicit sandbox refresh scope required.');
        }
        [$connectionId, $providerId, $number] = self::BINDINGS[$ownerId];
        if ($requestedConnectionId !== null && $requestedConnectionId !== $connectionId) {
            throw new RuntimeException('Unsupported sandbox OAuth connection.');
        }

        $company = Company::on(SandboxDatabaseIsolation::CONNECTION)->whereKey($ownerId)->where('user_id', $ownerId)->firstOrFail();
        $connection = SuperPdpConnection::on(SandboxDatabaseIsolation::CONNECTION)->where('company_id', $company->id)->sole();
        if ($connectionId === 1) {
            SandboxEmissionContext::forCompany($company);
        } else {
            TricatelPublicationScope::assertOwnedCompany($actor, $company, $connection);
        }
        $connection->assertOAuthContext('sandbox', (string) config('services.superpdp.client_id'), SandboxEmissionAuthorization::API_URL);
        if ($connection->id !== $connectionId || $connection->superpdp_company_id !== $providerId
            || $connection->directory_identifier !== $number || ! $connection->isConnected()) {
            throw new RuntimeException('Selected sandbox connection is not qualified for renewal.');
        }
        $connection->setRelation('company', $company);

        return $connection;
    }
}
