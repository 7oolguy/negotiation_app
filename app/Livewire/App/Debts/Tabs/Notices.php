<?php

namespace App\Livewire\App\Debts\Tabs;

use App\Livewire\App\Debts\Concerns\OperatesOnLegalTrack;
use App\Models\ExtrajudicialNotice;
use App\Services\LegalEscalationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Extrajudicial notices of a debt: draft with document checklist, send
 * (the document actually sent goes to the private disk), then delivery or
 * return and the response. The wording is the legal team's, never generated.
 */
class Notices extends Component
{
    use OperatesOnLegalTrack, WithFileUploads;

    /** @var list<string> checked checklist keys; the service stores a key => bool map */
    public array $checked = [];

    /** Draft notes, return/cancel reason or response text, depending on the open form. */
    public string $notes = '';

    /** @var TemporaryUploadedFile|null */
    public $document = null;

    public string $deliveryMethod = '';

    public string $trackingCode = '';

    public string $date = '';

    public string $responseDeadline = '';

    protected function prefill(): void
    {
        $this->date = today()->toDateString();
        $this->notes = '';

        // Checklist form starts from what is already checked on that draft.
        if (str_starts_with((string) $this->form, 'checklist:')) {
            $notice = $this->notice((int) substr($this->form, 10));
            $this->checked = array_keys(array_filter($notice->document_checklist ?? []));
        } elseif ($this->form === 'draft') {
            $this->checked = [];
        }
    }

    public function draft(LegalEscalationService $legal): void
    {
        $this->attempt(fn () => $legal->draftNotice($this->debt, $this->checklistMap(), $this->user(), $this->notes ?: null),
            'Rascunho criado.', ['form', 'checked', 'notes']);
    }

    public function saveChecklist(int $id, LegalEscalationService $legal): void
    {
        $notice = $this->notice($id);
        $this->attempt(fn () => $legal->updateNoticeChecklist($notice, $this->checklistMap(), $this->user()), 'Checklist atualizado.', ['form', 'checked']);
    }

    public function send(int $id, LegalEscalationService $legal): void
    {
        $notice = $this->notice($id);
        $this->validate([
            'document' => ['required', 'file', 'max:10240'],
            'deliveryMethod' => ['required', 'in:'.implode(',', array_keys(config('legal.delivery_methods')))],
            'trackingCode' => ['nullable', 'string', 'max:255'],
            'date' => ['required', 'date'],
            'responseDeadline' => ['required', 'date'],
        ], [], ['document' => 'notificação enviada', 'deliveryMethod' => 'meio de envio', 'date' => 'data do envio', 'responseDeadline' => 'prazo para resposta']);

        $path = $this->document->store('legal/notices', 'private');
        $this->attemptWithUpload($path, fn () => $legal->sendNotice($notice, [
            'notice_path' => $path,
            'notice_original_name' => $this->document->getClientOriginalName(),
            'delivery_method' => $this->deliveryMethod,
            'tracking_code' => $this->trackingCode ?: null,
            'sent_on' => $this->date,
            'response_deadline' => $this->responseDeadline,
        ], $this->user()), 'Envio registrado.', ['form', 'document', 'deliveryMethod', 'trackingCode', 'responseDeadline']);
    }

    public function markDelivered(int $id, LegalEscalationService $legal): void
    {
        $notice = $this->notice($id);
        $this->validate(['date' => ['required', 'date']], [], ['date' => 'data da entrega']);

        $this->attempt(fn () => $legal->markNoticeDelivered($notice, CarbonImmutable::parse($this->date), $this->user()), 'Entrega registrada.', ['form']);
    }

    public function markReturned(int $id, LegalEscalationService $legal): void
    {
        $notice = $this->notice($id);
        $this->validate(['notes' => ['required', 'string']], [], ['notes' => 'motivo da devolução']);

        $this->attempt(fn () => $legal->markNoticeReturned($notice, $this->notes, $this->user()), 'Devolução registrada.', ['form', 'notes']);
    }

    public function registerResponse(int $id, LegalEscalationService $legal): void
    {
        $notice = $this->notice($id);
        $this->validate(['date' => ['required', 'date'], 'notes' => ['required', 'string']], [], ['date' => 'data da resposta', 'notes' => 'resposta']);

        $this->attempt(fn () => $legal->registerNoticeResponse($notice, CarbonImmutable::parse($this->date), $this->notes, $this->user()), 'Resposta registrada.', ['form', 'notes']);
    }

    public function cancel(int $id, LegalEscalationService $legal): void
    {
        $notice = $this->notice($id);
        $this->validate(['notes' => ['required', 'string']], [], ['notes' => 'motivo']);

        $this->attempt(fn () => $legal->cancelNotice($notice, $this->notes, $this->user()), 'Rascunho cancelado.', ['form', 'notes']);
    }

    /** @return array<string, bool> */
    private function checklistMap(): array
    {
        return array_fill_keys(array_map('strval', $this->checked), true);
    }

    /** Notice of THIS debt only (ids come from the browser). */
    private function notice(int $id): ExtrajudicialNotice
    {
        return $this->debt->extrajudicialNotices()->whereKey($id)->firstOrFail();
    }

    public function render(): View
    {
        return view('livewire.app.debts.tabs.notices', [
            'notices' => $this->debt->extrajudicialNotices()->latest()->get(),
        ]);
    }
}
