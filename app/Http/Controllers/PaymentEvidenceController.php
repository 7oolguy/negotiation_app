<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Authorized, audited download of a payment receipt (private disk). */
class PaymentEvidenceController extends Controller
{
    public function __invoke(Payment $payment): StreamedResponse
    {
        Gate::authorize('downloadEvidence', $payment);

        $path = $payment->evidence_path;
        abort_if(blank($path) || ! Storage::disk('private')->exists($path), 404);

        AuditLogger::log(event: 'payment_evidence_downloaded', auditable: $payment, metadata: ['evidence_path' => $path]);

        return Storage::disk('private')->download($path, $payment->evidence_original_name ?: basename($path));
    }
}
