<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesSchoolStatement;
use App\Models\School;
use App\Services\AuditLogger;
use App\Services\SchoolStatementService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Prestação de contas as PDF (same data and authorization as the CSV). */
class SchoolStatementPdfController extends Controller
{
    use AuthorizesSchoolStatement;

    public function __invoke(Request $request, School $school, string $month): Response
    {
        $this->authorizeStatement($request->user(), $school, $month);

        $s = app(SchoolStatementService::class)->forMonth((int) $school->getKey(), CarbonImmutable::parse($month.'-01'));
        AuditLogger::log(event: 'school_statement_exported', auditable: $school, metadata: ['month' => $month, 'format' => 'pdf']);

        return Pdf::loadView('pdf.school-statement', ['s' => $s, 'school' => $school])
            ->setOption(['enable_javascript' => false, 'enable_font_subsetting' => true]) // no PDF JS; embed only used glyphs
            ->download(sprintf('prestacao-de-contas-%s-%s.pdf', $school->getKey(), $month));
    }
}
