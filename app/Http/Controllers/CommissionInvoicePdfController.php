<?php

namespace App\Http\Controllers;

use App\Models\CommissionInvoice;
use App\Services\AuditLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** Commission invoice as PDF (same authorization as the CSV: finance or the school itself). */
class CommissionInvoicePdfController extends Controller
{
    public function __invoke(CommissionInvoice $invoice): Response
    {
        Gate::authorize('view', $invoice);

        $invoice->load(['school', 'lines.entry.debt.student']);
        AuditLogger::log(event: 'commission_invoice_exported', auditable: $invoice, metadata: ['format' => 'pdf']);

        return Pdf::loadView('pdf.commission-invoice', ['invoice' => $invoice])
            ->setOption(['enable_javascript' => false, 'enable_font_subsetting' => true]) // no PDF JS; embed only used glyphs
            ->download(sprintf('fatura-comissao-%s-%s.pdf', $invoice->school_id, $invoice->period_start->format('Y-m')));
    }
}
