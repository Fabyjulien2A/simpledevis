<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AccountDataExport
{
    public function download(User $owner): StreamedResponse
    {
        return response()->streamDownload(function () use ($owner) {
            $this->writeObject('schema_version', 1, first: true);
            $this->writeObject('account', $this->fields($owner, ['name', 'email', 'created_at']));
            $company = $owner->company()->first();
            $this->writeObject('company', $company ? $this->fields($company, [
                'id', 'company_name', 'siret', 'vat_number', 'vat_regime', 'email', 'phone', 'address', 'postal_code',
                'city', 'country_code', 'billing_electronic_address',
            ]) : null);
            $this->writeCollection('clients', $owner->clients()->lazyById(), fn ($row) => $this->fields($row, [
                'id', 'client_type', 'first_name', 'last_name', 'company_name', 'email', 'phone', 'address',
                'postal_code', 'city', 'country_code', 'siret', 'vat_number', 'billing_electronic_address',
            ]));
            $line = fn ($row) => $this->fields($row, [
                'id', 'description', 'quantity', 'unit_code', 'unit_price_ht', 'tva_rate', 'line_total_ht',
                'vat_category', 'tax_treatment', 'vat_rate', 'vat_amount', 'line_total_ttc', 'discount_amount',
            ]);
            $money = fn ($row) => $this->fields($row, ['id', 'amount', 'paid_at', 'method', 'reference', 'notes']);
            $this->writeCollection('quotes', $owner->quotes()->with('items')->lazyById(), fn ($row) => $this->fields($row, [
                'id', 'client_id', 'quote_number', 'date', 'valid_until', 'status', 'subtotal_ht', 'total_tva', 'total_ttc', 'notes',
            ]) + ['items' => $row->items->map($line)]);
            $this->writeCollection('invoices', $owner->invoices()->with(['items', 'payments',
                'payments.reportingAllocations' => fn ($query) => $query->orderBy('revision'),
                'creditNotes' => fn ($query) => $query->where('user_id', $owner->id),
                'reportingAssessments' => fn ($query) => $query->where('company_id', $company?->id)->orderBy('revision'),
            ])->lazyById(), fn ($row) => $this->fields($row, [
                    'id', 'client_id', 'quote_id', 'invoice_number', 'date', 'due_date', 'status', 'document_status',
                    'subtotal_ht', 'total_tva', 'total_ttc', 'notes', 'party_snapshot',
                ]) + [
                    'items' => $row->items->map($line),
                    'payments' => $row->payments->map(fn ($payment) => $money($payment) + [
                        'reporting_allocations' => $payment->reportingAllocations->map(fn ($allocation) => $this->fields($allocation, ['revision', 'amounts', 'created_at'])),
                    ]),
                    'credit_notes' => $row->creditNotes->map(fn ($note) => $this->fields($note, [
                        'id', 'credit_note_number', 'date', 'status', 'reason', 'subtotal_ht', 'total_tva', 'total_ttc', 'refunded_at', 'refunded_amount',
                    ])),
                    'reporting_assessments' => $row->reportingAssessments->map(fn ($assessment) => $this->fields($assessment, [
                        'revision', 'period_start', 'period_end', 'facts', 'result', 'created_at',
                    ])),
                ]);
            $this->writeCollection('purchases', $company ? $company->supplierInvoices()->with(['items', 'payments'])->lazyById() : [],
                fn ($row) => $this->fields($row, [
                    'id', 'invoice_number', 'invoice_date', 'due_date', 'supplier_name', 'supplier_siren',
                    'supplier_vat_number', 'currency', 'total_ht', 'total_vat', 'total_ttc', 'paid_amount', 'remaining_amount', 'status',
                ]) + ['items' => $row->items->map($line), 'payments' => $row->payments->map($money)]);
            echo '}';
        }, 'simpledevis-donnees.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }

    private function fields(Model $model, array $keys): array
    {
        return array_intersect_key($model->attributesToArray(), array_flip($keys));
    }

    private function writeObject(string $key, mixed $value, bool $first = false): void
    {
        echo $first ? '{' : ',', $this->json($key), ':', $this->json($value);
    }

    private function writeCollection(string $key, iterable $rows, callable $format): void
    {
        echo ',', $this->json($key), ':[';
        $separator = '';
        foreach ($rows as $row) {
            echo $separator, $this->json($format($row));
            $separator = ',';
        }
        echo ']';
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    }
}
