<?php

namespace App\Http\Controllers;

use App\Models\ExternalPaymentReport;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Authorized, audited download of an external payment receipt (private disk). */
class ExternalPaymentEvidenceController extends Controller
{
    public function __invoke(ExternalPaymentReport $report): StreamedResponse
    {
        Gate::authorize('downloadEvidence', $report);

        $path = $report->evidence_path;
        abort_if(blank($path) || ! Storage::disk('private')->exists($path), 404);

        AuditLogger::log(event: 'external_payment_evidence_downloaded', auditable: $report, metadata: ['evidence_path' => $path]);

        return Storage::disk('private')->download($path, $report->evidence_original_name ?: basename($path));
    }
}
