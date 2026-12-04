<?php

namespace App\Services\SuperPdp\Emission;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/** A single run owns its mutex on the same SQL session as the invoice locks. */
final class SandboxOutgoingStatusBatchRun
{
    public const LOCK = 'simpledevis:sandbox:outgoing-status-batch';

    public const CRON = '5,20,35,50 * * * *';

    private readonly int $deadline;

    private readonly CarbonImmutable $slot;

    public function __construct(
        private readonly Connection $db,
        public readonly array $settings,
        public readonly ?int $pilotInvoiceId,
    ) {
        $this->deadline = hrtime(true) + $settings['seconds'] * 1_000_000_000;
        $this->slot = now()->toImmutable()->subMinutes(5)->floorMinutes(15)->addMinutes(5);
    }

    public function nextCycle(int $minutes): CarbonImmutable
    {
        return $this->slot->addMinutes($minutes)->max(now()->toImmutable());
    }

    public static function enabled(): bool
    {
        return config('superpdp_sandbox.outgoing_status_auto_sync_enabled') === true
            && config('superpdp_sandbox.outgoing_status_read_enabled') === true;
    }

    public static function configuredPilotInvoiceId(): ?int
    {
        $enabled = config('superpdp_sandbox.outgoing_status_pilot_enabled');
        $value = config('superpdp_sandbox.outgoing_status_pilot_invoice_id');
        if ($enabled === false && $value === null) {
            return null;
        }
        if ($enabled !== true || (! is_int($value) && ! is_string($value))
            || ! preg_match('/\A[1-9][0-9]*\z/', (string) $value)
            || ($id = filter_var($value, FILTER_VALIDATE_INT)) === false) {
            throw new SandboxOutgoingStatusStopped('pilot_invalid');
        }

        return $id;
    }

    public function assertPilotScope(?int $invoiceId = null): void
    {
        if (self::configuredPilotInvoiceId() !== $this->pilotInvoiceId
            || ($invoiceId !== null && $this->pilotInvoiceId !== null && $invoiceId !== $this->pilotInvoiceId)) {
            throw new SandboxOutgoingStatusStopped('pilot_scope');
        }
    }

    public function assertOwned(): void
    {
        $owned = $this->db->selectOne('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS owned', [self::LOCK], false)?->owned;
        if ((string) $owned !== '1') {
            throw new SandboxOutgoingStatusStopped('lock_lost');
        }
    }

    /** Leave the OAuth exchange and identity verification enough time to finish safely. */
    public function requestTimeout(bool $renewal = false): float
    {
        $this->assertOwned();
        if (! self::enabled()) {
            throw new SandboxOutgoingStatusStopped('disabled');
        }
        $this->assertPilotScope();
        $remaining = ($this->deadline - hrtime(true)) / 1_000_000_000;
        if ($remaining < 0.01) {
            throw new SandboxOutgoingStatusStopped('budget');
        }
        if ($renewal && $remaining < 65) {
            throw new SandboxOutgoingStatusFailure('oauth_budget');
        }

        return min(30, $remaining);
    }
}
