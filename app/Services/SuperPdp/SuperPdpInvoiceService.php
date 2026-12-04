<?php

namespace App\Services\SuperPdp;

use App\Models\Company;
use App\Models\SupplierInvoice;
use App\Models\SuperPdpConnection;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class SuperPdpInvoiceService
{
    public function __construct(private readonly SuperPdpOAuthService $oauthService) {}

    /**
     * Récupère une page de factures depuis SUPER PDP.
     *
     * @throws RequestException
     */
    public function fetchInvoices(
        SuperPdpConnection $connection,
        ?int $startingAfterId = null
    ): array {
        $query = [
            'direction' => 'in',
            'order' => 'asc',
        ];

        if ($startingAfterId !== null && $startingAfterId > 0) {
            $query['starting_after_id'] = $startingAfterId;
        }

        return $this->readInvoices($connection, '/invoices', $query);
    }

    /**
     * Récupère le détail complet d’une facture SUPER PDP.
     *
     * @throws RequestException
     */
    public function fetchInvoice(
        SuperPdpConnection $connection,
        int $invoiceId
    ): array {
        return $this->readInvoices($connection, '/invoices/'.$invoiceId);
    }

    public function synchronizePurchaseEvents(SuperPdpConnection $connection, SupplierInvoice $invoice): int
    {
        $this->assertPurchaseBinding($connection, $invoice);
        $cursor = (int) $invoice->events()->reorder()->max('superpdp_event_id');
        $added = 0;

        for ($page = 0; $page < 5; $page++) {
            $response = $this->readInvoices($connection, '/invoice_events', [
                'invoice_id' => $invoice->superpdp_invoice_id,
                'starting_after_id' => $cursor,
                'limit' => 100,
            ]);
            $events = $response['data'] ?? null;
            $hasAfter = $response['has_after'] ?? null;
            if (! is_array($events) || ! array_is_list($events) || ! is_bool($hasAfter)
                || count($events) > 100 || ($hasAfter && $events === [])) {
                throw new RuntimeException('Pagination des événements SUPER PDP invalide.');
            }

            foreach ($events as $event) {
                if (! is_array($event) || ($event['invoice_id'] ?? null) !== $invoice->superpdp_invoice_id
                    || ! is_int($event['id'] ?? null) || $event['id'] <= $cursor
                    || ! is_string($event['status_code'] ?? null)
                    || ! preg_match('/\A[a-z][a-z0-9_-]*:[A-Za-z0-9:_-]{1,120}\z/', $event['status_code'])
                    || ! is_string($event['status_text'] ?? null)
                    || ! is_string($event['created_at'] ?? null) || $event['created_at'] === '') {
                    throw new RuntimeException('Événement SUPER PDP invalide ou rattaché à une autre facture.');
                }
                $cursor = $event['id'];
            }

            if ($events !== []) {
                $added += $connection->getConnection()->transaction(function () use ($connection, $invoice, $events) {
                    $current = app()->environment('sandbox')
                        ? $this->lockReceptionConnection($connection)
                        : $this->lockConnectedReception($connection);
                    $locked = $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
                    $this->assertPurchaseBinding($current, $locked);
                    if ($locked->superpdp_invoice_id !== $invoice->superpdp_invoice_id) {
                        throw new RuntimeException('Le rattachement de la facture a changé.');
                    }

                    return $this->storePurchaseEvents($locked, $events);
                });
            }
            if (! $hasAfter) {
                break;
            }
        }

        return $added;
    }

    private function assertPurchaseBinding(SuperPdpConnection $connection, SupplierInvoice $invoice): void
    {
        if ($invoice->company_id !== $connection->company_id || $invoice->direction !== 'in'
            || $invoice->superpdp_invoice_id <= 0 || $invoice->superpdp_company_id <= 0
            || $invoice->superpdp_company_id !== $connection->superpdp_company_id
            || ! $connection->reception_enabled) {
            throw new RuntimeException('Rattachement de la facture reçue invalide.');
        }
    }

    private function readInvoices(SuperPdpConnection $connection, string $path, array $query = []): array
    {
        if (app()->environment('sandbox')) {
            return $this->readSandboxInvoices($connection, $path, $query);
        }

        $connection = $this->oauthService->ensureValidAccessToken($connection);
        $response = Http::withToken($connection->access_token)
            ->acceptJson()
            ->timeout(30)
            ->retry(2, 500)
            ->get($this->apiUrl().$path, $query);

        $response->throw();

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException(
                $path === '/invoices' ? 'La réponse de SUPER PDP est invalide.' : 'Le détail de la facture SUPER PDP est invalide.'
            );
        }

        return $data;
    }

    private function readSandboxInvoices(SuperPdpConnection $connection, string $path, array $query): array
    {
        try {
            $access = $this->oauthService->sandboxAccessForPurchases($connection);
            $url = $access->api_url.$path;
            $response = $this->readWithSandboxToken($access->access_token, $url, $query);
            if (SuperPdpOAuthService::responseRejectsAccessToken($response)) {
                $access = $this->oauthService->sandboxAccessForPurchases($connection, $access->access_token);
                $response = $this->readWithSandboxToken($access->access_token, $url, $query);
            }
            $data = $response->json();
            if (! $response->successful() || ! is_array($data)) {
                throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::UNAVAILABLE);
            }

            return $data;
        } catch (SandboxOAuthUnavailable $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::UNAVAILABLE);
        }
    }

    private function readWithSandboxToken(#[\SensitiveParameter] string $token, string $url, array $query): Response
    {
        return Http::withToken($token)->acceptJson()->withoutRedirecting()->timeout(30)->get($url, $query);
    }

    /**
     * Synchronise toutes les nouvelles factures d’une entreprise.
     *
     * Retourne le nombre de factures créées ou mises à jour.
     *
     * @throws RequestException
     */
    public function synchronize(
        SuperPdpConnection $connection,
        ?int $pageBudget = null,
    ): int {
        $synchronizedCount = 0;
        $startingAfterId = (int) $connection->last_invoice_id;
        $pagesProcessed = 0;

        do {
            $pageStartingAfterId = $startingAfterId;
            $response = $this->fetchInvoices(
                $connection,
                $startingAfterId
            );

            $summaries = $response['data'] ?? null;

            if (!is_array($summaries) || !array_is_list($summaries)) {
                throw new RuntimeException(
                    'La liste des factures SUPER PDP est invalide.'
                );
            }

            $hasAfter = $response['has_after'] ?? null;
            if (!is_bool($hasAfter)) {
                throw new RuntimeException('La pagination SUPER PDP est invalide : has_after doit être un booléen.');
            }

            foreach ($summaries as $summary) {
                if (!is_array($summary)) {
                    throw new RuntimeException('Un résumé de facture SUPER PDP est invalide.');
                }
                $superPdpInvoiceId = (int) ($summary['id'] ?? 0);

                // Une page répétée ne doit ni réimporter les anciens IDs ni bloquer la boucle.
                if ($superPdpInvoiceId <= $pageStartingAfterId) {
                    continue;
                }

                $invoiceData = $this->fetchInvoice(
                    $connection,
                    $superPdpInvoiceId
                );
                if (($invoiceData['id'] ?? null) !== $superPdpInvoiceId) {
                    if (app()->environment('sandbox')) {
                        throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::UNAVAILABLE);
                    }
                    throw new RuntimeException('Le détail SUPER PDP ne correspond pas à la facture demandée.');
                }

                $stored = $this->storeInvoice(
                    $connection,
                    $invoiceData
                );

                $startingAfterId = max(
                    $startingAfterId,
                    $superPdpInvoiceId
                );

                if ($stored !== null) {
                    $synchronizedCount++;
                }
            }

            if ($hasAfter && $startingAfterId <= $pageStartingAfterId) {
                throw new RuntimeException('La pagination SUPER PDP ne permet aucune progression du curseur.');
            }
            $pagesProcessed++;
        } while ($hasAfter && ($pageBudget === null || $pagesProcessed < $pageBudget));

        if (app()->environment('sandbox')) {
            $connection->getConnection()->transaction(function () use ($connection, $startingAfterId) {
                $current = $this->lockReceptionConnection($connection);
                $current->update([
                    'last_invoice_id' => max($current->last_invoice_id ?? 0, $startingAfterId),
                    'last_sync_at' => now(),
                ]);
            });
        } else {
            $progress = $connection->getConnection()->transaction(function () use ($connection, $startingAfterId) {
                $current = $this->lockConnectedReception($connection);
                $progress = [
                    'last_invoice_id' => max($current->last_invoice_id ?? 0, $startingAfterId),
                    'last_sync_at' => now(),
                ];
                $current->update($progress);

                return $progress;
            });
            $connection->forceFill($progress)->syncOriginalAttributes(array_keys($progress));
        }

        return $synchronizedCount;
    }

    private function lockReceptionConnection(SuperPdpConnection $connection): SuperPdpConnection
    {
        SandboxDatabaseIsolation::assertConfiguredScope();
        // Match the OAuth lock order before the import takes foreign-key locks.
        $company = Company::on($connection->getConnectionName())->whereKey($connection->company_id)->lockForUpdate()->firstOrFail();
        $current = $connection->newQuery()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
        if ((auth()->check() ? $company->user_id !== auth()->id() : ! app()->runningInConsole())
            || $current->company_id !== $company->id || $current->superpdp_company_id !== $connection->superpdp_company_id
            || $current->environment !== $connection->environment || $current->oauth_client_id !== $connection->oauth_client_id
            || $current->api_url !== $connection->api_url || ! $current->reception_enabled) {
            throw new SandboxOAuthUnavailable(SandboxOAuthUnavailable::UNAVAILABLE);
        }

        return $current;
    }

    private function lockConnectedReception(SuperPdpConnection $connection): SuperPdpConnection
    {
        $current = $connection->newQuery()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
        if ($current->company_id !== $connection->company_id
            || $current->superpdp_company_id !== $connection->superpdp_company_id
            || $current->environment !== $connection->environment || $current->oauth_client_id !== $connection->oauth_client_id
            || $current->api_url !== $connection->api_url || $current->status !== 'connected') {
            throw new RuntimeException('La connexion SUPER PDP a changé pendant la synchronisation.');
        }

        return $current;
    }

    /**
     * Enregistre une facture complète, ses lignes et ses événements.
     */
    private function storeInvoice(
        SuperPdpConnection $connection,
        array $invoiceData
    ): ?SupplierInvoice {
        // Contrôle avant la transaction : aucun document non entrant ne doit être écrit.
        if (($invoiceData['direction'] ?? null) !== 'in') {
            throw new RuntimeException('Seules les factures entrantes SUPER PDP peuvent être importées.');
        }

        $remoteCompanyId = $invoiceData['company_id'] ?? null;
        $expectedCompanyId = $connection->superpdp_company_id;
        if (!is_int($remoteCompanyId) || $remoteCompanyId <= 0
            || !is_int($expectedCompanyId) || $expectedCompanyId <= 0
            || $remoteCompanyId !== $expectedCompanyId) {
            throw new RuntimeException('La facture SUPER PDP ne correspond pas à l’entreprise de la connexion OAuth.');
        }

        $sandbox = app()->environment('sandbox');
        $import = function () use (
            $connection,
            $invoiceData,
            $sandbox
        ) {
            $current = $sandbox ? $this->lockReceptionConnection($connection) : $this->lockConnectedReception($connection);
            if ($current->last_invoice_id >= $invoiceData['id']) {
                return null;
            }
            $electronicInvoice = $invoiceData['en_invoice'] ?? [];

            $seller = $electronicInvoice['seller'] ?? [];

            $legalIdentifier =
                $seller['legal_registration_identifier'] ?? [];

            $postalAddress =
                $seller['postal_address'] ?? [];

            /*
             * Totaux de la facture.
             */
            $totals = $electronicInvoice['totals'] ?? [];

            $totalHt = $this->extractAmount(
                $totals['total_without_vat']
                    ?? $totals['sum_invoice_lines_amount']
                    ?? 0
            );

            $totalVat = $this->extractAmount(
                $totals['total_vat_amount']
                    ?? 0
            );

            $totalTtc = $this->extractAmount(
                $totals['total_with_vat']
                    ?? 0
            );

            $amountDue = $this->extractAmount(
                $totals['amount_due_for_payment']
                    ?? $totalTtc
            );

            /*
             * Création ou mise à jour de la facture.
             */
            $supplierInvoice = SupplierInvoice::on($connection->getConnectionName())->updateOrCreate(
                [
                    'company_id' => $connection->company_id,

                    'superpdp_invoice_id' =>
                        (int) $invoiceData['id'],
                ],
                [
                    'superpdp_company_id' =>
                        $invoiceData['company_id'] ?? null,

                    'direction' =>
                        $invoiceData['direction'],

                    'invoice_number' =>
                        $electronicInvoice['number']
                            ?? 'SUPERPDP-' . $invoiceData['id'],

                    'type_code' =>
                        isset($electronicInvoice['type_code'])
                            ? (string) $electronicInvoice['type_code']
                            : null,

                    'invoice_date' =>
                        $electronicInvoice['issue_date']
                            ?? now()->toDateString(),

                    'due_date' =>
                        $electronicInvoice['payment_due_date']
                            ?? null,

                    'supplier_name' =>
                        $seller['name']
                            ?? 'Fournisseur non renseigné',

                    'supplier_siren' =>
                        $this->extractFrenchIdentifier(
                            $legalIdentifier
                        ),

                    'supplier_vat_number' =>
                        $seller['vat_identifier']['value']
                            ?? $seller['vat_identifier']
                            ?? null,

                    'supplier_email' =>
                        $seller['electronic_address']['value']
                            ?? $seller['email']
                            ?? null,

                    'supplier_address' =>
                        $postalAddress['street_name']
                            ?? $postalAddress['line_one']
                            ?? $postalAddress['address_line']
                            ?? null,

                    'supplier_postal_code' =>
                        $postalAddress['post_code']
                            ?? $postalAddress['postal_code']
                            ?? null,

                    'supplier_city' =>
                        $postalAddress['city_name']
                            ?? $postalAddress['city']
                            ?? null,

                    'currency' =>
                        $electronicInvoice['currency_code']
                            ?? 'EUR',

                    'total_ht' => $totalHt,
                    'total_vat' => $totalVat,
                    'total_ttc' => $totalTtc,
                    'amount_due' => $amountDue,

                    'status' =>
                        $this->resolveStatus($invoiceData),

                    'received_at' =>
                        $invoiceData['created_at']
                            ?? now(),

                    'payload' => $invoiceData,
                ]
            );

            /*
             * On remplace les anciennes lignes par celles
             * actuellement reçues de SUPER PDP.
             */
            $supplierInvoice->items()->delete();

            $lines = $electronicInvoice['lines'] ?? [];

            if (!is_array($lines)) {
                $lines = [];
            }

            foreach ($lines as $index => $line) {
                $quantity = (float) (
                    $line['quantité_facturée']
                    ?? $line['quantite_facturee']
                    ?? $line['invoiced_quantity']
                    ?? $line['quantity']
                    ?? 1
                );

                $lineTotalHt = $this->extractAmount(
                    $line['montant_net']
                        ?? $line['net_amount']
                        ?? $line['line_total']
                        ?? 0
                );

                $priceDetails =
                    $line['détails_prix']
                    ?? $line['details_prix']
                    ?? $line['price_details']
                    ?? [];

                $unitPrice = $this->extractAmount(
                    $priceDetails['prix_net_article']
                        ?? $priceDetails['net_item_price']
                        ?? $priceDetails['unit_price']
                        ?? $line['prix_unitaire']
                        ?? $line['unit_price']
                        ?? 0
                );

                /*
                 * Si SUPER PDP ne fournit pas le prix unitaire,
                 * on le calcule depuis le total HT et la quantité.
                 */
                if ($unitPrice <= 0 && $quantity > 0) {
                    $unitPrice = round(
                        $lineTotalHt / $quantity,
                        6
                    );
                }

                $vatInformation =
                    $line['informations_TVA']
                    ?? $line['informations_tva']
                    ?? $line['vat_information']
                    ?? [];

                $vatRate = (float) (
                    $vatInformation['invoiced_item_vat_rate']
                    ?? 0
                );

                $vatAmount = round(
                    $lineTotalHt * $vatRate / 100,
                    2
                );

                $supplierInvoice->items()->create([
                    'line_number' =>
                        $line['identifier']
                            ?? $line['id']
                            ?? ($index + 1),

                    'description' =>
                        $line['informations_article']['nom']
                            ?? $line['informations_article']['name']
                            ?? $line['item_information']['name']
                            ?? $line['description']
                            ?? 'Ligne de facture',

                    'quantity' => $quantity,

                    'unit_code' =>
                        $line['code_quantité_facturée']
                            ?? $line['code_quantite_facturee']
                            ?? $line['invoiced_quantity_code']
                            ?? $line['unit_code']
                            ?? null,

                    'unit_price_ht' => $unitPrice,

                    'line_total_ht' => $lineTotalHt,

                    'vat_rate' => $vatRate,

                    'vat_amount' => $vatAmount,

                    'line_total_ttc' => round(
                        $lineTotalHt + $vatAmount,
                        2
                    ),

                    'discount_amount' => 0,

                    'payload' => $line,
                ]);
            }

            /*
             * Synchronisation des événements SUPER PDP.
             */
            $events = $invoiceData['events'] ?? [];

            if (!is_array($events)) {
                $events = [];
            }

            $this->storePurchaseEvents($supplierInvoice, $events);

            return $supplierInvoice;
        };

        return $connection->getConnection()->transaction($import);
    }

    private function storePurchaseEvents(SupplierInvoice $invoice, array $events): int
    {
        $added = 0;
        foreach ($events as $event) {
            $remoteId = (int) ($event['id'] ?? 0);
            if ($remoteId <= 0) {
                continue;
            }

            $stored = $invoice->events()->updateOrCreate(['superpdp_event_id' => $remoteId], [
                'event_type' => $event['status_text'] ?? $event['event_type'] ?? $event['status_code'] ?? 'Événement SUPER PDP',
                'status' => $event['status_code'] ?? $event['status'] ?? null,
                'event_date' => $event['created_at'] ?? $event['event_date'] ?? null,
                'payload' => $event,
            ]);
            $added += (int) $stored->wasRecentlyCreated;
        }

        return $added;
    }

    /**
     * Extrait proprement un montant SUPER PDP.
     *
     * Le montant peut être une chaîne, un nombre ou un tableau
     * contenant une clé "value".
     */
    private function extractAmount(
        mixed $amount
    ): float {
        if (is_array($amount)) {
            $amount = $amount['value']
                ?? $amount['amount']
                ?? 0;
        }

        if (is_string($amount)) {
            $amount = str_replace(',', '.', $amount);
        }

        return round((float) $amount, 2);
    }

    /**
     * Détermine le statut à partir du dernier événement SUPER PDP.
     */
    private function resolveStatus(
        array $invoiceData
    ): string {
        $events = $invoiceData['events'] ?? [];

        if (!is_array($events) || empty($events)) {
            return 'received';
        }

        $lastEvent = end($events);

        $statusCode =
            $lastEvent['status_code']
            ?? $lastEvent['code']
            ?? null;

        return match ($statusCode) {
            'fr:202' => 'received',
            'fr:203' => 'processing',
            'fr:204' => 'accepted',
            'fr:205' => 'accepted',
            default => 'received',
        };
    }

    /**
     * Récupère l’identifiant juridique français du fournisseur.
     */
    private function extractFrenchIdentifier(
        array|string|null $identifier
    ): ?string {
        if (is_array($identifier)) {
            $value = $identifier['value'] ?? null;
        } else {
            $value = $identifier;
        }

        if (!$value) {
            return null;
        }

        $digits = preg_replace(
            '/\D/',
            '',
            (string) $value
        );

        if (!$digits) {
            return null;
        }

        /*
         * Un SIRET contient 14 chiffres.
         * On conserve le SIREN : les neuf premiers chiffres.
         */
        if (strlen($digits) === 14) {
            return substr($digits, 0, 9);
        }

        return $digits;
    }


    /**
     * Retourne l’URL de base de l’API.
     */
    private function apiUrl(): string
    {
        $apiUrl = rtrim(
            (string) config('services.superpdp.api_url'),
            '/'
        );

        if ($apiUrl === '') {
            throw new RuntimeException(
                'L’URL de l’API SUPER PDP n’est pas configurée.'
            );
        }

        return $apiUrl;
    }
}
