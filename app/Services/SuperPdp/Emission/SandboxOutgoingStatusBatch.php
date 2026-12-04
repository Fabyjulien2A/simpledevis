<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\ElectronicInvoice;
use App\Services\SuperPdp\ReadOnlyOAuthPrerequisiteException;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SuperPdpScopeMismatch;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class SandboxOutgoingStatusBatch
{
    public function __construct(
        private readonly SandboxOutgoingStatusSync $sync,
        private readonly SandboxOutgoingStatusSchedule $schedule,
    ) {}

    public function run(bool $scheduledPilot = false): array
    {
        $summary = ['attempted' => 0, 'completed' => 0, 'failed' => 0, 'stop' => 'done'];
        try {
            $pilotId = SandboxOutgoingStatusBatchRun::configuredPilotInvoiceId();
        } catch (SandboxOutgoingStatusStopped $exception) {
            return array_replace($summary, ['stop' => $exception->reason]);
        }
        if ($scheduledPilot && $pilotId === null) {
            return array_replace($summary, ['stop' => 'pilot_invalid']);
        }
        if (! SandboxOutgoingStatusBatchRun::enabled()) {
            return array_replace($summary, ['stop' => 'disabled']);
        }

        SandboxOutgoingStatusContext::assertConsole();
        SandboxOutgoingStatusContext::assertSandboxScope();
        if ($scheduledPilot && (app()->isDownForMaintenance()
            || ! (new CronExpression(SandboxOutgoingStatusBatchRun::CRON))->isDue(now()->toDateTimeString()))) {
            return array_replace($summary, ['stop' => 'pilot_outside_slot']);
        }
        $db = $this->schedule->database();
        $key = SandboxOutgoingStatusBatchRun::LOCK;
        if ($db->selectOne('SELECT IS_USED_LOCK(?) AS holder', [$key], false)?->holder !== null) {
            return array_replace($summary, ['stop' => 'busy']);
        }
        $acquired = (string) $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key], false)?->acquired;
        if ($acquired === '0') {
            return array_replace($summary, ['stop' => 'busy']);
        }
        if ($acquired !== '1') {
            throw new RuntimeException('Verrou global du suivi sortant indisponible.');
        }

        try {
            $run = new SandboxOutgoingStatusBatchRun($db, config('superpdp_sandbox.outgoing_status_auto_sync'), $pilotId);
            $afterCompany = (int) $this->schedule->control()->last_company_id;
            $attempted = [];
            while (count($attempted) < ($pilotId === null ? $run->settings['invoices'] : 1)) {
                $run->requestTimeout();
                $this->schedule->assertQuotaAvailable(required: true);
                $candidate = $this->schedule->next($afterCompany, $attempted, $pilotId);
                if ($candidate === null) {
                    if ($pilotId !== null) {
                        throw new SandboxOutgoingStatusStopped('pilot_ineligible');
                    }
                    break;
                }
                $run->assertPilotScope((int) $candidate->invoice_id);
                if ($pilotId !== null && $candidate->next_attempt_at !== null
                    && CarbonImmutable::parse($candidate->next_attempt_at)->isFuture()) {
                    $summary['stop'] = 'pilot_not_due';
                    break;
                }

                if ($pilotId === null) {
                    $this->schedule->claim($run, $candidate);
                }
                $attempted[] = $candidate->record_id;
                $afterCompany = (int) $candidate->company_id;
                $summary['attempted']++;
                $outcome = $this->process($run, $candidate);
                if ($outcome === 'completed') {
                    $summary['completed']++;
                } elseif ($outcome === 'quota') {
                    $summary['stop'] = 'quota';
                    break;
                } elseif (! in_array($outcome, ['busy', 'oauth_budget'], true)) {
                    $summary['failed']++;
                }
            }
        } catch (SandboxOutgoingStatusStopped $exception) {
            $summary['stop'] = $exception->reason;
        } catch (SandboxOutgoingStatusFailure $exception) {
            $summary['stop'] = $exception->reason;
        } finally {
            try {
                $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$key], false);
            } catch (Throwable) {
                // A lost session releases its MySQL locks.
            }
        }

        return $summary;
    }

    private function process(SandboxOutgoingStatusBatchRun $run, object $candidate): string
    {
        $generation = null;
        $retryAt = null;
        try {
            $result = $this->sync->synchronizeFromConsole((int) $candidate->invoice_id, $run, [
                'company' => (int) $candidate->company_id,
                'record' => (int) $candidate->record_id,
                'attempt' => (int) $candidate->attempt_id,
                'connection' => (int) $candidate->connection_id,
            ]);
            if ($result === null) {
                return 'busy';
            }
            $next = $this->nextAfterSuccess($run, $candidate, $result);
            $this->schedule->finish($run, $candidate, $next, 0);

            return 'completed';
        } catch (SandboxOutgoingStatusStopped $exception) {
            throw $exception;
        } catch (SandboxOutgoingStatusFailure $exception) {
            $reason = $exception->reason;
            $generation = $exception->credentialGeneration;
            $retryAt = $exception->retryAt;
        } catch (SandboxOAuthUnavailable $exception) {
            $reason = match ($exception->getMessage()) {
                SandboxOAuthUnavailable::RECONNECT => 'oauth_reconnect',
                SandboxOAuthUnavailable::RENEW => 'oauth_renew',
                SandboxOAuthUnavailable::BUSY => 'oauth_busy',
                default => 'oauth_unavailable',
            };
            if ($reason === 'oauth_reconnect') {
                $generation = SandboxOutgoingStatusSchedule::generation($candidate->access_token, $candidate->refresh_token);
            }
        } catch (ReadOnlyOAuthPrerequisiteException $exception) {
            $renewable = in_array($exception->reason, [
                'access_token_expiry_missing', 'access_token_expired', 'access_token_expiring_soon', 'access_token_missing',
            ], true);
            $reason = $renewable ? 'oauth_renew' : 'oauth_reconnect';
            if (! $renewable) {
                $generation = SandboxOutgoingStatusSchedule::generation($candidate->access_token, $candidate->refresh_token);
            }
        } catch (SuperPdpScopeMismatch|RecordsNotFoundException|MultipleRecordsFoundException|HttpExceptionInterface) {
            if ($run->pilotInvoiceId !== null) {
                throw new SandboxOutgoingStatusStopped('pilot_ineligible');
            }
            $reason = 'binding';
        } catch (ValidationException) {
            $reason = 'payload';
        } catch (Throwable) {
            $reason = 'local_failure';
        }

        $run->assertOwned();
        logger()->warning('Suivi sortant sandbox différé.', [
            'reason' => $reason, 'company_id' => $candidate->company_id,
            'invoice_id' => $candidate->invoice_id, 'connection_id' => $candidate->connection_id,
            'quota_until' => $retryAt?->toIso8601String(),
        ]);
        if ($generation !== null) {
            $this->schedule->finish($run, $candidate, now()->toImmutable(), 0, $generation);
        } elseif (! in_array($reason, ['quota', 'oauth_budget'], true)) {
            $failures = min(16, (int) $candidate->failures + 1);
            $max = $run->settings['retry_max_minutes'];
            $minutes = $reason === 'binding' ? $max : min($max, $run->settings['retry_minutes'] * (2 ** ($failures - 1)));
            $this->schedule->finish($run, $candidate, now()->toImmutable()->addMinutes($minutes), $failures);
        }

        return $reason;
    }

    private function nextAfterSuccess(SandboxOutgoingStatusBatchRun $run, object $candidate, array $result): CarbonImmutable
    {
        $now = now()->toImmutable();
        if ($result['has_after']) {
            return $now;
        }

        $registry = ElectronicInvoice::on(SandboxDatabaseIsolation::CONNECTION)->findOrFail($candidate->record_id);
        $acceptedAt = $registry->sent_at ?? ($candidate->finished_at === null ? null : CarbonImmutable::parse($candidate->finished_at));
        if ($acceptedAt === null || $acceptedAt->gt($now->subDays($run->settings['old_days']))) {
            return $run->nextCycle($run->settings['recent_minutes']);
        }
        $minutes = match (true) {
            $registry->business_status === 'fr:212' => $run->settings['collected_minutes'],
            $result['processed'] === 0 => $run->settings['stable_minutes'],
            default => $run->settings['recent_minutes'],
        };

        return $run->nextCycle($minutes);
    }
}
