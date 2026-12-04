<?php

namespace App\Console\Commands;

use App\Models\SuperPdpConnection;
use App\Services\SuperPdp\SandboxDatabaseIsolation;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use App\Services\SuperPdp\SuperPdpInvoiceService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Throwable;

class SynchronizeSuperPdpInvoices extends Command
{
    /**
     * Nom de la commande Artisan.
     */
    protected $signature = 'superpdp:sync-invoices {--scheduled : Applique le budget de la tâche planifiée}';

    /**
     * Description affichée dans php artisan list.
     */
    protected $description =
        'Synchronise automatiquement les factures reçues depuis SUPER PDP';

    public function handle(
        SuperPdpInvoiceService $invoiceService
    ): int {
        $scheduled = (bool) $this->option('scheduled');
        if ($scheduled && config('services.superpdp.reception_schedule_enabled') !== true) {
            $this->info('Réception automatique SUPER PDP désactivée.');

            return self::SUCCESS;
        }
        $pageBudget = $scheduled ? max(1, min(10, (int) config('services.superpdp.reception_schedule_max_pages', 1))) : null;
        $sandbox = app()->environment('sandbox');
        if ($sandbox) {
            SandboxDatabaseIsolation::assertConfiguredScope();
        }
        $query = SuperPdpConnection::query()
            ->where('status', 'connected')
            ->where('reception_enabled', true);
        $connections = ($sandbox
            ? $query->where('environment', 'sandbox')
            : $query->whereNotNull('access_token'))->lazyById();

        $totalSynchronized = 0;
        $failedConnections = 0;
        $attemptedConnections = 0;

        foreach ($connections as $connection) {
            $attemptedConnections++;
            try {
                $count = $invoiceService->synchronize(
                    $connection,
                    $pageBudget,
                );

                $totalSynchronized += $count;

                $this->info(
                    sprintf(
                        'Entreprise %s : %d facture(s) synchronisée(s).',
                        $connection->company_id,
                        $count
                    )
                );
            } catch (Throwable $exception) {
                $failedConnections++;

                if ($sandbox) {
                    $message = $exception instanceof SandboxOAuthUnavailable
                        ? $exception->getMessage()
                        : SandboxOAuthUnavailable::UNAVAILABLE;
                    logger()->warning($message, ['connection_id' => $connection->id, 'company_id' => $connection->company_id]);
                    $this->error("Entreprise {$connection->company_id} : {$message}");

                    continue;
                }
                logger()->error('Échec de la synchronisation automatique SUPER PDP.', [
                    'connection_id' => $connection->id,
                    'company_id' => $connection->company_id,
                    'error_type' => $exception::class,
                    'http_status' => $exception instanceof RequestException ? $exception->response->status() : null,
                ]);
                $this->error(
                    sprintf(
                        'Entreprise %s : synchronisation échouée.',
                        $connection->company_id
                    )
                );
            }
        }

        if ($attemptedConnections === 0) {
            $this->info('Aucune connexion SUPER PDP active.');

            return self::SUCCESS;
        }

        $this->newLine();

        $this->info(
            sprintf(
                'Synchronisation terminée : %d facture(s), %d échec(s).',
                $totalSynchronized,
                $failedConnections
            )
        );

        return $failedConnections > 0
            ? self::FAILURE
            : self::SUCCESS;
    }
}
