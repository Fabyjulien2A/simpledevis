<?php

namespace App\Services\SuperPdp\Verification;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\SuperPdp\Emission\EmissionJson;
use App\Services\SuperPdp\FrenchDirectoryConsultationException;
use App\Services\SuperPdp\FrenchDirectoryConsultationService;
use Bluerock\SuperPdp\Requests\Companies\GetCompanyMeRequest;
use Bluerock\SuperPdp\Requests\DirectoryEntries\ListDirectoryEntriesRequest;
use Bluerock\SuperPdp\Requests\FrenchDirectory\ListFrenchDirectoryEntriesRequest;
use Bluerock\SuperPdp\Requests\Sessions\GetSessionMeRequest;
use Bluerock\SuperPdp\SuperPdpConnector;
use Saloon\Enums\Method;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;
use Saloon\Http\Response;
use Throwable;

/** Quatre GET, aucun dépôt, conversion, refresh OAuth ou accès aux curseurs de réception. */
final class ReadOnlyQualificationGateway
{
    private SuperPdpConnector $public;

    private SuperPdpConnector $authenticated;

    private ?Response $lastResponse = null;

    private ?MockClient $mock = null;

    public readonly ?array $credentialBinding;

    private function __construct(
        public readonly int $userId,
        public readonly int $invoiceId,
        public readonly ?int $expectedCompanyId,
        public readonly string $environment,
        public readonly string $expectedClientId,
        private readonly bool $liveEnabled,
        private readonly ?string $credentialError,
        #[\SensitiveParameter] ?string $token,
        ?array $responses,
        ?SuperPdpConnection $connection = null,
        private readonly ?Invoice $invoice = null,
    ) {
        $this->credentialBinding = $connection !== null && $token !== null && $credentialError === null
            ? $this->binding($connection)
            : null;
        $this->public = new SuperPdpConnector;
        $this->authenticated = $token === null ? new SuperPdpConnector : SuperPdpConnector::withToken($token);
        if ($responses !== null) {
            $allowed = [ListFrenchDirectoryEntriesRequest::class, GetCompanyMeRequest::class, GetSessionMeRequest::class, ListDirectoryEntriesRequest::class];
            foreach ($responses as $request => $response) {
                if (! in_array($request, $allowed, true) || ! $response instanceof MockResponse) {
                    throw new VerificationReadException('unavailable', 'invalid_mock_configuration');
                }
            }
            $this->mock = new MockClient($responses);
        }
        foreach ([$this->public, $this->authenticated] as $connector) {
            if ($this->mock !== null) {
                $connector->withMockClient($this->mock);
            }
            $connector->tries = 1;
            $connector->config()->merge(['timeout' => 15, 'connect_timeout' => 5, 'allow_redirects' => false]);
            $connector->middleware()->onRequest(function (PendingRequest $request) use ($connector) {
                if ($request->getMethod() !== Method::GET
                    || ! in_array($request->getRequest()::class, $connector === $this->public
                        ? [ListFrenchDirectoryEntriesRequest::class]
                        : [GetCompanyMeRequest::class, GetSessionMeRequest::class, ListDirectoryEntriesRequest::class], true)) {
                    throw new VerificationReadException('unavailable', 'operation_not_allowed');
                }
            });
            $connector->middleware()->onResponse(function (Response $response) {
                $this->lastResponse = $response;
                if ($response->status() === 200) {
                    try {
                        EmissionJson::object($response->body());
                    } catch (Throwable) {
                        throw new VerificationReadException('ambiguous', 'malformed_or_duplicate_json');
                    }
                }
            });
        }
    }

    public static function forInvoice(User $actor, Invoice $invoice, string $environment, ?array $responses = null): self
    {
        $stored = $invoice->newQuery()->findOrFail($invoice->getKey());
        abort_unless($actor->exists && $stored->user_id === $actor->id, 403);
        abort_unless($stored->isIssued(), 404);
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            throw new VerificationReadException('unavailable', 'explicit_environment_required');
        }
        if ($responses !== null && ! app()->environment('testing')) {
            throw new VerificationReadException('unavailable', 'simulations_testing_only');
        }
        // Origine officielle fixe, indépendante de l'URL /v1.beta du parcours de réception.
        if (rtrim((string) config('services.superpdp.directory_base_url'), '/') !== 'https://api.superpdp.tech') {
            throw new VerificationReadException('unavailable', 'official_origin_required');
        }
        $live = config('superpdp_verification.live_reads_enabled') === true;
        $clientId = config('services.superpdp.client_id');
        $clientId = is_string($clientId) ? $clientId : '';
        $connection = self::connectionFor($stored, $actor->id);
        $expectedId = $connection?->superpdp_company_id;
        $token = null;
        $error = null;
        if (! $connection || $connection->status !== 'connected') {
            $error = 'connection_unavailable';
        } elseif ($environment !== config('services.superpdp.environment') || $connection->environment !== $environment || $connection->oauth_client_id !== $clientId
            || $connection->api_url !== config('services.superpdp.api_url')) {
            $error = 'oauth_environment_or_client_mismatch';
        } elseif (! is_int($expectedId) || $expectedId <= 0) {
            $error = 'provider_company_id_missing';
        } elseif ($clientId === '') {
            $error = 'oauth_client_not_configured';
        } elseif ($connection->tokenIsExpired()) {
            $error = 'access_token_expired';
        } elseif ($live || $responses !== null) {
            try {
                $token = $connection->access_token;
                if (! is_string($token) || $token === '') {
                    $error = 'access_token_missing';
                    $token = null;
                }
            } catch (Throwable) {
                $error = 'credential_unreadable';
            }
        }

        return new self($actor->id, $stored->id, $expectedId, $environment, $clientId, $live, $error, $token, $responses, $connection, $stored);
    }

    private static function connectionFor(Invoice $invoice, int $userId): ?SuperPdpConnection
    {
        $company = Company::on($invoice->getConnectionName())->where('user_id', $userId)->first();
        if (! in_array($invoice->getRawOriginal('company_id'), [null, $company?->id], true)) {
            return null;
        }

        return $company?->superPdpConnection()->first();
    }

    private function binding(SuperPdpConnection $connection): array
    {
        return ['connection_id' => $connection->id, 'credential_sha256' => $connection->credentialGeneration(),
            'company_id' => $connection->company_id, 'provider_company_id' => $connection->superpdp_company_id,
            'environment' => $connection->environment, 'oauth_client_id' => $connection->oauth_client_id, 'api_url' => $connection->api_url,
            'access_expires_at' => $connection->access_token_expires_at->timestamp];
    }

    public function credentialsAreCurrent(): bool
    {
        if ($this->credentialBinding === null || $this->invoice === null
            || ($this->mock === null && config('superpdp_verification.live_reads_enabled') !== true)
            || $this->environment !== config('services.superpdp.environment')
            || $this->expectedClientId !== config('services.superpdp.client_id')
            || $this->credentialBinding['api_url'] !== config('services.superpdp.api_url')) {
            return false;
        }

        $invoice = $this->invoice->fresh();
        $connection = $invoice?->user_id === $this->userId && $invoice->isIssued() ? self::connectionFor($invoice, $this->userId) : null;

        return $connection !== null && $connection->status === 'connected' && ! $connection->tokenIsExpired()
            && $this->binding($connection) === $this->credentialBinding;
    }

    public function directory(string $siren): VerificationObservation
    {
        return $this->observe(fn () => (new FrenchDirectoryConsultationService($this->public->frenchDirectory()))->listEntries($siren), false);
    }

    /** Métadonnées de provenance même en cas d'erreur, sans conserver le corps distant. */
    public function lastObservation(): ?VerificationObservation
    {
        return $this->lastResponse ? VerificationObservation::fromResponse([], $this->lastResponse) : null;
    }

    /** Annuaire public seulement : aucun jeton, lecture vendeur ou rafraîchissement OAuth. */
    public static function forDestination(User $actor, Invoice $invoice, ?array $responses = null): self
    {
        $stored = $invoice->newQuery()->findOrFail($invoice->getKey());
        abort_unless($actor->exists && $stored->user_id === $actor->id, 403);
        abort_unless($stored->isIssued(), 404);
        if ($responses !== null && ! app()->environment(['local', 'testing'])) {
            throw new VerificationReadException('unavailable', 'simulations_local_only');
        }
        if (rtrim((string) config('services.superpdp.directory_base_url'), '/') !== 'https://api.superpdp.tech') {
            throw new VerificationReadException('unavailable', 'official_origin_required');
        }

        return new self($actor->id, $stored->id, null, 'production', '',
            config('superpdp_verification.destination_live_reads_enabled') === true,
            'destination_only_gateway', null, $responses);
    }

    public function company(): VerificationObservation
    {
        return $this->observe(fn () => $this->authenticated->company()->me());
    }

    public function session(): VerificationObservation
    {
        return $this->observe(fn () => $this->authenticated->session()->me());
    }

    public function ownedEntries(): VerificationObservation
    {
        return $this->observe(function () {
            $response = $this->authenticated->directoryEntry()->index();
            if ($response->status() === 200 && ! is_array(json_decode($response->body())->data ?? null)) {
                throw new VerificationReadException('ambiguous', 'owned_directory_list_expected');
            }

            return $response;
        });
    }

    private function observe(callable $operation, bool $authenticated = true): VerificationObservation
    {
        if (! $this->liveEnabled && $this->mock === null) {
            throw new VerificationReadException('unavailable', 'live_reads_disabled');
        }
        if ($authenticated && $this->credentialError !== null) {
            throw new VerificationReadException('unavailable', $this->credentialError);
        }
        $this->lastResponse = null;
        try {
            if ($authenticated && ! $this->credentialsAreCurrent()) {
                throw new VerificationReadException('unavailable', 'oauth_binding_changed');
            }
            $result = $operation();
            $response = $this->lastResponse;
            if ($response === null) {
                throw new VerificationReadException('unavailable', 'response_missing');
            }
            if ($response->status() !== 200) {
                throw new VerificationReadException(in_array($response->status(), [400, 401, 403], true) ? 'refused' : 'unavailable', 'api_http_'.$response->status(), $response->status());
            }
            $data = $result instanceof Response ? EmissionJson::object($response->body()) : $result;

            return VerificationObservation::fromResponse($data, $response);
        } catch (VerificationReadException $exception) {
            throw $exception;
        } catch (FrenchDirectoryConsultationException $exception) {
            throw new VerificationReadException(match ($exception->reason) {
                'authentication' => 'refused', 'malformed_response' => 'ambiguous', default => 'unavailable'
            }, 'directory_'.$exception->reason, $exception->httpStatus);
        } catch (Throwable) {
            throw new VerificationReadException('unavailable', 'transport_or_response_unavailable');
        }
    }

    public function requests(): array
    {
        return array_map(function ($response) {
            $request = $response->getPendingRequest();

            return ['method' => $request->getMethod()->value, 'url' => $request->getUrl(), 'query' => $request->query()->all(),
                'authenticated' => $request->headers()->get('Authorization') !== null];
        }, $this->mock?->getRecordedResponses() ?? []);
    }

    public function __debugInfo(): array
    {
        return ['user_id' => $this->userId, 'invoice_id' => $this->invoiceId, 'live_enabled' => $this->liveEnabled];
    }
}
