<?php

namespace App\Services\SuperPdp;

use App\Models\Company;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;

final class EReportingPeriodReview
{
    public function totals(Company $company, array $period, string $flow): array
    {
        $db = $company->getConnection();
        $after = CarbonImmutable::parse($period['end'])->addDay()->toDateString();
        $latest = $db->table('invoice_reporting_assessments')->where('company_id', $company->id)
            ->groupBy('invoice_id')->selectRaw('invoice_id, MAX(revision) as revision');
        $query = $db->table('invoices')
            ->leftJoinSub($latest, 'latest_report', 'latest_report.invoice_id', '=', 'invoices.id')
            ->leftJoin('invoice_reporting_assessments as assessment', function (JoinClause $join) use ($company) {
                $join->on('assessment.invoice_id', '=', 'invoices.id')->on('assessment.revision', '=', 'latest_report.revision')
                    ->where('assessment.company_id', $company->id);
            })
            ->where('invoices.user_id', $company->user_id)->where('invoices.document_status', 'issued')
            ->where(fn ($query) => $query->whereNull('invoices.emission_profile')
                ->orWhere('invoices.emission_profile', '<>', SandboxInvoiceProfile::PROFILE))
            ->select('assessment.result');
        if ($flow === 'payment') {
            $allocations = $db->table('payment_reporting_allocations')->selectRaw('payment_id, MAX(revision) as revision')->groupBy('payment_id');
            $query->join('payments', 'payments.invoice_id', '=', 'invoices.id')
                ->leftJoinSub($allocations, 'latest_allocation', 'latest_allocation.payment_id', '=', 'payments.id')
                ->leftJoin('payment_reporting_allocations as allocation', function (JoinClause $join) {
                    $join->on('allocation.payment_id', '=', 'payments.id')->on('allocation.revision', '=', 'latest_allocation.revision');
                })
                ->where('payments.paid_at', '>=', $period['start'])->where('payments.paid_at', '<', $after)
                ->addSelect('payments.id as row_id', 'payments.paid_at as date', 'payments.amount as amount', 'allocation.amounts');
        } else {
            $query->where('invoices.date', '>=', $period['start'])->where('invoices.date', '<', $after)
                ->addSelect('invoices.id as row_id', 'invoices.date', 'invoices.total_ttc as amount');
        }

        $groups = [];
        foreach ($query->lazyById(200, $flow === 'payment' ? 'payments.id' : 'invoices.id', 'row_id') as $row) {
            $result = $row->result === null ? [] : json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
            $category = $result[$flow] ?? 'review';
            if ($category === 'outside' || $category === 'domestic_invoice') {
                continue;
            }
            $date = substr($row->date, 0, 10);
            $allocation = $category === 'collection' && isset($row->amounts) ? json_decode($row->amounts, true, flags: JSON_THROW_ON_ERROR) : [];
            $amount = (string) $row->amount;
            if ($allocation !== [] && BigDecimal::sum(...array_values($allocation))->isEqualTo($amount)) {
                $category = ($result['transaction'] ?? null) === 'domestic_invoice' ? 'domestic_collection' : 'allocated_collection';
                foreach ($allocation as $rate => $split) {
                    $this->add($groups, $date, $category, $split, (string) $rate);
                }
            } else {
                $this->add($groups, $date, $category, $amount);
            }
        }
        ksort($groups);

        return array_values($groups);
    }

    public function adjustments(Company $company, array $period, string $flow): array
    {
        $date = $flow === 'payment' ? 'credit_notes.refunded_at' : 'credit_notes.date';
        $amount = $flow === 'payment' ? 'credit_notes.refunded_amount' : 'credit_notes.total_ttc';
        $after = CarbonImmutable::parse($period['end'])->addDay()->toDateString();
        $notes = $company->getConnection()->table('credit_notes')
            ->join('invoices', 'invoices.id', '=', 'credit_notes.invoice_id')
            ->where('credit_notes.user_id', $company->user_id)->where('invoices.user_id', $company->user_id)
            ->where('credit_notes.status', 'issued')->where('invoices.document_status', 'issued')
            ->where(fn ($query) => $query->whereNull('invoices.emission_profile')
                ->orWhere('invoices.emission_profile', '<>', SandboxInvoiceProfile::PROFILE))
            ->where($date, '>=', $period['start'])->where($date, '<', $after)
            ->select('credit_notes.id', 'credit_notes.credit_note_number', 'invoices.invoice_number', "$date as date", "$amount as amount");

        $adjustments = [];
        foreach ($notes->lazyById(200, 'credit_notes.id', 'id') as $note) {
            $adjustments[] = [
                'date' => substr($note->date, 0, 10), 'credit_note_number' => $note->credit_note_number,
                'invoice_number' => $note->invoice_number,
                'amount' => $note->amount === null ? null : (string) BigDecimal::of($note->amount)->toScale(2),
            ];
        }

        return $adjustments;
    }

    private function add(array &$groups, string $date, string $category, string $amount, ?string $rate = null): void
    {
        $key = $date.'|'.$category.'|'.$rate;
        $groups[$key] ??= ['date' => $date, 'category' => $category, 'count' => 0, 'amount' => '0.00'];
        if ($rate !== null) {
            $groups[$key]['vat_rate'] = $rate;
        }
        $groups[$key]['count']++;
        $groups[$key]['amount'] = (string) BigDecimal::of($groups[$key]['amount'])->plus($amount)->toScale(2);
    }
}
