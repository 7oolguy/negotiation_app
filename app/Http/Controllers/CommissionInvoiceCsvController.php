<?php

namespace App\Http\Controllers;

use App\Models\CommissionEntry;
use App\Models\CommissionInvoice;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Invoice lines as CSV for spreadsheets in pt-BR: ";" separator, decimal
 * comma and a UTF-8 BOM so Excel opens accents correctly.
 */
class CommissionInvoiceCsvController extends Controller
{
    public function __invoke(CommissionInvoice $invoice): StreamedResponse
    {
        Gate::authorize('view', $invoice);

        $invoice->load(['school', 'lines.entry.debt.student']);
        AuditLogger::log(event: 'commission_invoice_exported', auditable: $invoice);

        $money = static fn (int $cents): string => number_format($cents / 100, 2, ',', '');
        $filename = sprintf('comissao-%s-%s.csv', $invoice->school_id, $invoice->period_start->format('Y-m'));

        return response()->streamDownload(function () use ($invoice, $money): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Escola', 'Competência', 'Lançamento', 'Data', 'Dívida', 'Aluno', 'Tipo', 'Base (R$)', 'Taxa (%)', 'Valor (R$)'], ';');

            foreach ($invoice->lines as $line) {
                $entry = $line->entry;
                fputcsv($out, [
                    $invoice->school->name,
                    $invoice->period_start->format('m/Y'),
                    $entry->id,
                    $entry->created_at->format('d/m/Y'),
                    $entry->debt_id,
                    $entry->debt?->student?->name,
                    $entry->type === CommissionEntry::TYPE_REVERSAL ? 'Estorno' : 'Comissão',
                    $money($entry->base_cents),
                    number_format($entry->rate_bps / 100, 2, ',', ''),
                    $money($line->amount_cents),
                ], ';');
            }

            fputcsv($out, ['', '', '', '', '', '', 'Total', '', '', $money($invoice->total_cents)], ';');
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
