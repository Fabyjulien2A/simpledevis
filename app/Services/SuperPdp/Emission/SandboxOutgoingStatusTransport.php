<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\ElectronicInvoice;
use App\Models\SuperPdpConnection;
use App\Models\User;
use App\Services\SuperPdp\SuperPdpOAuthService;
use App\Services\SuperPdp\SuperPdpScopeMismatch;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class SandboxOutgoingStatusTransport
{
    public function __construct(private readonly SuperPdpOAuthService $oauth, private readonly SandboxOutgoingStatusSchedule $schedule) {}

    public function assertAvailable(?ElectronicInvoice $record = null): void
    {
        if (config('superpdp_sandbox.outgoing_status_read_enabled') !== true) {
            throw new RuntimeException('Le suivi sortant sandbox est indisponible.');
        }
        SandboxOutgoingStatusContext::assertSandboxScope($record);
    }

    public function assertLocalBinding(User|SandboxOutgoingStatusContext $actor, ElectronicInvoice $record): void
    {
        SandboxOutgoingStatusContext::resolveBinding($actor, $record);
    }

    /** @return array{page: array, binding: array, cursor: ?int} */
    public function readPage(User|SandboxOutgoingStatusContext $actor, ElectronicInvoice $record): array
    {
        $this->assertAvailable($record);
        if ($record->getConnection()->transactionLevel() !== 0) {
            throw new RuntimeException('La lecture des statuts exige une requête hors transaction.');
        }

        [$binding, $token, $cursor] = $this->access($actor, $record);
        $page = $this->readWithBinding($actor, $record, $binding, $token, $cursor);
        if ($page === null && config('superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled') === true) {
            [$binding, $token] = $this->access($actor, $record, $binding, $token);
            // Under a new bearer, re-establish the remote binding before collecting events.
            $page = $this->readWithBinding($actor, $record, $binding, $token, $cursor);
        }
        if ($page === null) {
            $generation = config('superpdp_sandbox.outgoing_status_oauth_auto_refresh_enabled') === true
                ? $binding['credential'] : null;
            throw new SandboxOutgoingStatusFailure('oauth_invalid_token', credentialGeneration: $generation);
        }

        return ['page' => $page, 'binding' => $binding, 'cursor' => $cursor];
    }

    private function readWithBinding(User|SandboxOutgoingStatusContext $actor, ElectronicInvoice $record, array $binding,
        #[\SensitiveParameter] string $token, ?int $cursor): ?array
    {
        $id = $binding['remote_invoice'];
        if ($actor instanceof SandboxOutgoingStatusContext && $actor->batch?->pilotInvoiceId !== null) {
            $this->assertBinding($actor, $record, $binding);
        }
        $remote = $this->get($actor, $token, '/invoices/'.$id);
        if ($remote === null) {
            return null;
        }
        if (($remote['id'] ?? null) !== $id || ($remote['company_id'] ?? null) !== $binding['provider_company']
            || ($remote['direction'] ?? null) !== 'out' || ($remote['external_id'] ?? null) !== $binding['attempt_reference']) {
            throw new SuperPdpScopeMismatch('La facture distante ne correspond pas au dépôt sortant enregistré.');
        }

        $this->assertBinding($actor, $record, $binding);
        $limit = $actor instanceof SandboxOutgoingStatusContext ? ($actor->batch?->settings['page_size'] ?? 100) : 100;
        $query = ['invoice_id' => $id, 'limit' => $limit];
        if ($cursor !== null) {
            $query['starting_after_id'] = $cursor;
        }

        $page = $this->get($actor, $token, '/invoice_events', $query);
        if ($actor instanceof SandboxOutgoingStatusContext && $actor->batch !== null
            && is_array($page['data'] ?? null) && count($page['data']) > $limit) {
            throw new SandboxOutgoingStatusFailure('payload');
        }

        return $page;
    }

    private function access(User|SandboxOutgoingStatusContext $actor, ElectronicInvoice $record, ?array $previous = null,
        #[\SensitiveParameter] ?string $rejectedToken = null): array
    {
        [$binding, $company, $connection, $cursor] = SandboxOutgoingStatusContext::resolveBinding($actor, $record);
        if ($previous !== null) {
            $this->assertSameBinding($binding, array_diff_key($previous, ['credential' => true]));
        }

        $console = $actor instanceof SandboxOutgoingStatusContext ? $actor : null;
        $this->requestTimeout($actor);
        $authorized = $this->oauth->sandboxAccessForOutgoingStatuses($company, $connection, $rejectedToken, $console);
        if ($authorized !== $connection) {
            [$current, $company, $connection] = SandboxOutgoingStatusContext::resolveBinding($actor, $record);
            $this->assertSameBinding($current, $binding);
            $this->assertSameBinding($this->credentialBinding($connection), $this->credentialBinding($authorized));
        }

        return [$binding + $this->credentialBinding($connection),
            $this->oauth->existingAccessTokenForOutgoingStatuses($company, $connection, $console), $cursor];
    }

    public function assertBinding(User|SandboxOutgoingStatusContext $actor, ElectronicInvoice $record, array $expected, bool $lock = false): void
    {
        $this->assertAvailable($record);
        [$current, $company, $connection] = SandboxOutgoingStatusContext::resolveBinding($actor, $record, $lock);
        $console = $actor instanceof SandboxOutgoingStatusContext ? $actor : null;
        $this->oauth->existingAccessTokenForOutgoingStatuses($company, $connection, $console);
        $this->assertSameBinding($current + $this->credentialBinding($connection), $expected);
    }

    private function assertSameBinding(array $current, array $expected): void
    {
        if ($current !== $expected) {
            throw new SuperPdpScopeMismatch('Le rattachement ou la connexion OAuth du suivi sortant a changé.');
        }
    }

    private function credentialBinding(SuperPdpConnection $connection): array
    {
        return ['credential' => SandboxOutgoingStatusSchedule::generation(
            $connection->getRawOriginal('access_token'), $connection->getRawOriginal('refresh_token')
        )];
    }

    private function requestTimeout(User|SandboxOutgoingStatusContext $actor): float
    {
        $this->schedule->assertQuotaAvailable(required: $actor instanceof SandboxOutgoingStatusContext && $actor->batch !== null);

        return $actor instanceof SandboxOutgoingStatusContext ? $actor->requestTimeout() : 30;
    }

    private function get(User|SandboxOutgoingStatusContext $actor, #[\SensitiveParameter] string $token, string $path, array $query = []): ?array
    {
        $timeout = $this->requestTimeout($actor);
        try {
            $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->withOptions(['verify' => true])
                ->connectTimeout(min(5, $timeout))->timeout($timeout)
                ->get(SandboxEmissionAuthorization::API_URL.$path, $query);
        } catch (ConnectionException $exception) {
            $previous = $exception->getPrevious();
            $timedOut = ($previous instanceof ConnectException && ($previous->getHandlerContext()['errno'] ?? null) === 28)
                || preg_match('/timed out|timeout/i', $exception->getMessage()) === 1;
            throw new SandboxOutgoingStatusFailure($timedOut ? 'timeout' : 'transport');
        } catch (Throwable) {
            throw new SandboxOutgoingStatusFailure('transport');
        }

        if ($response->status() === 200) {
            try {
                return EmissionJson::object($response->body());
            } catch (Throwable) {
                throw new SandboxOutgoingStatusFailure('payload');
            }
        }
        if (SuperPdpOAuthService::responseRejectsAccessToken($response)) {
            return null;
        }
        if ($response->status() === 429) {
            throw $this->schedule->rateLimited($response->header('Retry-After'));
        }
        $reason = match (true) {
            $response->serverError() => 'server',
            in_array($response->status(), [401, 403], true) => 'oauth_denied',
            $response->status() === 404 => 'binding',
            default => 'http',
        };
        throw new SandboxOutgoingStatusFailure($reason);
    }
}
