<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PaymentReconciliationService;
use App\Services\SchoolStatementService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Prestação de contas as CSV (pt-BR: ";" separator, decimal comma, UTF-8 BOM). */
class SchoolStatementCsvController extends Controller
{
    public function __invoke(Request $request, School $school, string $month): StreamedResponse
    {
        $user = $request->user();
        $isOwnSchool = $user instanceof User && $user->isSchoolScoped() && $user->canAccessSchoolId((int) $school->getKey());
        $isFinance = $user instanceof User && ! $user->isSchoolScoped() && $user->hasAnyRole(PaymentReconciliationService::FINANCE_ROLES);
        abort_unless($isOwnSchool || $isFinance, 403);
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 404);

        $s = app(SchoolStatementService::class)->forMonth((int) $school->getKey(), CarbonImmutable::parse($month.'-01'));
        AuditLogger::log(event: 'school_statement_exported', auditable: $school, metadata: ['month' => $month]);

        $money = static fn (int $cents): string => number_format($cents / 100, 2, ',', '');

        return response()->streamDownload(function () use ($s, $school, $money): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $period = $s['period_start']->format('m/Y');

            fputcsv($out, ['Prestação de contas', $school->name, $period], ';');
            fputcsv($out, ['Cobrado (Pix/boleto emitidos)', $money($s['charged_cents'])], ';');
            fputcsv($out, ['Negociado (acordos do mês)', $money($s['negotiated_cents'])], ';');
            fputcsv($out, ['Recebido via BomTrato', $money($s['received_platform_cents'])], ';');
            fputcsv($out, ['Pago direto à escola', $money($s['received_direct_cents'])], ';');
            fputcsv($out, ['Total recebido', $money($s['received_cents'])], ';');
            fputcsv($out, ['Comissão faturada', $s['commission_invoice'] ? $money($s['commission_invoice']->total_cents) : 'Mês não fechado'], ';');
            fputcsv($out, [], ';');
            fputcsv($out, ['Data', 'Aluno', 'Referência', 'Recebido por', 'Tipo', 'Valor (R$)'], ';');

            foreach ($s['receipts'] as $r) {
                fputcsv($out, [
                    CarbonImmutable::parse($r->paid_at)->format('d/m/Y'),
                    $r->student_name,
                    $r->external_reference,
                    $r->source === 'external' ? 'Direto à escola' : 'BomTrato',
                    $r->type === 'refund' ? 'Estorno' : 'Pagamento',
                    $money((int) $r->amount_cents),
                ], ';');
            }

            fclose($out);
        }, sprintf('prestacao-de-contas-%s-%s.csv', $school->getKey(), $s['period_start']->format('Y-m')), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
