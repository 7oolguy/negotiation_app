{{-- Stage action buttons of $case (RunsJudicialStages). Decisions only for approvers; the service also enforces requester != approver. --}}
@php use App\Models\JudicialCase; @endphp

@if ($case->stage === JudicialCase::STAGE_REVIEW && \App\Services\LegalEscalationService::isApprover(auth()->user()))
    <x-ui.button variant="ghost" type="button" wire:click="show('approve-filing:{{ $case->id }}')">Aprovar ajuizamento</x-ui.button>
    <x-ui.button variant="ghost" type="button" wire:click="show('not-file:{{ $case->id }}')">Não ajuizar</x-ui.button>
@endif
@if ($case->stage === JudicialCase::STAGE_FILING_APPROVED)
    <x-ui.button variant="ghost" type="button" wire:click="show('filing:{{ $case->id }}')">Registrar ajuizamento</x-ui.button>
@endif
@if (in_array($case->stage, [JudicialCase::STAGE_FILED, JudicialCase::STAGE_FILING_APPROVED], true))
    <x-ui.button variant="ghost" type="button" wire:click="show('close:{{ $case->id }}')">Encerrar caso</x-ui.button>
@endif
