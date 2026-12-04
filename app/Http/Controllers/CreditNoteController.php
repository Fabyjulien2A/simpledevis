<?php

namespace App\Http\Controllers;

use App\Models\CreditNote;
use App\Models\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

class CreditNoteController extends Controller
{
    /**
     * Crée un avoir total pour une facture définitive.
     */
    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        if ((int) $invoice->user_id !== (int) auth()->id()) {
            abort(403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $creditNote = DB::transaction(function () use ($invoice, $validated) {

            // Sérialise les créations d'avoirs pour cet utilisateur.
            DB::table('users')
                ->where('id', $invoice->user_id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedInvoice = Invoice::whereKey($invoice->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedInvoice->isIssued()) {
                abort(422, 'Un avoir nécessite une facture définitive.');
            }

            // Pour cette première version, un seul avoir total
            // peut annuler une facture.
            if ($lockedInvoice->creditNotes()->exists()) {
                abort(422, 'Cette facture possède déjà un avoir.');
            }

            $year = now()->year;

            $counter = DB::table('credit_note_counters')
                ->where('user_id', $lockedInvoice->user_id)
                ->where('year', $year)
                ->first();

            $nextNumber = $counter
                ? (int) $counter->last_number + 1
                : 1;

            if ($counter) {
                DB::table('credit_note_counters')
                    ->where('id', $counter->id)
                    ->update([
                        'last_number' => $nextNumber,
                        'updated_at' => now(),
                    ]);
            } else {
                DB::table('credit_note_counters')->insert([
                    'user_id' => $lockedInvoice->user_id,
                    'year' => $year,
                    'last_number' => $nextNumber,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return CreditNote::create([
                'user_id' => $lockedInvoice->user_id,
                'invoice_id' => $lockedInvoice->id,
                'credit_note_number' => sprintf(
                    'AV-%d-%04d',
                    $year,
                    $nextNumber
                ),
                'date' => now()->toDateString(),
                'status' => 'issued',
                'reason' => $validated['reason'],
                'subtotal_ht' => $lockedInvoice->subtotal_ht,
                'total_tva' => $lockedInvoice->total_tva,
                'total_ttc' => $lockedInvoice->total_ttc,
                'notes' => $lockedInvoice->notes,
            ]);
        }, 3);

        return redirect()
            ->route('invoices.show', $invoice)
            ->with(
                'success',
                'Avoir ' . $creditNote->credit_note_number . ' créé avec succès.'
            );
    }

    public function markAsRefunded(CreditNote $creditNote): RedirectResponse
    {
        if ((int) $creditNote->user_id !== (int) auth()->id()) {
            abort(403);
        }

        return $creditNote->getConnection()->transaction(function () use ($creditNote) {
            $invoice = $creditNote->invoice()->lockForUpdate()->firstOrFail();
            $creditNote = $invoice->creditNotes()->whereKey($creditNote->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $creditNote->user_id === (int) auth()->id()
                && (int) $invoice->user_id === (int) auth()->id(), 403);
            abort_unless($creditNote->isIssued(), 422, 'Cet avoir ne peut pas être remboursé.');

            if ($creditNote->refunded_at !== null) {
                return back()->with('error', 'Cet avoir est déjà marqué comme remboursé.');
            }

            $amountPaid = BigDecimal::zero();
            foreach ($invoice->payments()->lazyById(200) as $payment) {
                $amountPaid = $amountPaid->plus($payment->amount);
            }
            if (! $amountPaid->isPositive()) {
                return back()->with('error', 'Aucun paiement à rembourser.');
            }

            $creditNote->update([
                'refunded_at' => now()->toDateString(),
                'refunded_amount' => (string) BigDecimal::min($amountPaid, $creditNote->total_ttc)->toScale(2),
                'refund_method' => 'autre',
            ]);

            return back()->with('success', 'Remboursement enregistré avec succès.');
        });
    }

    public function pdf(CreditNote $creditNote)
    {
        // Vérifier que l'avoir appartient à l'utilisateur connecté
        abort_unless(
            $creditNote->user_id === auth()->id(),
            403
        );

        // Charger la facture d'origine et ses informations
        $creditNote->load([
            'invoice.client',
            'invoice.items',
        ]);

        // Récupérer les informations de l'entreprise
        $company = auth()->user()->company;

        // Générer le PDF
        $pdf = Pdf::loadView('credit-notes.pdf', [
            'creditNote' => $creditNote,
            'company' => $company,
        ]);

        return $pdf->download(
            'avoir-' . $creditNote->credit_note_number . '.pdf'
        );
    }
}
