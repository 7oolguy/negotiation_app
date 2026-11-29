<?php

namespace App\Http\Controllers;

use App\Models\Agreement;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Authorized, audited download of agreement acceptance evidence (private disk). */
class AgreementEvidenceController extends Controller
{
    public function __invoke(Agreement $agreement): StreamedResponse
    {
        Gate::authorize('downloadEvidence', $agreement);

        $path = $agreement->acceptance_evidence_path;

        abort_if(blank($path) || ! Storage::disk('private')->exists($path), 404);

        AuditLogger::log(
            event: 'agreement_evidence_downloaded',
            auditable: $agreement,
            metadata: ['debt_id' => $agreement->debt_id, 'evidence_path' => $path],
        );

        return Storage::disk('private')->download(
            $path,
            $agreement->acceptance_evidence_original_name ?: basename($path),
        );
    }
}
