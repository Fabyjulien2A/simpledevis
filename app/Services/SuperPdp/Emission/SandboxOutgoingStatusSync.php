<?php

namespace App\Services\SuperPdp\Emission;

use App\Models\ElectronicInvoice;
use App\Models\ElectronicInvoiceStatus;
use App\Models\Invoice;
use App\Models\User;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SuperPdpEventPresentation;
use App\Services\SuperPdp\SuperPdpScopeMismatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Database\RecordsNotFoundException;
use RuntimeException;
use Throwable;

final class SandboxOutgoingStatusSync
{
    private const MAX_PAGES = 3;

    public function __construct(private readonly OutgoingEmission $emission, private readonly SandboxOutgoingStatusTransport $reader) {}

    public function forDisplay(User $actor, Invoice $invoice): ?array
    {
        if (! app()->environment('sandbox') || ! $invoice->isIssued()) {
            return null;
        }
        $record = $this->registry($invoice);
        if ($record === null) {
            return null;
        }
        try {
            SandboxDatabaseIsolation::assertConfiguredScope();
        } catch (SuperPdpScopeMismatch) {
            return null;
        }
        $deposit = $this->emission->consult($actor, $invoice);
        $result = ['deposit' => $deposit['label'], 'eligible' => false, 'enabled' => false];
        if ($deposit['state'] !== 'accepted') {
            return $result;
        }
        try {
            $this->reader->assertLocalBinding($actor, $record);
        } catch (SuperPdpScopeMismatch|RecordsNotFoundException|MultipleRecordsFoundException) {
            return $result;
        }
        $events = $record->statuses()->whereNotNull('event_key')->orderBy('provider_event_id')->orderBy('id')->get()
            ->map(function (ElectronicInvoiceStatus $event) {
                $message = $event->payload['status_text'] ?? null;

                return ['presentation' => SuperPdpEventPresentation::fromProvider($event->status, is_string($message) ? $message : null),
                    'at' => $this->eventDate($event->payload['created_at'] ?? null)];
            })->sortBy(fn (array $entry) => $entry['at'])->values();

        $hasSyncTimestamp = array_key_exists('last_status_sync_at', $record->getAttributes());

        return array_replace($result, ['eligible' => true,
            'enabled' => $this->readEnabled() && $hasSyncTimestamp,
            'remote_id' => $record->provider_invoice_id, 'last_sync' => $hasSyncTimestamp ? $record->last_status_sync_at : null,
            'latest' => $events->last(fn (array $entry) => $entry['presentation']->category !== 'unknown'),
            'events' => $events]);
    }

    public function recordForSync(User $actor, int $invoiceId): ElectronicInvoice
    {
        abort_unless(app()->environment('sandbox') && $this->readEnabled(), 404);
        SandboxDatabaseIsolation::assertConfiguredScope();
        $invoice = Invoice::on(SandboxDatabaseIsolation::CONNECTION)->findOrFail($invoiceId);
        abort_unless($actor->exists && $invoice->user_id === $actor->id, 403);
        $record = $this->registry($invoice);
        abort_unless($invoice->isIssued() && $record !== null && $record->status === 'accepted', 404);
        abort_unless($this->emission->consult($actor, $invoice)['state'] === 'accepted', 404);
        $this->assertSyncSchema($record);
        $this->reader->assertLocalBinding($actor, $record);

        return $record;
    }

    /** Null indicates that another request holds the invoice lock. */
    public function synchronize(User $actor, ElectronicInvoice $record): ?array
    {
        return $this->synchronizeWithLock($record, $actor);
    }

    /** The console supplies an invoice ID. Ownership is resolved under the shared invoice lock. */
    public function synchronizeFromConsole(int $invoiceId, ?SandboxOutgoingStatusBatchRun $batch = null, array $expectedBinding = []): ?array
    {
        SandboxOutgoingStatusContext::assertConsole();
        SandboxOutgoingStatusContext::assertConsoleInvoice($invoiceId, $batch);
        $this->reader->assertAvailable();
        $record = ElectronicInvoice::on(SandboxDatabaseIsolation::CONNECTION)->where('invoice_id', $invoiceId)->sole();

        return $this->synchronizeWithLock($record, batch: $batch, expectedBinding: $expectedBinding);
    }

    private function synchronizeWithLock(ElectronicInvoice $record, ?User $webActor = null,
        ?SandboxOutgoingStatusBatchRun $batch = null, array $expectedBinding = []): ?array
    {
        $this->reader->assertAvailable($record);
        $db = $record->getConnection();
        $key = SandboxOutgoingStatusContext::lockKey($record->invoice_id);
        $acquired = (string) $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key], false)?->acquired;
        if ($acquired === '0') {
            return null;
        }
        if ($acquired !== '1') {
            throw new RuntimeException('Verrou de suivi indisponible.');
        }
        $assertLock = fn () => SandboxOutgoingStatusContext::assertInvoiceLock($db, $record->invoice_id);
        try {
            $actor = $webActor ?? SandboxOutgoingStatusContext::forLockedInvoice($record->invoice_id, $batch, $expectedBinding);
            $this->reader->assertLocalBinding($actor, $record);
            $this->assertSyncSchema($record->newQuery()->findOrFail($record->id));
            $processed = 0;
            $maxPages = $batch?->settings['pages'] ?? self::MAX_PAGES;
            for ($page = 0; $page < $maxPages; $page++) {
                $batch?->requestTimeout();
                $assertLock();
                $result = $this->emission->syncEvents($actor, $record, $this->reader,
                    function (ElectronicInvoice $locked) use ($assertLock, $batch): void {
                        $batch?->assertOwned();
                        $assertLock();
                        $locked->last_status_sync_at = now();
                    });
                $processed += $result['processed'];
                if (! $result['has_after']) {
                    break;
                }
            }

            return ['processed' => $processed, 'has_after' => $result['has_after']];
        } finally {
            try {
                $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$key], false);
            } catch (Throwable) {
                // A closed database session releases its lock.
            }
        }
    }

    private function assertSyncSchema(ElectronicInvoice $record): void
    {
        if (! array_key_exists('last_status_sync_at', $record->getAttributes())) {
            throw new RuntimeException('Le suivi sortant nécessite le schéma local à jour.');
        }
    }

    private function registry(Invoice $invoice): ?ElectronicInvoice
    {
        return $invoice->electronicInvoices()->where('dispatch_key', 'superpdp:'.$invoice->id)
            ->where('environment', 'sandbox')->where('execution_mode', 'sandbox')->first();
    }

    private function readEnabled(): bool
    {
        return config('superpdp_sandbox.outgoing_status_read_enabled') === true;
    }

    private function eventDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/D', $value)) {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($value);

            return CarbonImmutable::getLastErrors() === false ? $date->utc() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
