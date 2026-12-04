<?php

namespace App\Services\SuperPdp;

use App\Models\Company;
use App\Models\SuperPdpConnection;
use App\Services\SuperPdp\Emission\SandboxEmissionAuthorization;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusContext;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusFailure;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusSchedule;
use App\Services\SuperPdp\Emission\SandboxOutgoingStatusStopped;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SuperPdpOAuthService
{
    public function getAuthorizationUrl(Company $company, string $userEmail): string
    {
        $company = $this->ownedCompany($company->id);
        $identity = $this->identity($company);
        $environment = $this->environment();
        $state = Str::random(64);
        $verifier = Str::random(96);
        session(['superpdp_oauth' => [
            'state' => $state, 'verifier' => $verifier, 'company_id' => $company->id,
            'user_id' => auth()->id(), 'identity' => $identity, 'environment' => $environment,
            'client_id' => $this->setting('client_id'), 'api_url' => $this->setting('api_url'),
            'redirect_uri' => $this->setting('redirect_uri'), 'created_at' => now()->timestamp,
        ]]);

        // The local official contract documents empty scopes. It does not document
        // superpdp_send_and_receive values: do not invent a combined value.
        return $this->setting('authorize_url').'?'.http_build_query([
            'response_type' => 'code', 'client_id' => $this->setting('client_id'),
            'redirect_uri' => $this->setting('redirect_uri'), 'state' => $state, 'scope' => '',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256', 'login_hint' => $userEmail,
            'superpdp_company_number' => $identity['number'], 'superpdp_company_number_scheme' => $identity['number_scheme'],
        ]);
    }

    public function cancelAuthorization(): void
    {
        session()->forget('superpdp_oauth');
    }

    public function exchangeAuthorizationCode(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $returnedState): SuperPdpConnection
    {
        // Single-use even on errors; a failed exchange requires a fresh consent flow.
        $pending = session()->pull('superpdp_oauth');
        if (! is_array($pending) || ! is_string($pending['state'] ?? null)
            || ! hash_equals($pending['state'], $returnedState) || $code === ''
            || ($pending['user_id'] ?? null) !== auth()->id() || ! auth()->check()
            || ! is_int($pending['created_at'] ?? null)
            || $pending['created_at'] > now()->timestamp || $pending['created_at'] < now()->subMinutes(10)->timestamp) {
            throw new RuntimeException('Session OAuth invalide ou expirée. Recommencez la connexion.');
        }
        foreach (['environment', 'client_id', 'api_url', 'redirect_uri'] as $key) {
            $expected = $key === 'environment' ? $this->environment() : $this->setting($key);
            if (($pending[$key] ?? null) !== $expected) {
                throw new RuntimeException('La configuration OAuth a changé. Recommencez la connexion.');
            }
        }
        $company = $this->ownedCompany($pending['company_id']);
        if ($this->identity($company) !== ($pending['identity'] ?? null)) {
            throw new RuntimeException('L’entreprise a changé pendant la connexion OAuth.');
        }
        $this->assertCompatibleExistingConnection($company->superPdpConnection()->first(), $pending);

        $tokens = $this->tokens([
            'grant_type' => 'authorization_code', 'redirect_uri' => $pending['redirect_uri'],
            'code' => $code, 'code_verifier' => $pending['verifier'],
        ]);
        $remote = $this->remoteCompany($tokens['access_token'], $company, $pending['environment']);
        if (isset($tokens['company_id']) && $tokens['company_id'] !== $remote['id']) {
            throw new RuntimeException('Identité entreprise OAuth incohérente.');
        }

        return $company->getConnection()->transaction(function () use ($company, $pending, $tokens, $remote) {
            $locked = Company::on($company->getConnectionName())->whereKey($company->id)->lockForUpdate()->firstOrFail();
            if (! auth()->check() || auth()->id() !== $pending['user_id']
                || $locked->user_id !== auth()->id() || $this->identity($locked) !== $pending['identity']) {
                throw new RuntimeException('Le propriétaire ou l’identité de l’entreprise a changé.');
            }

            $existing = $locked->superPdpConnection()->lockForUpdate()->first();
            $this->assertCompatibleExistingConnection($existing, $pending, $remote['id']);

            $values = $this->tokenValues($tokens) + [
                'superpdp_company_id' => $remote['id'], 'environment' => $pending['environment'],
                'oauth_client_id' => $pending['client_id'], 'api_url' => $pending['api_url'],
                'directory_identifier' => $pending['identity']['number'], 'reception_enabled' => true,
            ];
            if ($pending['environment'] === 'sandbox' && ! $existing) {
                $values += ['last_invoice_id' => 0, 'last_event_id' => 0, 'last_sync_at' => null];
            }
            if ($pending['environment'] === 'sandbox' && $existing) {
                return $this->storeSandboxCredentials($existing, $values);
            }

            return SuperPdpConnection::on($company->getConnectionName())->updateOrCreate(
                ['company_id' => $company->id], $values,
            );
        }, 1);
    }

    private function assertCompatibleExistingConnection(?SuperPdpConnection $existing, array $pending, ?int $remoteCompanyId = null): void
    {
        // One connection per company: keep its credentials and history when the
        // consent belongs to a different context or provider company.
        if ($existing && (($existing->environment !== null && $existing->environment !== $pending['environment'])
            || ($existing->oauth_client_id !== null && $existing->oauth_client_id !== $pending['client_id'])
            || ($existing->api_url !== null && $existing->api_url !== $pending['api_url'])
            || ($remoteCompanyId !== null && $existing->superpdp_company_id !== null && $existing->superpdp_company_id !== $remoteCompanyId))) {
            throw new RuntimeException('La connexion existante appartient à un autre contexte OAuth. Elle est conservée.');
        }
    }

    public function ensureValidAccessToken(SuperPdpConnection $connection): SuperPdpConnection
    {
        $connection = $connection->fresh();
        $connection->assertOAuthContext($this->environment(), $this->setting('client_id'), $this->setting('api_url'));
        if (! $connection->isConnected()) {
            throw new RuntimeException('La connexion SUPER PDP n’est pas active.');
        }

        return $connection->access_token && ! $connection->tokenIsExpired()
            ? $connection : $this->refreshAccessToken($connection);
    }

    public function productionWebStatus(?SuperPdpConnection $connection): ?string
    {
        if ($connection === null || $connection->status === 'disconnected' || app()->environment('sandbox')
            || config('services.superpdp.environment') !== 'production') {
            return null;
        }

        try {
            $connection->assertOAuthContext('production', $this->setting('client_id'), $this->setting('api_url'));
            if ($connection->isConnected() && $connection->superpdp_company_id > 0) {
                return ! $connection->access_token || $connection->tokenIsExpired() ? 'auto_renew' : 'active';
            }
        } catch (Throwable) {
            // An invalid binding or unreadable credential requires fresh consent.
        }

        return 'reconnect';
    }

    /** Jeton existant uniquement : aucune requête OAuth, rotation ou écriture SQL. */
    public function existingAccessTokenForReadOnly(Company $company, SuperPdpConnection $connection): string
    {
        return $this->readExistingAccessToken($company, $connection);
    }

    public function existingAccessTokenForOutgoingStatuses(Company $company, SuperPdpConnection $connection,
        ?SandboxOutgoingStatusContext $console = null): string
    {
        if ($console === null) {
            return $this->existingAccessTokenForReadOnly($company, $connection);
        }

        return $this->readExistingAccessToken($company, $connection, $console);
    }

    private function readExistingAccessToken(Company $company, SuperPdpConnection $connection,
        ?SandboxOutgoingStatusContext $console = null): string
    {
        try {
            $console?->assertOAuthCompany($company, $connection);
            $ownership = [
                'authenticated' => $console !== null || auth()->check(), 'company_persisted' => $company->exists,
                'connection_persisted' => $connection->exists, 'actor_owns_company' => $console !== null || $company->user_id === auth()->id(),
                'connection_belongs_to_company' => $connection->company_id === $company->getKey(),
            ];
            if (in_array(false, $ownership, true)) {
                throw new ReadOnlyOAuthPrerequisiteException('oauth_ownership_invalid', $ownership);
            }
            try {
                $identity = $this->identity($company);
            } catch (Throwable) {
                $binding = config('services.superpdp.sandbox_identity');
                throw new ReadOnlyOAuthPrerequisiteException('oauth_identity_context_invalid', [
                    'app_environment_sandbox' => app()->environment('sandbox') && config('app.env') === 'sandbox',
                    'provider_environment_sandbox' => config('services.superpdp.environment') === 'sandbox',
                    'isolated_database_selected' => config('database.default') === SandboxDatabaseIsolation::CONNECTION,
                    'sandbox_binding_preserved' => is_array($binding) && in_array($binding['company_id'] ?? null, [3, '3'], true)
                        && ($binding['number_scheme'] ?? null) === 'sandbox' && ($binding['number'] ?? null) === '000000002',
                ]);
            }
            foreach (['client_id', 'api_url'] as $key) {
                if (! is_string(config('services.superpdp.'.$key)) || config('services.superpdp.'.$key) === '') {
                    throw new ReadOnlyOAuthPrerequisiteException('oauth_'.$key.'_not_configured');
                }
            }
            try {
                $connection->assertOAuthContext($this->environment(), $this->setting('client_id'), $this->setting('api_url'));
            } catch (Throwable) {
                throw new ReadOnlyOAuthPrerequisiteException('oauth_connection_context_mismatch', [
                    'environment_matches' => $connection->environment === config('services.superpdp.environment'),
                    'client_matches' => $connection->oauth_client_id === config('services.superpdp.client_id'),
                    'api_url_matches' => $connection->api_url === config('services.superpdp.api_url'),
                ]);
            }
            if ($connection->status !== 'connected') {
                throw new ReadOnlyOAuthPrerequisiteException('oauth_connection_not_connected');
            }
            try {
                $expiry = $connection->access_token_expires_at;
                $expired = $connection->tokenIsExpired();
            } catch (Throwable) {
                throw new ReadOnlyOAuthPrerequisiteException('access_token_expiry_unreadable');
            }
            if ($expired) {
                throw new ReadOnlyOAuthPrerequisiteException($expiry === null ? 'access_token_expiry_missing'
                    : ($expiry->lte(now()) ? 'access_token_expired' : 'access_token_expiring_soon'), [
                        'checked_at' => now()->toIso8601String(), 'expires_at' => $expiry?->toIso8601String(),
                        'safety_margin_seconds' => 300,
                    ]);
            }
            if ($connection->directory_identifier !== $identity['number']) {
                throw new ReadOnlyOAuthPrerequisiteException('oauth_directory_identity_mismatch');
            }
            try {
                $token = $connection->access_token;
            } catch (Throwable) {
                throw new ReadOnlyOAuthPrerequisiteException('access_token_unreadable');
            }
            if (! is_string($token) || $token === '') {
                throw new ReadOnlyOAuthPrerequisiteException('access_token_missing');
            }

            return $token;
        } catch (ReadOnlyOAuthPrerequisiteException|SandboxOutgoingStatusStopped $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new ReadOnlyOAuthPrerequisiteException('oauth_read_only_check_failed');
        }
    }

    public function refreshAccessToken(SuperPdpConnection $connection): SuperPdpConnection
    {
        if (app()->environment('sandbox') || $connection->environment === 'sandbox' || $this->environment() === 'sandbox') {
            return $this->refreshSandboxAccessToken($connection);
        }

        $database = $connection->getConnection();
        if ($database->transactionLevel() !== 0) {
            throw new RuntimeException('Le renouvellement OAuth exige une transaction indépendante.');
        }

        // Commit before exchange so an interrupted worker cannot make a rotating token reusable.
        [$claimed, $identity] = $database->transaction(function () use ($connection) {
            $locked = $this->lockProductionConnection($connection);
            if (! $locked->isConnected()) {
                throw new RuntimeException('La connexion SUPER PDP n’est pas active.');
            }
            if ($locked->access_token && ! $locked->tokenIsExpired()) {
                return [$locked, null];
            }
            $identity = $this->identity($locked->company);
            if (! $locked->update(['status' => 'error'])) {
                throw new RuntimeException('Le renouvellement OAuth n’a pas pu être réservé.');
            }

            return [$locked, $identity];
        }, 1);
        if ($identity === null) {
            return $claimed;
        }
        try {
            $tokens = $this->tokens(['grant_type' => 'refresh_token', 'refresh_token' => $claimed->refresh_token]);
            $remote = $this->remoteCompany($tokens['access_token'], $claimed->company, 'production');
            if ($remote['id'] !== $claimed->superpdp_company_id
                || (isset($tokens['company_id']) && $tokens['company_id'] !== $remote['id'])) {
                throw new RuntimeException;
            }

            return $database->transaction(function () use ($claimed, $identity, $tokens) {
                $current = $this->lockProductionConnection($claimed);
                if ($current->status !== 'error'
                    || $current->getRawOriginal('refresh_token') !== $claimed->getRawOriginal('refresh_token')
                    || $current->getRawOriginal('access_token') !== $claimed->getRawOriginal('access_token')
                    || $this->identity($current->company) !== $identity
                    || ! $current->update($this->tokenValues($tokens))) {
                    throw new RuntimeException;
                }

                return $current;
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Renouvellement OAuth incertain ou refusé. Reconnectez votre entreprise.');
        }
    }

    private function lockProductionConnection(SuperPdpConnection $connection): SuperPdpConnection
    {
        $company = Company::on($connection->getConnectionName())->whereKey($connection->company_id)->lockForUpdate()->firstOrFail();
        $locked = SuperPdpConnection::on($connection->getConnectionName())->where('company_id', $company->id)->lockForUpdate()->sole();
        $connection->assertOAuthContext('production', $this->setting('client_id'), $this->setting('api_url'));
        $locked->assertOAuthContext('production', $this->setting('client_id'), $this->setting('api_url'));
        if ($this->environment() !== 'production' || $locked->id !== $connection->id
            || $locked->superpdp_company_id !== $connection->superpdp_company_id
            || $locked->superpdp_company_id <= 0
            || (auth()->check() ? auth()->id() !== $company->user_id : ! app()->runningInConsole())) {
            throw new RuntimeException('La connexion OAuth ne correspond plus à l’entreprise.');
        }
        $locked->setRelation('company', $company);

        return $locked;
    }

    public function sandboxAccessForPurchases(SuperPdpConnection $connection, #[\SensitiveParameter] ?string $rejectedToken = null): SuperPdpConnection
    {
        return $this->refreshSandboxAccessToken($connection,
            allowRefresh: config('superpdp_sandbox.oauth_auto_refresh_enabled') === true,
            rejectedToken: $rejectedToken, forPurchases: true);
    }

    public function sandboxAccessForOutgoingStatuses(Company $company, SuperPdpConnection $connection,
        #[\SensitiveParameter] ?string $rejectedToken = null, ?SandboxOutgoingStatusContext $console = null): SuperPdpConnection
    {
        $allowRefresh = config('superpdp_sandbox.outgoing_status_read_enabled') === true
            && config('superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled') === true;
        try {
            $token = $this->existingAccessTokenForOutgoingStatuses($company, $connection, $console);
            if ($rejectedToken === null || ! hash_equals($token, $rejectedToken)) {
                return $connection;
            }
        } catch (ReadOnlyOAuthPrerequisiteException $exception) {
            if (! $allowRefresh || ! in_array($exception->reason, [
                'access_token_expiry_missing', 'access_token_expired', 'access_token_expiring_soon',
                'access_token_missing', 'oauth_connection_not_connected',
            ], true)) {
                throw $exception;
            }
        }

        return $this->refreshSandboxAccessToken($connection, allowRefresh: $allowRefresh, rejectedToken: $rejectedToken,
            console: $console, outgoing: app(SandboxOutgoingStatusSchedule::class));
    }

    public static function responseRejectsAccessToken(Response $response): bool
    {
        return $response->status() === 401 && ($response->json('error') === 'invalid_token'
            || preg_match('/(?:^|,)\s*Bearer\s+(?:[\w-]+\s*=\s*(?:"[^"]*"|[^,\s]+)\s*,\s*)*error\s*=\s*(?:"invalid_token"|invalid_token)(?=\s*(?:,|$))/i',
                $response->header('WWW-Authenticate')) === 1);
    }

    public function sandboxRenewalInProgress(SuperPdpConnection $connection): bool
    {
        SandboxDatabaseIsolation::assertConfiguredScope();

        return $connection->status === 'error' && $connection->getConnection()
            ->selectOne('SELECT IS_USED_LOCK(?) AS holder', [$this->sandboxRenewalLock($connection)], false)?->holder !== null;
    }

    private function sandboxRenewalLock(SuperPdpConnection $connection): string
    {
        return 'simpledevis:sandbox:oauth:'.$connection->id;
    }

    private function refreshSandboxAccessToken(SuperPdpConnection $connection, bool $allowRefresh = true,
        #[\SensitiveParameter] ?string $rejectedToken = null, bool $forPurchases = false,
        ?SandboxOutgoingStatusContext $console = null, ?SandboxOutgoingStatusSchedule $outgoing = null): SuperPdpConnection
    {
        try {
            SandboxDatabaseIsolation::assertConfiguredScope();
            if ($this->environment() !== 'sandbox'
                || ! in_array($connection->getConnectionName(), [null, SandboxDatabaseIsolation::CONNECTION], true)) {
                throw new RuntimeException;
            }
            $db = $connection->getConnection();
            if ($db->transactionLevel() !== 0
                || $db->selectOne('SELECT DATABASE() AS selected_database')?->selected_database !== SandboxDatabaseIsolation::DATABASE) {
                throw new RuntimeException;
            }

            $lock = $this->sandboxRenewalLock($connection);
            $lockHeld = false;
            try {
                return $this->exchangeSandboxCredentials(
                    $connection, $lock, $lockHeld, $allowRefresh, $rejectedToken, $forPurchases, $console, $outgoing
                );
            } finally {
                if ($lockHeld) {
                    try {
                        $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock], false);
                    } catch (Throwable) {
                        // A lost SQL session releases its lock. The durable status remains authoritative.
                    }
                }
            }
        } catch (SandboxOAuthUnavailable|SandboxOutgoingStatusStopped|SandboxOutgoingStatusFailure $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::UNAVAILABLE);
        }
    }

    private function exchangeSandboxCredentials(SuperPdpConnection $connection, string $lock, bool &$lockHeld, bool $allowRefresh,
        #[\SensitiveParameter] ?string $rejectedToken, bool $forPurchases, ?SandboxOutgoingStatusContext $console,
        ?SandboxOutgoingStatusSchedule $outgoing): SuperPdpConnection
    {
        $db = $connection->getConnection();
        $claimed = $db->transaction(function () use ($connection, $db, $lock, &$lockHeld, $allowRefresh, $rejectedToken, $forPurchases, $console, $outgoing) {
            $locked = $this->lockSandboxConnection($connection, $console);
            if ($this->sandboxRenewalInProgress($locked)) {
                throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::BUSY);
            }
            if (! $locked->isConnected() || ($forPurchases && ! $locked->reception_enabled)) {
                throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::RECONNECT);
            }
            if ($locked->access_token && ! $locked->tokenIsExpired()
                && ($rejectedToken === null || ! hash_equals($locked->access_token, $rejectedToken))) {
                return $locked;
            }
            if (! $allowRefresh) {
                throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::RENEW);
            }
            if ($locked->getRawOriginal('refresh_token') !== $connection->getRawOriginal('refresh_token') && ! $forPurchases) {
                throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::UNAVAILABLE);
            }

            $outgoing?->assertQuotaAvailable(required: $console?->batch !== null);
            $console?->requestTimeout(renewal: true);

            // This lock distinguishes a living worker from an abandoned claim.
            // Only the committed status below authorizes a single remote exchange.
            if ((string) $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock], false)?->acquired !== '1') {
                throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::BUSY);
            }
            $lockHeld = true;

            // Commit the blocking state before sending the rotating token. A crash
            // leaves it blocked, even if the provider has already rotated it.
            if (! $locked->update(['status' => 'error'])) {
                throw new RuntimeException;
            }

            return $locked;
        }, 1);
        if ($claimed->status === 'connected') {
            return $claimed;
        }

        try {
            if ($console?->batch !== null) {
                $console->requestTimeout();
                $this->assertOutgoingRenewalLock($connection, $lock);
            }
            $console?->assertPilotRenewalScope();
            $tokens = $this->tokens(['grant_type' => 'refresh_token', 'refresh_token' => $claimed->refresh_token], $outgoing);
            $values = $this->tokenValues($tokens);
            if ($console?->batch !== null) {
                $this->assertOutgoingRenewalLock($claimed, $lock);
            }
            $console?->assertPilotRenewalScope();
            $remote = $this->remoteCompany($tokens['access_token'], $claimed->company, 'sandbox', $outgoing);
            if ($remote['id'] !== $claimed->superpdp_company_id
                || (isset($tokens['company_id']) && $tokens['company_id'] !== $remote['id'])) {
                throw new RuntimeException;
            }

            return $db->transaction(function () use ($claimed, $values, $console, $lock) {
                if ($console?->batch !== null) {
                    $this->assertOutgoingRenewalLock($claimed, $lock);
                }
                $current = $this->lockSandboxConnection($claimed);
                // A reconnect rewrites the encrypted refresh token, even when its
                // plaintext is identical. A disconnect clears it and changes status.
                if ($current->status !== 'error'
                    || $current->getRawOriginal('refresh_token') !== $claimed->getRawOriginal('refresh_token')) {
                    throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::UNAVAILABLE);
                }

                return $this->storeSandboxCredentials($current, $values);
            }, 1);
        } catch (SandboxOAuthUnavailable|SandboxOutgoingStatusStopped|SandboxOutgoingStatusFailure $exception) {
            throw $exception;
        } catch (Throwable) {
            // Avoid leaking HTTP bodies, credential values or SQL bindings.
            throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::RECONNECT);
        }
    }

    private function assertOutgoingRenewalLock(SuperPdpConnection $connection, string $lock): void
    {
        $owned = $connection->getConnection()
            ->selectOne('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS owned', [$lock], false)?->owned;
        if ((string) $owned !== '1') {
            throw new SandboxOutgoingStatusStopped('lock_lost');
        }
    }

    private function storeSandboxCredentials(SuperPdpConnection $locked, #[\SensitiveParameter] array $values): SuperPdpConnection
    {
        // Persist a new encrypted generation even if Eloquent considers the
        // decrypted values equal. Only cast attributes may reach the database.
        try {
            $locked->fill($values);
            $updated = $locked->newQuery()->whereKey($locked->id)->update($locked->getDirty() + [
                'refresh_token' => $locked->getAttributes()['refresh_token'],
            ]);
            if ($updated === 1) {
                return $locked->refresh();
            }
        } catch (Throwable) {
            // The SQL exception can include the credential bindings.
        }

        throw new RuntimeException('Impossible d’enregistrer les jetons OAuth sandbox.');
    }

    private function lockSandboxConnection(SuperPdpConnection $connection, ?SandboxOutgoingStatusContext $console = null): SuperPdpConnection
    {
        SandboxDatabaseIsolation::assertConfiguredScope();
        if ($this->environment() !== 'sandbox'
            || $this->setting('api_url') !== SandboxEmissionAuthorization::API_URL
            || $this->setting('token_url') !== SandboxEmissionAuthorization::ORIGIN.'/oauth2/token') {
            throw new RuntimeException;
        }

        // Same lock order as the consent callback.
        $company = Company::on(SandboxDatabaseIsolation::CONNECTION)->whereKey($connection->company_id)->lockForUpdate()->firstOrFail();
        $locked = SuperPdpConnection::on(SandboxDatabaseIsolation::CONNECTION)->where('company_id', $company->id)->lockForUpdate()->sole();
        $connection->assertOAuthContext('sandbox', $this->setting('client_id'), $this->setting('api_url'));
        $locked->assertOAuthContext('sandbox', $this->setting('client_id'), $this->setting('api_url'));
        $console?->assertOAuthCompany($company, $locked);
        $identity = $this->identity($company);
        if ($locked->id !== $connection->id || $locked->superpdp_company_id !== $connection->superpdp_company_id
            || ! is_int($locked->superpdp_company_id) || $locked->superpdp_company_id <= 0
            || $locked->directory_identifier !== $identity['number']
            || ($company->id === 3 && ($company->company_name !== 'Burger Queen' || $company->siret !== null))
            || ($company->id === 4 && $company->company_name !== 'Tricatel')
            || (auth()->check() ? auth()->id() !== $company->user_id : ! app()->runningInConsole())) {
            throw new RuntimeException;
        }
        $locked->setRelation('company', $company);

        return $locked;
    }

    private function ownedCompany(int $companyId): Company
    {
        $company = Company::findOrFail($companyId);
        if (! auth()->check() || $company->user_id !== auth()->id()) {
            throw new RuntimeException('Cette entreprise n’appartient pas à l’utilisateur connecté.');
        }

        return $company;
    }

    private function environment(): string
    {
        $environment = config('services.superpdp.environment');
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new RuntimeException('Configurez explicitement l’environnement OAuth SUPER PDP.');
        }

        return $environment;
    }

    /** Explicit local-company binding; a sandbox identity is never inferred from a name or SIRET. */
    private function identity(Company $company): array
    {
        if ($this->environment() === 'sandbox') {
            SandboxDatabaseIsolation::assertConfiguredScope();
            $binding = config('services.superpdp.sandbox_identity');
            // Preserve the existing Burger Queen opt-in used by emission. Never
            // repoint that binding to Tricatel or infer a sandbox identity from a SIRET.
            if (! is_array($binding) || ! in_array($binding['company_id'] ?? null, [3, '3'], true)
                || ($binding['number_scheme'] ?? null) !== 'sandbox'
                || ($binding['number'] ?? null) !== '000000002') {
                throw new RuntimeException('Configuration de l’identité sandbox SUPER PDP invalide.');
            }
            $identities = [
                3 => ['owner_user_id' => 3, 'number' => '000000002'],
                4 => ['owner_user_id' => 4, 'number' => '000000001'],
            ];
            $expected = $identities[$company->getKey()] ?? null;
            if ($expected === null || $company->user_id !== $expected['owner_user_id']) {
                throw new RuntimeException('Entreprise ou propriétaire non autorisé pour OAuth sandbox.');
            }

            return ['number_scheme' => 'sandbox', 'number' => $expected['number']];
        }

        return ['number_scheme' => 'fr_siren', 'number' => $this->siren($company)];
    }

    private function siren(Company $company): string
    {
        $siret = preg_replace('/\D/', '', $company->siret ?? '');
        if (strlen($siret) !== 14) {
            throw new RuntimeException('Le SIRET de l’entreprise doit contenir 14 chiffres.');
        }

        return substr($siret, 0, 9);
    }

    private function remoteCompany(#[\SensitiveParameter] string $token, Company $company, string $environment,
        ?SandboxOutgoingStatusSchedule $outgoing = null): array
    {
        $identity = $this->identity($company);
        $data = $this->request(fn () => Http::withToken($token)->acceptJson()->withoutRedirecting()->timeout(30)
            ->get(rtrim($this->setting('api_url'), '/').'/companies/me'), $outgoing);
        if (! is_int($data['id'] ?? null) || $data['id'] <= 0
            || ($data['number_scheme'] ?? null) !== $identity['number_scheme']
            || ($data['number'] ?? null) !== $identity['number']
            || ($data['country'] ?? null) !== 'FR' || ($data['env'] ?? null) !== $environment) {
            throw new RuntimeException('L’entreprise ou l’environnement SUPER PDP ne correspond pas à SimpleDevis.');
        }

        return $data;
    }

    private function tokens(#[\SensitiveParameter] array $grant, ?SandboxOutgoingStatusSchedule $outgoing = null): array
    {
        $data = $this->request(fn () => Http::asForm()->acceptJson()->withoutRedirecting()->timeout(30)->post($this->setting('token_url'),
            $grant + ['client_id' => $this->setting('client_id'), 'client_secret' => $this->setting('client_secret')]), $outgoing);
        if (! is_string($data['access_token'] ?? null) || $data['access_token'] === ''
            || ! is_string($data['refresh_token'] ?? null) || $data['refresh_token'] === ''
            || ! is_int($data['expires_in'] ?? null) || $data['expires_in'] <= 0
            || (isset($data['token_type']) && (! is_string($data['token_type']) || strcasecmp($data['token_type'], 'Bearer') !== 0))) {
            throw new RuntimeException('Réponse de jetons OAuth SUPER PDP invalide.');
        }

        return $data;
    }

    private function request(#[\SensitiveParameter] callable $send, ?SandboxOutgoingStatusSchedule $outgoing = null): array
    {
        try {
            $response = $send();
            if ($outgoing !== null && $response->status() === 429) {
                throw $outgoing->rateLimited($response->header('Retry-After'));
            }
            if (! $response->successful() || ! is_array($response->json())) {
                throw new RuntimeException;
            }

            return $response->json();
        } catch (SandboxOutgoingStatusFailure $exception) {
            throw $exception;
        } catch (Throwable) {
            // Do not attach the original exception: HTTP exceptions may expose bodies,
            // Authorization headers, authorization codes or client secrets in logs.
            throw new RuntimeException('La requête OAuth SUPER PDP a échoué. Recommencez la connexion si nécessaire.');
        }
    }

    private function tokenValues(#[\SensitiveParameter] array $tokens): array
    {
        return ['access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token'],
            'access_token_expires_at' => now()->addSeconds($tokens['expires_in']), 'status' => 'connected'];
    }

    private function setting(string $key): string
    {
        $value = config('services.superpdp.'.$key);
        if (! is_string($value) || $value === '') {
            throw new RuntimeException('Configuration OAuth SUPER PDP incomplète.');
        }

        return $value;
    }
}
