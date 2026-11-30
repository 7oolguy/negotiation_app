<?php

namespace App\Livewire\App\Debts\Tabs;

use App\Livewire\App\Debts\Concerns\OperatesOnDebt;
use App\Models\Agreement;
use App\Services\AgreementService;
use App\Support\MoneyInput;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Promises and agreements of a debt: propose, approve/reject (manager, not
 * the proposer), record the signature, mark broken or cancel. The rules
 * (limits, one open agreement, holds, separation of duties) are in AgreementService.
 */
class Agreements extends Component
{
    use OperatesOnDebt, WithFileUploads;

    /** propose | sign:{id} | approve:{id} | reject:{id} | broken:{id} | cancel:{id} | null */
    public ?string $form = null;

    public ?int $expanded = null;

    public string $kind = Agreement::KIND_AGREEMENT;

    public string $discount = '0';

    public string $entry = '0';

    public string $installments = '1';

    public string $firstDueDate = '';

    public string $notes = '';

    public string $reason = '';

    public string $acceptanceChannel = '';

    public string $acceptedAt = '';

    /** @var TemporaryUploadedFile|null */
    public $acceptanceEvidence = null;

    public function show(string $form): void
    {
        $this->form = $form;
        $this->flash = null;
        $this->resetValidation();
        $this->firstDueDate = today()->addDays(7)->toDateString();
        $this->acceptedAt = now()->format('Y-m-d\TH:i');
    }

    public function propose(AgreementService $agreements): void
    {
        $this->validate([
            'kind' => ['required', 'in:'.implode(',', array_keys(Agreement::KINDS))],
            'installments' => ['required_if:kind,'.Agreement::KIND_AGREEMENT, 'nullable', 'integer', 'min:0', 'max:360'],
            'firstDueDate' => ['required', 'date', 'after_or_equal:today'],
        ], [], ['installments' => 'parcelas', 'firstDueDate' => 'vencimento']);

        $discount = MoneyInput::toCents($this->discount ?: '0');
        $entry = MoneyInput::toCents($this->entry ?: '0');
        if ($discount === null || $entry === null) {
            $this->addError($discount === null ? 'discount' : 'entry', 'Valor inválido, ex.: 150,00.');

            return;
        }

        $isAgreement = $this->kind === Agreement::KIND_AGREEMENT;
        $this->attempt(fn () => $agreements->propose($this->debt, [
            'kind' => $this->kind,
            'discount_cents' => $discount,
            'entry_amount_cents' => $isAgreement ? $entry : 0,
            'installments_count' => $isAgreement ? (int) $this->installments : 0,
            'first_due_date' => $this->firstDueDate,
            'notes' => $this->notes ?: null,
        ], $this->user()), 'Negociação registrada.', ['form', 'discount', 'entry', 'installments', 'notes']);
    }

    public function decide(int $id, AgreementService $agreements): void
    {
        $agreement = $this->agreement($id);
        $approve = $this->form === "approve:{$id}";
        if (! $approve) {
            $this->validate(['reason' => ['required', 'string']], [], ['reason' => 'motivo']);
        }

        $this->attempt(fn () => $approve
            ? $agreements->approve($agreement, $this->user(), $this->reason ?: null)
            : $agreements->reject($agreement, $this->user(), $this->reason),
            $approve ? 'Acordo aprovado.' : 'Acordo reprovado.', ['form', 'reason']);
    }

    public function sign(int $id, AgreementService $agreements): void
    {
        $agreement = $this->agreement($id);
        $this->validate([
            'acceptanceChannel' => ['required', 'in:'.implode(',', array_keys(Agreement::ACCEPTANCE_CHANNELS))],
            'acceptedAt' => ['required', 'date', 'before_or_equal:now'],
            'acceptanceEvidence' => ['required', 'file', 'max:10240'],
        ], [], ['acceptanceChannel' => 'canal do aceite', 'acceptedAt' => 'data do aceite', 'acceptanceEvidence' => 'evidência do aceite']);

        $this->attempt(fn () => $agreements->sign($agreement, [
            'acceptance_channel' => $this->acceptanceChannel,
            'accepted_at' => $this->acceptedAt,
            'acceptance_evidence_path' => $this->acceptanceEvidence->store('agreement-evidence', 'private'),
            'acceptance_evidence_original_name' => $this->acceptanceEvidence->getClientOriginalName(),
        ], $this->user()), 'Assinatura registrada. A dívida só é quitada após a confirmação dos pagamentos.', ['form', 'acceptanceChannel', 'acceptanceEvidence']);
    }

    public function close(int $id, AgreementService $agreements): void
    {
        $agreement = $this->agreement($id);
        $this->validate(['reason' => ['required', 'string']], [], ['reason' => 'motivo']);

        $this->attempt(fn () => $this->form === "broken:{$id}"
            ? $agreements->markBroken($agreement, $this->reason, $this->user())
            : $agreements->cancel($agreement, $this->reason, $this->user()),
            'Negociação encerrada.', ['form', 'reason']);
    }

    /** Agreement of THIS debt only (ids come from the browser). */
    private function agreement(int $id): Agreement
    {
        return $this->debt->agreements()->whereKey($id)->firstOrFail();
    }

    public function isApprover(): bool
    {
        return $this->user()->hasAnyRole(AgreementService::APPROVER_ROLES);
    }

    public function render(): View
    {
        return view('livewire.app.debts.tabs.agreements', [
            'agreements' => $this->debt->agreements()->with(['creator', 'approver', 'installments'])->latest()->get(),
            'limits' => app(AgreementService::class)->authorizedLimits($this->debt),
        ]);
    }
}
