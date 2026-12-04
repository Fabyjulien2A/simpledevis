<?php

namespace App\Console\Commands;

use App\Services\SuperPdp\Emission\SandboxOutgoingStatusBatch;
use Illuminate\Console\Command;
use Throwable;

final class SynchronizeSuperPdpOutgoingStatuses extends Command
{
    protected $signature = 'superpdp:sync-outgoing-statuses
        {--pilot-scheduled : Exécute uniquement le pilote aux créneaux du suivi sortant}';

    protected $description = 'Actualise les statuts des factures sortantes acceptées dans le sandbox SUPER PDP';

    public function handle(SandboxOutgoingStatusBatch $batch): int
    {
        $scheduledPilot = (bool) $this->option('pilot-scheduled');
        if (! app()->environment('sandbox')) {
            $this->info('Suivi sortant automatique désactivé.');

            return $scheduledPilot ? self::FAILURE : self::SUCCESS;
        }
        try {
            $result = $batch->run($scheduledPilot);
        } catch (Throwable) {
            logger()->error('Suivi sortant sandbox indisponible.', ['reason' => 'batch_unavailable']);
            $this->error('Suivi sortant sandbox indisponible.');

            return self::FAILURE;
        }

        if (! $scheduledPilot && $result['stop'] === 'disabled' && $result['attempted'] === 0) {
            $this->info('Suivi sortant automatique désactivé.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Suivi sortant sandbox : %d tentative(s), %d terminée(s), %d échec(s) [%s].',
            $result['attempted'], $result['completed'], $result['failed'], $result['stop']));
        if ($scheduledPilot) {
            logger()->notice('Bilan du créneau pilote sortant sandbox.', $result);
        }
        if ($result['stop'] === 'lock_lost') {
            logger()->error('Suivi sortant sandbox interrompu.', ['reason' => 'lock_lost']);
        }

        return $result['failed'] > 0
            || in_array($result['stop'], ['lock_lost', 'pilot_invalid', 'pilot_ineligible', 'pilot_scope'], true)
            || ($scheduledPilot && $result['stop'] === 'disabled') ? self::FAILURE : self::SUCCESS;
    }
}
