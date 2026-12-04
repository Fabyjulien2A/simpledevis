<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\SuperPdp\InvoiceCiiPreparationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class InvoiceCiiPreparationRequestController extends Controller
{
    public function __invoke(Request $request, Invoice $invoice, InvoiceCiiPreparationRequest $preparation): RedirectResponse
    {
        $result = $preparation->prepare($request->user(), $invoice);

        return redirect()->to(route('invoices.electronic-preparation', $invoice).'#cii-document-title', 303)
            ->with('cii_request_status', $result['status'])->with('cii_request_messages', $result['messages']);
    }
}
