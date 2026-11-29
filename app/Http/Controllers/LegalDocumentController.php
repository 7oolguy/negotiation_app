<?php

namespace App\Http\Controllers;

use App\Models\ExtrajudicialNotice;
use App\Models\SerasaRecord;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Authorized, audited downloads of private legal documents. */
class LegalDocumentController extends Controller
{
    public function serasaEvidence(SerasaRecord $record): StreamedResponse
    {
        return $this->download($record, $record->evidence_path, $record->evidence_original_name, 'serasa_evidence_downloaded');
    }

    public function notice(ExtrajudicialNotice $notice): StreamedResponse
    {
        return $this->download($notice, $notice->notice_path, $notice->notice_original_name, 'notice_document_downloaded');
    }

    private function download(Model $record, ?string $path, ?string $name, string $event): StreamedResponse
    {
        Gate::authorize('downloadDocument', $record);

        abort_if(blank($path) || ! Storage::disk('private')->exists($path), 404);

        AuditLogger::log(event: $event, auditable: $record, metadata: ['debt_id' => $record->getAttribute('debt_id'), 'path' => $path]);

        return Storage::disk('private')->download($path, $name ?: basename($path));
    }
}
