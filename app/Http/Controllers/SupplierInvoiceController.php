<?php

namespace App\Http\Controllers;

use App\Models\SupplierInvoice;
use App\Services\SuperPdp\SandboxOAuthUnavailable;
use App\Services\SuperPdp\SuperPdpInvoiceService;
use Bluerock\SuperPdp\SuperPdpConnector;
use Bluerock\SuperPdp\Requests\Invoices\GetInvoiceRequest;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Throwable;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use App\Models\SupplierInvoicePayment;

class SupplierInvoiceController extends Controller
{
    /**
     * Affiche la liste des factures reçues.
     */
    public function index(): View|RedirectResponse
{
    $company = request()->user()->company;

    if ($company === null) {
        return redirect()->route('company.edit')
            ->with('error', 'Renseignez votre entreprise pour accéder à vos factures fournisseurs.');
    }

    $search = trim(
        (string) request('search')
    );

    $paymentStatus = request('payment_status');

    $invoices = SupplierInvoice::query()
        ->where('company_id', $company->id)

        ->when(
            $search !== '',
            function ($query) use ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery
                        ->where(
                            'supplier_name',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'invoice_number',
                            'like',
                            '%' . $search . '%'
                        )
                        ->orWhere(
                            'supplier_siren',
                            'like',
                            '%' . $search . '%'
                        );
                });
            }
        )

        ->when(
            in_array(
                $paymentStatus,
                ['unpaid', 'partial', 'paid'],
                true
            ),
            fn ($query) =>
                $query->where(
                    'payment_status',
                    $paymentStatus
                )
        )

        ->latest('received_at')
        ->paginate(15)
        ->withQueryString();

    return view(
        'supplier-invoices.index',
        ['invoices' => $invoices, 'connection' => $company->superPdpConnection]
    );
}

    /**
     * Affiche le détail d’une facture reçue.
     */
    public function show(
        SupplierInvoice $supplierInvoice
    ): View {
        $this->authorizeCompanyInvoice($supplierInvoice);

        $supplierInvoice->load([
            'items',
            'events',
            'payments',
        ]);

        $paymentId = request()->query('modifier_paiement');
        $editingPayment = $supplierInvoice->payments->first(
            fn (SupplierInvoicePayment $payment) => (string) $payment->id === $paymentId
        );
        $paymentLimit = $editingPayment === null
            ? $supplierInvoice->remaining_amount ?? $supplierInvoice->total_ttc
            : (string) $supplierInvoice->remainingAfterPayments($editingPayment->id);

        return view(
            'supplier-invoices.show',
            compact('supplierInvoice', 'editingPayment', 'paymentLimit')
        );
    }

    public function storePayment(Request $request, SupplierInvoice $supplierInvoice): RedirectResponse
    {
        return $this->savePayment($request, $supplierInvoice);
    }

    public function synchronizeEvents(SupplierInvoice $supplierInvoice, SuperPdpInvoiceService $service): RedirectResponse
    {
        $this->authorizeCompanyInvoice($supplierInvoice);
        $redirect = redirect()->route('supplier-invoices.show', $supplierInvoice);
        $connection = request()->user()->company->superPdpConnection;
        if ($connection === null || ! $connection->reception_enabled) {
            return $redirect->with('error', 'Activez la réception SUPER PDP pour actualiser les statuts.');
        }

        try {
            $count = $service->synchronizePurchaseEvents($connection, $supplierInvoice);
        } catch (SandboxOAuthUnavailable $exception) {
            return $redirect->with('error', $exception->getMessage());
        } catch (Throwable) {
            return $redirect->with('error', 'L’actualisation des statuts a été interrompue. Réessayez depuis la facture.');
        }

        return $redirect->with('success', $count === 0
            ? 'Aucun nouvel événement SUPER PDP.'
            : 'Événements SUPER PDP actualisés.');
    }

    public function updatePayment(Request $request, SupplierInvoice $supplierInvoice, SupplierInvoicePayment $payment): RedirectResponse
    {
        return $this->savePayment($request, $supplierInvoice, $payment);
    }

    private function savePayment(Request $request, SupplierInvoice $supplierInvoice, ?SupplierInvoicePayment $payment = null): RedirectResponse
    {
        $this->authorizeCompanyInvoice($supplierInvoice);
        abort_if($payment !== null && $payment->supplier_invoice_id !== $supplierInvoice->id, 404);

        $validated = $request->validate([
            'amount' => ['bail', 'required', 'numeric', 'regex:/\A[+-]?[0-9]{0,20}(?:\.[0-9]{0,12})?(?:[eE][+-]?[0-9]{1,2})?\z/', 'min:0.01'],
            'paid_at' => ['required', 'date'],
            'method' => ['required', 'string', 'max:50'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return $supplierInvoice->getConnection()->transaction(function () use ($supplierInvoice, $payment, $validated) {
            $invoice = $this->lockPaymentInvoice($supplierInvoice);
            $existing = $payment === null ? null : $invoice->payments()->whereKey($payment->id)->firstOrFail();
            $remaining = $invoice->remainingAfterPayments($existing?->id);
            $amount = BigDecimal::of((string) $validated['amount']);
            if ($amount->isGreaterThan($remaining)) {
                $label = $existing === null ? 'le reste à payer' : 'le maximum autorisé';

                return redirect()->route('supplier-invoices.show', [
                    'supplierInvoice' => $invoice,
                    'modifier_paiement' => $existing?->id,
                ])->withErrors([
                    'amount' => 'Le montant saisi dépasse '.$label.' de '.number_format((float) (string) $remaining, 2, ',', ' ').' €.',
                ])->withInput();
            }

            $validated['amount'] = (string) $amount->toScale(2, RoundingMode::HALF_UP);
            if ($existing === null) {
                $invoice->payments()->create($validated);
            } else {
                $existing->update($validated);
            }
            $invoice->refreshPaymentTotals();

            return redirect()->route('supplier-invoices.show', $invoice)->with('success',
                $existing === null ? 'Le paiement fournisseur a bien été enregistré.' : 'Le paiement fournisseur a bien été modifié.');
        });
    }

    public function destroyPayment(SupplierInvoice $supplierInvoice, SupplierInvoicePayment $payment): RedirectResponse
    {
        $this->authorizeCompanyInvoice($supplierInvoice);
        abort_unless($payment->supplier_invoice_id === $supplierInvoice->id, 404);

        $supplierInvoice->getConnection()->transaction(function () use ($supplierInvoice, $payment) {
            $invoice = $this->lockPaymentInvoice($supplierInvoice);
            $invoice->payments()->whereKey($payment->id)->firstOrFail()->delete();
            $invoice->refreshPaymentTotals();
        });

        return redirect()->route('supplier-invoices.show', $supplierInvoice)->with('success', 'Le paiement a été supprimé.');
    }

    private function lockPaymentInvoice(SupplierInvoice $invoice): SupplierInvoice
    {
        $locked = $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
        $this->authorizeCompanyInvoice($locked);

        return $locked;
    }

    /**
 * Génère le PDF de la facture fournisseur.
 */
public function downloadPdf(
    SupplierInvoice $supplierInvoice
): Response
{
    $this->authorizeCompanyInvoice($supplierInvoice);

    $supplierInvoice->load([
        'items',
        'events',
    ]);

    $company = request()->user()->company;

    $pdf = Pdf::loadView(
        'supplier-invoices.pdf',
        [
            'supplierInvoice' => $supplierInvoice,
            'company' => $company,
        ]
    );

    $filename = $this->downloadFilename(
        $supplierInvoice,
        'pdf'
    );

    return $pdf->download($filename);
}

    /**
     * Télécharge les données brutes SUPER PDP au format JSON.
     */
    public function downloadJson(
        SupplierInvoice $supplierInvoice
    ): Response {
        $this->authorizeCompanyInvoice($supplierInvoice);

        $filename = $this->downloadFilename(
            $supplierInvoice,
            'json'
        );

        $json = json_encode(
            $supplierInvoice->payload ?? [],
            JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
        );

        abort_if(
            $json === false,
            500,
            'Impossible de générer le fichier JSON.'
        );

        return response(
            $json,
            200,
            [
                'Content-Type' =>
                    'application/json; charset=UTF-8',

                'Content-Disposition' =>
                    'attachment; filename="' . $filename . '"',
            ]
        );
    }

    /**
     * Télécharge le document électronique original depuis SUPER PDP.
     *
     * SUPER PDP peut retourner un fichier XML ou un PDF Factur-X.
     */
    public function downloadXml(
        SupplierInvoice $supplierInvoice
    ): Response|RedirectResponse {
        $this->authorizeCompanyInvoice($supplierInvoice);

        $company = request()->user()->company;
        $connection = $company->superPdpConnection;

        if (
            !$connection
            || $connection->status !== 'connected'
            || !$connection->access_token
        ) {
            return redirect()
                ->route(
                    'supplier-invoices.show',
                    $supplierInvoice
                )
                ->with(
                    'error',
                    'La connexion à SUPER PDP n’est pas disponible.'
                );
        }

        if (!$supplierInvoice->superpdp_invoice_id) {
            return redirect()
                ->route(
                    'supplier-invoices.show',
                    $supplierInvoice
                )
                ->with(
                    'error',
                    'Cette facture ne possède pas d’identifiant SUPER PDP.'
                );
        }

        $apiUrl = rtrim(
            (string) config('services.superpdp.api_url'),
            '/'
        );

        if ($apiUrl === '') {
            return redirect()
                ->route(
                    'supplier-invoices.show',
                    $supplierInvoice
                )
                ->with(
                    'error',
                    'L’URL de l’API SUPER PDP n’est pas configurée.'
                );
        }

        try {
            $connection->assertOAuthContext(
                (string) config('services.superpdp.environment'),
                (string) config('services.superpdp.client_id'),
                (string) config('services.superpdp.api_url')
            );

            /*
             * Il est indispensable de transmettre l’URL configurée.
             *
             * Sans baseUrl, le SDK utilise l’environnement
             * de production par défaut, même si le jeton provient
             * du bac à sable.
             */
            $api = SuperPdpConnector::withToken(
                accessToken: $connection->access_token,
                // SDK endpoints already include /v1.beta. Keep the configured
                // host and remove only the terminal API version for this connector.
                baseUrl: preg_replace('~/v1\.beta$~', '', $apiUrl)
            );

            $documentRequest = new GetInvoiceRequest((int) $supplierInvoice->superpdp_invoice_id);
            $documentRequest->query()->set(['format' => 'original']);
            $documentRequest->headers()->set(['Accept' => 'application/xml, application/pdf, text/xml']);
            $superPdpResponse = $api->send($documentRequest);

            if ($superPdpResponse->failed()) {
                $status = $superPdpResponse->status();

                logger()->warning(
                    'Échec du téléchargement SUPER PDP.',
                    [
                        'supplier_invoice_id' =>
                            $supplierInvoice->id,

                        'superpdp_invoice_id' =>
                            $supplierInvoice
                                ->superpdp_invoice_id,

                        'status' => $status,
                        'api_url' => $apiUrl,
                    ]
                );

                $message = match ($status) {
                    401 =>
                        'Le jeton SUPER PDP est expiré ou ne correspond pas à cet environnement.',

                    403 =>
                        'SUPER PDP ne vous autorise pas à télécharger ce document.',

                    404 => 'Document indisponible via SUPER PDP',

                    default =>
                        'SUPER PDP a refusé le téléchargement du document.',
                };

                return redirect()
                    ->route(
                        'supplier-invoices.show',
                        $supplierInvoice
                    )
                    ->with('error', $message);
            }

            $content = $superPdpResponse->body();

            if ($content === '') {
                return redirect()
                    ->route(
                        'supplier-invoices.show',
                        $supplierInvoice
                    )
                    ->with(
                        'error',
                        'SUPER PDP a retourné un document vide.'
                    );
            }

            /*
             * Un fichier PDF commence normalement par "%PDF".
             * Sinon, on considère que le document est un XML.
             */
            $isPdf = str_starts_with(
                ltrim($content),
                '%PDF'
            );

            $extension = $isPdf
                ? 'pdf'
                : 'xml';

            $remoteContentType = (string) $superPdpResponse->header('Content-Type');
            $contentType = $isPdf ? 'application/pdf' : 'application/xml';
            // Preserve an XML encoding declared by the provider; do not label
            // unchanged original bytes as UTF-8 unconditionally.
            if (! $isPdf && preg_match('~^(?:application|text)/(?:[a-z0-9.+-]+\+)?xml(?:\s*;|$)~i', $remoteContentType)) {
                $contentType = $remoteContentType;
            }

            $filename = $this->downloadFilename(
                $supplierInvoice,
                $extension
            );

            return response(
                $content,
                200,
                [
                    'Content-Type' => $contentType,

                    'Content-Disposition' =>
                        'attachment; filename="' .
                        $filename .
                        '"',

                    'Content-Length' =>
                        (string) strlen($content),
                ]
            );
        } catch (Throwable $exception) {
            logger()->warning('Téléchargement SUPER PDP indisponible.', [
                'supplier_invoice_id' => $supplierInvoice->id,
            ]);

            return redirect()
                ->route(
                    'supplier-invoices.show',
                    $supplierInvoice
                )
                ->with(
                    'error',
                    'Impossible de télécharger le document depuis SUPER PDP.'
                );
        }
    }

    /**
     * Vérifie que la facture appartient à l’entreprise connectée.
     */
    private function authorizeCompanyInvoice(
        SupplierInvoice $supplierInvoice
    ): void {
        $company = request()->user()->company;

        abort_unless(
            $company,
            404,
            'Aucune entreprise associée à ce compte.'
        );

        abort_unless(
            $supplierInvoice->company_id === $company->id,
            403,
            'Vous n’êtes pas autorisé à accéder à cette facture.'
        );
    }

    /**
     * Génère un nom de fichier sûr pour le téléchargement.
     */
    private function downloadFilename(
        SupplierInvoice $supplierInvoice,
        string $extension
    ): string {
        $invoiceNumber = preg_replace(
            '/[^A-Za-z0-9_-]+/',
            '-',
            $supplierInvoice->invoice_number
        );

        $invoiceNumber = trim(
            $invoiceNumber ?: 'facture',
            '-'
        );

        return 'facture-' .
            $invoiceNumber .
            '.' .
            $extension;
    }
}
