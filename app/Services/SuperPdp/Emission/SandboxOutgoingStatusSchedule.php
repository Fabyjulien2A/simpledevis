<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\ElectronicInvoice;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use RuntimeException;

final class SandboxOutgoingStatusSchedule
{
    private const CONTROL = 'sandbox_outgoing_status_control';
    private const INVOICES = 'sandbox_outgoing_status_invoices';
    private const CONNECTIONS = 'sandbox_outgoing_status_connections';

    public function database(): Connection
    {
        return ElectronicInvoice::resolveConnection(SandboxDatabaseIsolation::CONNECTION);
    }

    public function control(): object
    {
        return $this->database()->table(self::CONTROL)->find(1)
            ?? throw new RuntimeException('État du suivi sortant sandbox indisponible.');
    }

    public function rateLimited(?string $header): SandboxOutgoingStatusFailure
    {
        $until = $this->retryAfter($header);
        $this->pauseUntil($until);

        return new SandboxOutgoingStatusFailure('quota', $until);
    }

    private function retryAfter(?string $header): CarbonImmutable
    {
        $now = now()->toImmutable();
        $header = trim($header ?? '');
        if (ctype_digit($header)) {
            $latest = CarbonImmutable::parse('9999-12-31 23:59:59', $now->timezone);
            $seconds = min((float) $header, $latest->getTimestamp() - $now->getTimestamp());

            return $now->addSeconds((int) $seconds);
        }
        if ($header !== '') {
            $date = DateTimeImmutable::createFromFormat(DateTimeInterface::RFC7231, $header, new DateTimeZone('GMT'));
            if ($date !== false && $date->format(DateTimeInterface::RFC7231) === $header && $date > $now) {
                return CarbonImmutable::instance($date)->setTimezone($now->timezone);
            }
        }

        return $now->addMinutes(config('superpdp_sandbox.outgoing_status_auto_sync.quota_minutes'));
    }

    private function pauseUntil(CarbonImmutable $until): void
    {
        $db = $this->database();
        if ($db->getSchemaBuilder()->hasTable(self::CONTROL)) {
            $db->table(self::CONTROL)->where('id', 1)
                ->where(fn (Builder $row) => $row->whereNull('quota_until')->orWhere('quota_until', '<', $until))
                ->update(['quota_until' => $until]);
        }
    }

    public function assertQuotaAvailable(bool $required = false): void
    {
        // Existing manual installations can read statuses before deploying the batch schema.
        if (! $required && ! $this->database()->getSchemaBuilder()->hasTable(self::CONTROL)) {
            return;
        }
        $stored = $this->control()->quota_until;
        $until = $stored === null ? null : CarbonImmutable::parse($stored);
        if ($until?->isFuture()) {
            throw new SandboxOutgoingStatusFailure('quota', $until);
        }
    }

    public function next(int $afterCompany, array $attempted, ?int $pilotInvoiceId = null): ?object
    {
        $db = $this->database();
        $sqlite = $db->getQueryGrammar() instanceof SQLiteGrammar;
        $dispatch = $sqlite ? "'superpdp:' || invoice.id" : "CONCAT('superpdp:', invoice.id)";
        $remote = $sqlite ? "'sandbox:' || registry.provider_company_id || ':' || registry.provider_invoice_id"
            : "CONCAT('sandbox:', registry.provider_company_id, ':', registry.provider_invoice_id)";

        return $db->table('electronic_invoices as registry')
            ->join('invoices as invoice', 'invoice.id', '=', 'registry.invoice_id')
            ->join('companies as company', 'company.user_id', '=', 'invoice.user_id')
            ->join('superpdp_connections as oauth', 'oauth.company_id', '=', 'company.id')
            ->join('electronic_invoice_attempts as attempt', 'attempt.electronic_invoice_id', '=', 'registry.id')
            ->leftJoin(self::INVOICES.' as timing', 'timing.electronic_invoice_id', '=', 'registry.id')
            ->when($pilotInvoiceId !== null, fn (Builder $query) => $query->where('invoice.id', $pilotInvoiceId))
            ->where('invoice.document_status', 'issued')
            ->when($db->getSchemaBuilder()->hasColumn('invoices', 'company_id'),
                fn (Builder $query) => $query->where(fn (Builder $row) => $row->whereNull('invoice.company_id')
                    ->orWhereColumn('invoice.company_id', 'company.id')))
            ->where('registry.environment', 'sandbox')->where('registry.execution_mode', 'sandbox')
            ->where('registry.status', 'accepted')->where('registry.provider_invoice_id', '>', 0)
            ->where('registry.provider_company_id', '>', 0)
            ->whereRaw("registry.dispatch_key = ($dispatch)")->whereRaw("registry.provider_binding_key = ($remote)")
            ->whereRaw('LENGTH(registry.cii_sha256) = 64')->whereRaw('LENGTH(attempt.reference) = 36')
            ->where('oauth.environment', 'sandbox')->where('oauth.status', 'connected')
            ->where('oauth.api_url', SandboxEmissionAuthorization::API_URL)
            ->where('oauth.oauth_client_id', config('services.superpdp.client_id'))
            ->whereColumn('registry.provider_company_id', 'oauth.superpdp_company_id')
            ->where('attempt.status', 'accepted')->whereColumn('attempt.provider_invoice_id', 'registry.provider_invoice_id')
            ->whereColumn('attempt.cii_sha256', 'registry.cii_sha256')
            ->whereNotExists(fn (Builder $row) => $row->from('electronic_invoice_attempts as later')
                ->whereColumn('later.electronic_invoice_id', 'registry.id')->whereColumn('later.number', '>', 'attempt.number'))
            ->whereNotExists(fn (Builder $row) => $row->from('electronic_invoices as other_registry')
                ->whereColumn('other_registry.invoice_id', 'invoice.id')->whereColumn('other_registry.id', '<>', 'registry.id'))
            ->whereNotExists(fn (Builder $row) => $row->from('companies as other_company')
                ->whereColumn('other_company.user_id', 'invoice.user_id')->whereColumn('other_company.id', '<>', 'company.id'))
            ->whereNotExists(fn (Builder $row) => $row->from('superpdp_connections as other_oauth')
                ->whereColumn('other_oauth.company_id', 'company.id')->whereColumn('other_oauth.id', '<>', 'oauth.id'))
            ->when($pilotInvoiceId === null, fn (Builder $query) => $query
                ->where(fn (Builder $row) => $row->whereNull('timing.next_attempt_at')->orWhere('timing.next_attempt_at', '<=', now())))
            ->whereNotIn('registry.id', $attempted)->whereNotIn('oauth.id', $this->suspendedConnectionIds())
            ->orderByRaw('CASE WHEN company.id > ? THEN 0 ELSE 1 END', [$afterCompany])->orderBy('company.id')
            ->orderByRaw('COALESCE(timing.next_attempt_at, registry.sent_at, registry.created_at) ASC')
            ->orderBy('registry.id')
            ->first(['registry.id as record_id', 'invoice.id as invoice_id', 'company.id as company_id',
                'oauth.id as connection_id', 'oauth.access_token', 'oauth.refresh_token', 'timing.failures',
                'attempt.id as attempt_id', 'attempt.finished_at', 'timing.next_attempt_at']);
    }

    public function claim(SandboxOutgoingStatusBatchRun $run, object $candidate): void
    {
        $db = $this->database();
        $db->transaction(function () use ($db, $run, $candidate): void {
            $run->assertOwned();
            $run->assertPilotScope((int) $candidate->invoice_id);
            $db->table(self::CONTROL)->where('id', 1)->update(['last_company_id' => $candidate->company_id]);
            // If interrupted, the invoice stays due and the next company still gets its turn.
            $this->writeTiming($candidate, now()->toImmutable(), (int) $candidate->failures);
            $run->assertOwned();
        });
    }

    public function finish(SandboxOutgoingStatusBatchRun $run, object $candidate, CarbonImmutable $nextAttempt, int $failures,
        ?string $suspendedGeneration = null): void
    {
        $db = $this->database();
        $db->transaction(function () use ($db, $run, $candidate, $nextAttempt, $failures, $suspendedGeneration): void {
            $run->assertOwned();
            $run->assertPilotScope((int) $candidate->invoice_id);
            if ($suspendedGeneration !== null) {
                $db->table(self::CONNECTIONS)->upsert([
                    'superpdp_connection_id' => $candidate->connection_id,
                    'suspended_generation' => $suspendedGeneration,
                ], ['superpdp_connection_id'], ['suspended_generation']);
            }
            $this->writeTiming($candidate, $nextAttempt, $failures);
            $run->assertOwned();
        });
    }

    private function writeTiming(object $candidate, CarbonImmutable $nextAttempt, int $failures): void
    {
        $this->database()->table(self::INVOICES)->upsert([
            'electronic_invoice_id' => $candidate->record_id,
            'next_attempt_at' => $nextAttempt,
            'failures' => $failures,
        ], ['electronic_invoice_id'], ['next_attempt_at', 'failures']);
    }

    public static function generation(?string $accessToken, ?string $refreshToken): string
    {
        // Inputs are encrypted SQL columns, never decrypted tokens.
        return hash('sha256', $accessToken."\0".$refreshToken);
    }

    private function suspendedConnectionIds(): array
    {
        return $this->database()->table(self::CONNECTIONS.' as paused')
            ->join('superpdp_connections as oauth', 'oauth.id', '=', 'paused.superpdp_connection_id')
            ->where('oauth.status', 'connected')->get(['oauth.id', 'oauth.access_token', 'oauth.refresh_token', 'paused.suspended_generation'])
            ->filter(fn (object $row) => $row->suspended_generation === self::generation($row->access_token, $row->refresh_token))
            ->pluck('id')->all();
    }
}
