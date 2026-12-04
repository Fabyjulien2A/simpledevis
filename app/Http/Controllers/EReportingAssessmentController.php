<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\SuperPdp\EReportingAssessment;
use App\Services\SuperPdp\EReportingCalendar;
use App\Services\SuperPdp\EReportingPeriodReview;
use App\Services\SuperPdp\SandboxInvoiceProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class EReportingAssessmentController
{
    private const FACT_RULES = [
        'scope' => 'required|in:within,outside,unknown',
        'buyer_tax_status' => 'required|in:taxable,non_taxable,unknown',
        'buyer_establishment' => 'required|in:france,abroad,unknown',
        'vat_due_on_collection' => 'required|in:yes,no,unknown',
    ];

    public function show(Request $request): View
    {
        abort_unless($request->user()->company()->exists(), 404);

        return view('electronic-invoicing.reporting-assessment');
    }

    public function assess(Request $request, EReportingAssessment $assessment): View
    {
        abort_unless($request->user()->company()->exists(), 404);
        $declared = $request->validate(self::FACT_RULES);
        $result = $this->classify($assessment, $declared);

        return view('electronic-invoicing.reporting-assessment', compact('declared', 'result'));
    }

    public function period(Request $request, EReportingCalendar $calendar, EReportingPeriodReview $review): HttpResponse
    {
        abort_if(app()->environment('sandbox'), 404);
        $company = $request->user()->company()->firstOrFail();
        $regimes = EReportingCalendar::REGIMES;
        $values = $period = $totals = $adjustments = null;
        if ($request->hasAny(['date', 'regime', 'flow', 'format'])) {
            $values = $request->validate([
                'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2026-09-01', 'before:9999-01-01'],
                'regime' => ['required', Rule::in(array_keys($regimes))],
                'flow' => 'required|in:transaction,payment',
                'format' => 'sometimes|in:json',
            ]);
            try {
                $period = $calendar->period(CarbonImmutable::parse($values['date'], 'Europe/Paris'), $values['regime'], $values['flow']);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['regime' => $exception->getMessage()]);
            }
            $totals = $review->totals($company, $period, $values['flow']);
            $adjustments = $review->adjustments($company, $period, $values['flow']);
            if (($values['format'] ?? null) === 'json') {
                return response()->json([
                    'schema_version' => 1, 'kind' => 'local_period_review', 'regime' => $values['regime'],
                    'flow' => $values['flow'], 'period' => $period, 'totals' => $totals, 'adjustments_to_review' => $adjustments,
                ])->header('Content-Disposition', 'attachment; filename="e-reporting-'.$period['start'].'.json"')
                    ->header('Cache-Control', 'private, no-store');
            }
        }

        return response()->view('electronic-invoicing.reporting-period', compact('regimes', 'values', 'period', 'totals', 'adjustments'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function showInvoice(Request $request, Invoice $invoice): Response
    {
        $companyId = $this->companyForInvoice($request, $invoice);
        $query = $invoice->reportingAssessments()->where('company_id', $companyId)->latest('revision');
        $current = (clone $query)->first();
        $history = $query->simplePaginate(10);

        return response()->view('electronic-invoicing.reporting-assessment', [
            'invoice' => $invoice, 'history' => $history, 'current' => $current,
            'declared' => $current?->facts, 'result' => $current?->result,
            'eligiblePayments' => ($current?->result['payment'] ?? null) === 'collection'
                ? $invoice->payments()->withExists('reportingAllocations')->latest('paid_at')->latest('id')
                    ->simplePaginate(10, ['*'], 'encaissements') : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function saveInvoice(Request $request, Invoice $invoice, EReportingAssessment $assessment): RedirectResponse
    {
        $this->companyForInvoice($request, $invoice);
        $values = $request->validate(self::FACT_RULES + [
            'period_start' => 'required|date_format:Y-m-d|after_or_equal:1000-01-01',
            'period_end' => 'required|date_format:Y-m-d|after_or_equal:period_start',
            'revision' => 'required|integer|min:0',
        ]);
        $facts = array_intersect_key($values, self::FACT_RULES);
        $result = $this->classify($assessment, $facts);
        $saved = $invoice->getConnection()->transaction(function () use ($invoice, $request, $values, $facts, $result) {
            $locked = $invoice->newQuery()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $companyId = $this->companyForInvoice($request, $locked);
            $current = $locked->reportingAssessments()->latest('revision')->first();
            abort_if($current !== null && $current->company_id !== $companyId, 403);
            $revision = $current?->revision ?? 0;
            if ($current !== null && $current->facts == $facts && $current->result == $result
                && $current->period_start->toDateString() === $values['period_start'] && $current->period_end->toDateString() === $values['period_end']) {
                return true;
            }
            if ((int) $values['revision'] !== $revision) {
                return false;
            }
            $locked->reportingAssessments()->create([
                'company_id' => $companyId, 'revision' => $revision + 1, 'facts' => $facts, 'result' => $result,
                'period_start' => $values['period_start'], 'period_end' => $values['period_end'],
            ]);

            return true;
        });
        $redirect = redirect()->route('invoices.reporting-assessment', $invoice);

        return $saved ? $redirect->with('status', 'Évaluation enregistrée.')
            : $redirect->withErrors(['revision' => 'Une autre version a été enregistrée. Consultez la version courante avant de reprendre votre correction.']);
    }

    private function companyForInvoice(Request $request, Invoice $invoice): int
    {
        abort_unless($invoice->user_id === $request->user()->id, 403);
        abort_unless($invoice->isIssued() && ! SandboxInvoiceProfile::is($invoice) && ! app()->environment('sandbox'), 404);
        $company = $request->user()->company()->firstOrFail();
        abort_unless(in_array($invoice->getRawOriginal('company_id'), [null, $company->id], true), 403);

        return $company->id;
    }

    private function classify(EReportingAssessment $assessment, array $facts): array
    {
        return $assessment->assess($facts['scope'], $facts['buyer_tax_status'], $facts['buyer_establishment'], $facts['vat_due_on_collection']);
    }
}
