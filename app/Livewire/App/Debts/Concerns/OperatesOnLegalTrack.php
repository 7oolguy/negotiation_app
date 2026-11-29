<?php

namespace App\Livewire\App\Debts\Concerns;

use App\Services\LegalEscalationService;
use Illuminate\Support\Facades\Storage;

/**
 * Legal tabs of the case page (Serasa, notices, judicial). Same plumbing as
 * the other tabs, plus the legal-team check on every request: these records
 * are privileged and must never reach collectors, finance or schools.
 */
trait OperatesOnLegalTrack
{
    use OperatesOnDebt { authorizeDebt as authorizeDebtView; }

    /** Open form: "{action}" or "{action}:{id}" for a row action; null when closed. */
    public ?string $form = null;

    protected function authorizeDebt(): void
    {
        $this->authorizeDebtView();
        abort_unless(LegalEscalationService::isLegalUser($this->user()), 403);
    }

    public function show(string $form): void
    {
        $this->form = $form;
        $this->flash = null;
        $this->resetValidation();
        $this->prefill();
    }

    /** Per-tab defaults when a form opens (dates default to today). */
    protected function prefill(): void {}

    public function isApprover(): bool
    {
        return LegalEscalationService::isApprover($this->user());
    }

    /** Like attempt(), but drops an uploaded file the service refused, so no orphan stays on the private disk. */
    protected function attemptWithUpload(?string $path, callable $call, string $success, array $resetFields = []): void
    {
        if (! $this->attempt($call, $success, $resetFields) && $path) {
            Storage::disk('private')->delete($path);
        }
    }
}
