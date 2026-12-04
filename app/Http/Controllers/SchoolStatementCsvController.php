<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesSchoolStatement;
use App\Models\Payment;
use App\Models\School;
use App\Services\AuditLogger;
use App\Services\SchoolStatementService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Prestação de contas as CSV (pt-BR: ";" separator, decimal comma, UTF-8 BOM). */
class SchoolStatementCsvController extends Controller
{
    use AuthorizesSchoolStatement;

    public function __invoke(Request $request, School $school, string $month): StreamedResponse
    {
        $this->authorizeStatement($request->user(), $school, $month);

        $s = app(SchoolStatementService::class)->forMonth((int) $school->getKey(), CarbonImmutable::parse($month.'-01'));
        AuditLogger::log(event: 'school_statement_exported', auditable: $school, metadata: ['month' => $month]);

        $money = static fn (int $cents): string => number_format($cents / 100, 2, ',', '');

        return response()->streamDownload(function () use ($s, $school, $money): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $period = $s['period_start']->format('m/Y');

            fputcsv($out, ['Prestação de contas', $school->name, $period, $s['statement'] ? 'Fechada' : 'Em aberto'], ';');
            fputcsv($out, ['Negociado (acordos do mês)', $money($s['negotiated_cents'])], ';');
            fputcsv($out, ['Recebido pela escola', $money($s['received_cents'])], ';');
            fputcsv($out, ['Honorários', $money($s['fee_cents']), $s['fee_complete'] ? '' : 'Incompleto: regra de honorários não definida'], ';');
            fputcsv($out, ['Despesas autorizadas', $money($s['expenses_cents'])], ';');
            fputcsv($out, ['Total devido ao escritório', $money($s['total_due_cents'])], ';');
            fputcsv($out, [], ';');
            fputcsv($out, ['Data', 'Aluno', 'Referência', 'Pago', 'Tipo', 'Valor (R$)', 'Taxa (%)', 'Honorários (R$)', 'Observação'], ';');

            foreach ($s['receipts'] as $r) {
                fputcsv($out, [
                    CarbonImmutable::parse($r['date'])->format('d/m/Y'),
                    $r['student_name'],
                    $r['external_reference'],
                    Payment::CHANNELS[$r['paid_via']] ?? $r['paid_via'],
                    $r['is_refund'] ? 'Estorno' : 'Pagamento',
                    $money($r['amount_cents']),
                    $r['rate_bps'] !== null ? number_format($r['rate_bps'] / 100, 2, ',', '') : '',
                    $r['fee_cents'] !== null ? $money($r['fee_cents']) : '',
                    $r['fee_note'],
                ], ';');
            }

            if ($s['expenses']->isNotEmpty()) {
                fputcsv($out, [], ';');
                fputcsv($out, ['Data', 'Despesa', 'Autorização', 'Valor (R$)'], ';');
                foreach ($s['expenses'] as $e) {
                    fputcsv($out, [$e->incurred_on->format('d/m/Y'), $e->description, $e->authorization, $money($e->amount_cents)], ';');
                }
            }

            fclose($out);
        }, sprintf('prestacao-de-contas-%s-%s.csv', $school->getKey(), $s['period_start']->format('Y-m')), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
