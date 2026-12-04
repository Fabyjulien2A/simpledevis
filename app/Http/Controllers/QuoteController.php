<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\User;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class QuoteController extends Controller
{
    /**
     * Liste des devis
     */
    public function index(Request $request): View
    {
        $query = Quote::where('user_id', auth()->id())
            ->whereHas('client', fn ($query) => $query->where('user_id', auth()->id()))
            ->with('client', 'invoice');

        // Recherche
        if ($request->filled('search')) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('quote_number', 'like', "%{$search}%")
                  ->orWhere('total_ttc', 'like', "%{$search}%")
                  ->orWhereHas('client', function ($q2) use ($search) {
                      $q2->where('first_name', 'like', "%{$search}%")
                         ->orWhere('last_name', 'like', "%{$search}%")
                         ->orWhere('email', 'like', "%{$search}%")
                         ->orWhere('company_name', 'like', "%{$search}%");
                  });
            });
        }

        // Filtre statut
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $quotes = $query->latest()->paginate(10)->withQueryString();

        return view('quotes.index', compact('quotes'));
    }

    /**
     * Formulaire création devis
     */
    public function create(): View
    {
        $user = auth()->user();
        $clients = Client::where('user_id', $user->id)->get();
        $defaultVatRate = $user->company()->value('vat_regime') === 'franchise' ? '0' : '20';

        return view('quotes.create', compact('clients', 'defaultVatRate'));
    }

    /**
     * Enregistrer un devis
     */
    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();

        $validated = $request->validate([
            'client_id' => ['required', Rule::exists('clients', 'id')->where('user_id', $user->id)],
            'tva_rate' => ['required', 'numeric', 'in:0,10,20'],
            'items' => ['required', 'array'],
            'items.*.description' => ['required_with:items.*.price', 'nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required_with:items.*.description,items.*.price', 'nullable', 'numeric', 'min:1'],
            'items.*.price' => ['required_with:items.*.description', 'nullable', 'numeric', 'min:0'],
        ], [
            'client_id.required' => 'Sélectionnez un client.',
            'client_id.exists' => 'Sélectionnez un client de votre compte.',
            'tva_rate.required' => 'Sélectionnez un taux de TVA.',
            'tva_rate.numeric' => 'Sélectionnez un taux de TVA dans la liste.',
            'tva_rate.in' => 'Sélectionnez un taux de TVA dans la liste.',
            'items.required' => 'Renseignez au moins une ligne de devis.',
            'items.array' => 'Renseignez les lignes dans le formulaire du devis.',
            'items.*.description.required_with' => 'Ajoutez une description à la ligne :position.',
            'items.*.description.max' => 'La description de la ligne :position est limitée à 255 caractères.',
            'items.*.quantity.required_with' => 'Renseignez la quantité à la ligne :position.',
            'items.*.quantity.numeric' => 'Saisissez une quantité numérique à la ligne :position.',
            'items.*.quantity.min' => 'La quantité de la ligne :position doit être au moins égale à 1.',
            'items.*.price.required_with' => 'Renseignez le prix unitaire à la ligne :position.',
            'items.*.price.numeric' => 'Saisissez un prix unitaire numérique à la ligne :position.',
            'items.*.price.min' => 'Le prix unitaire de la ligne :position doit être positif ou nul.',
        ]);

        $items = collect($validated['items'])
            ->filter(function ($item) {
                return isset($item['description'], $item['quantity'], $item['price']);
            })
            ->values();

        if ($items->isEmpty()) {
            return back()
                ->withErrors(['items' => 'Veuillez renseigner au moins une ligne de devis.'])
                ->withInput();
        }

        $subtotalHt = $items->sum(fn($item) => $item['quantity'] * $item['price']);
        $tvaRate = (float) $validated['tva_rate'];

        $totalTva = $subtotalHt * ($tvaRate / 100);
        $totalTtc = $subtotalHt + $totalTva;

        $quote = $this->createWithNumber(function () use ($user, $validated, $subtotalHt, $totalTva, $totalTtc, $items, $tvaRate) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->remainingFreeQuotes() === 0) {
                return null;
            }

            $quote = Quote::create([
                'user_id'      => $locked->id,
                'client_id'    => $validated['client_id'],
                'quote_number' => Quote::generateQuoteNumber(),
                'date'         => now()->toDateString(),
                'status'       => 'brouillon',
                'subtotal_ht'  => $subtotalHt,
                'total_tva'    => $totalTva,
                'total_ttc'    => $totalTtc,
                'notes'        => null,
            ]);

            foreach ($items as $item) {
                $lineTotal = $item['quantity'] * $item['price'];

                QuoteItem::create([
                    'quote_id'      => $quote->id,
                    'description'   => $item['description'],
                    'quantity'      => $item['quantity'],
                    'unit_price_ht' => $item['price'],
                    'tva_rate'      => $tvaRate,
                    'line_total_ht' => $lineTotal,
                ]);
            }

            return $quote;
        });

        if ($quote === null) {
            return back()->withInput()->with('error', 'Tu as atteint la limite de 10 devis. Passe à une offre supérieure.');
        }

        return redirect()->route('quotes.index')->with('success', 'Devis créé avec succès.');
    }

    /**
     * Afficher un devis
     */
    public function show(Quote $quote): View
    {
        $quote = $this->authorizedQuote($quote);

        $quote->load('client', 'items', 'invoice');

        return view('quotes.show', compact('quote'));
    }

    /**
     * Modifier un devis
     */
    public function edit(Quote $quote): View
    {
        $quote = $this->authorizedQuote($quote);

        return view('quotes.edit', compact('quote'));
    }

    /**
     * Mettre à jour statut
     */
    public function update(Request $request, Quote $quote): RedirectResponse
    {
        $quote = $this->authorizedQuote($quote);

        $validated = $request->validate([
            'status' => ['required', 'in:brouillon,envoye,accepte,refuse'],
        ]);

        $quote->update([
            'status' => $validated['status'],
        ]);

        return redirect()
            ->route('quotes.show', $quote)
            ->with('success', 'Statut mis à jour');
    }

    /**
     * PDF
     */
    public function pdf(Quote $quote)
    {
        $quote = $this->authorizedQuote($quote);

        $quote->load('client', 'items');

        $company = auth()->user()->company;

        $pdf = Pdf::loadView('quotes.pdf', compact('quote', 'company'));

        return $pdf->download('devis-' . $quote->quote_number . '.pdf');
    }

    /**
     * Dupliquer devis
     */
    public function duplicate(Quote $quote): RedirectResponse
    {
        $quote = $this->authorizedQuote($quote);

        $newQuote = $this->createWithNumber(function () use ($quote) {
            $user = User::query()->lockForUpdate()->findOrFail($quote->user_id);
            if ($user->remainingFreeQuotes() === 0) {
                return null;
            }

            $quote->load('items');
            $newQuote = Quote::create([
                'user_id'      => $user->id,
                'client_id'    => $quote->client_id,
                'quote_number' => Quote::generateQuoteNumber(),
                'date'         => now()->toDateString(),
                'status'       => 'brouillon',
                'subtotal_ht'  => $quote->subtotal_ht,
                'total_tva'    => $quote->total_tva,
                'total_ttc'    => $quote->total_ttc,
                'notes'        => $quote->notes,
            ]);

            foreach ($quote->items as $item) {
                QuoteItem::create([
                    'quote_id'      => $newQuote->id,
                    'description'   => $item->description,
                    'quantity'      => $item->quantity,
                    'unit_price_ht' => $item->unit_price_ht,
                    'tva_rate'      => $item->tva_rate,
                    'line_total_ht' => $item->line_total_ht,
                ]);
            }

            return $newQuote;
        });

        if ($newQuote === null) {
            return redirect()->route('quotes.show', $quote)->with('error', 'Tu as atteint la limite de 10 devis. Passe à une offre supérieure.');
        }

        return redirect()
            ->route('quotes.show', $newQuote)
            ->with('success', 'Le devis a bien été dupliqué.');
    }

    /**
     * Convertir en facture
     */
    
public function convertToInvoice(Request $request, Quote $quote): RedirectResponse
{
    $quote = $this->authorizedQuote($quote);
    $billing = $request->validate(['billing_mode' => ['sometimes', Rule::in([Invoice::BILLING_AUTOMATIC])]]);

    $invoice = DB::transaction(function () use ($quote, $billing) {
        $user = User::query()->lockForUpdate()->findOrFail($quote->user_id);
        if ($user->remainingFreeInvoices() === 0) {
            return redirect()->route('quotes.show', $quote)
                ->with('error', 'Tu as atteint la limite de 10 factures. Passe à une offre supérieure.');
        }

        // Verrouille le devis pour éviter deux conversions simultanées.
        $lockedQuote = Quote::whereKey($quote->id)
            ->lockForUpdate()
            ->firstOrFail();

        // Vérifie à nouveau après verrouillage.
        $lockedQuote = $this->authorizedQuote($lockedQuote);
        if ($lockedQuote->invoice()->exists()) {
            return null;
        }

        $lockedQuote->load('items');

        // Création d'un brouillon sans numéro définitif.
        $invoice = Invoice::create([
            'user_id' => $lockedQuote->user_id,
            'client_id' => $lockedQuote->client_id,
            'quote_id' => $lockedQuote->id,
            'invoice_number' => null,
            'document_status' => 'draft',
            ...$billing,
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'status' => 'non_payee',
            'subtotal_ht' => $lockedQuote->subtotal_ht,
            'total_tva' => $lockedQuote->total_tva,
            'total_ttc' => $lockedQuote->total_ttc,
            'amount_paid' => 0,
            'notes' => $lockedQuote->notes,
        ]);

        foreach ($lockedQuote->items as $item) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price_ht' => $item->unit_price_ht,
                'tva_rate' => $item->tva_rate,
                'line_total_ht' => $item->line_total_ht,
            ]);
        }

        $lockedQuote->update([
            'status' => 'accepte',
        ]);

        return $invoice;
    });

    if ($invoice instanceof RedirectResponse) {
        return $invoice;
    }

    if (! $invoice) {
        return redirect()
            ->route('quotes.show', $quote)
            ->with('error', 'Ce devis a déjà été transformé en facture.');
    }

    return redirect()
        ->route('invoices.show', $invoice)
        ->with(
            'success',
            'Devis transformé en brouillon de facture.'
        );
}

    /** Vérifie le devis persisté et son client avant toute lecture des relations. */
    private function authorizedQuote(Quote $quote): Quote
    {
        abort_unless($quote->user_id === auth()->id(), 403);

        // Ne pas se fier à un modèle de route ou une relation déjà chargée.
        $stored = Quote::whereKey($quote->id)->firstOrFail();
        abort_unless($stored->user_id === auth()->id(), 403);
        abort_unless($stored->client()->where('user_id', auth()->id())->exists(), 403);

        return $stored;
    }

    private function createWithNumber(\Closure $create): ?Quote
    {
        // Deux comptes peuvent lire le même dernier numéro annuel. Rejouer
        // toute la transaction renouvelle aussi le snapshot et le contrôle de quota.
        return retry(5, fn () => DB::transaction($create), 20,
            fn (\Throwable $error) => $error instanceof UniqueConstraintViolationException
                && preg_match('/(?:quotes\.quote_number\z|\bquotes_quote_number_unique[\x27\x60]?\z)/',
                    $error->errorInfo[2] ?? '') === 1);
    }

}
