@php
    use App\Models\SerasaRecord;

    $fileInput = 'block w-full text-sm text-muted file:mr-3 file:rounded-bt file:border file:border-border file:bg-background file:px-3 file:py-1.5 file:text-foreground';
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($form === 'request')
        <x-ui.card class="max-w-2xl">
            <form wire:submit="requestNegativation" class="space-y-4">
                <h2 class="font-semibold">Solicitar negativação</h2>
                <p class="text-sm text-muted">Vai para aprovação de um gestor diferente de quem solicita.</p>
                <x-ui.textarea name="analysisNotes" label="Análise" wire:model="analysisNotes" />
                <div class="space-y-1.5">
                    <label for="evidence" class="block text-sm font-medium">Documentos de suporte (opcional, disco privado)</label>
                    <input id="evidence" type="file" wire:model="evidence" class="{{ $fileInput }}">
                    @error('evidence') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                </div>
                <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Solicitar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
        </x-ui.card>
    @elseif ($form === 'skip')
        <x-ui.card class="max-w-2xl">
            <form wire:submit="skipNegativation" class="space-y-4">
                <h2 class="font-semibold">Registrar não negativação</h2>
                <x-ui.textarea name="notes" label="Justificativa" wire:model="notes" />
                <div class="flex gap-2"><x-ui.button>Registrar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
        </x-ui.card>
    @else
        <div class="flex flex-wrap gap-2">
            <x-ui.button type="button" wire:click="show('request')">Solicitar negativação</x-ui.button>
            <x-ui.button variant="secondary" type="button" wire:click="show('skip')">Registrar não negativação</x-ui.button>
        </div>
    @endif

    <x-ui.table :empty="$records->isEmpty() ? 'Sem registros Serasa.' : null">
        <x-slot:head>
            <tr><x-ui.th>Solicitado</x-ui.th><x-ui.th>Status</x-ui.th><x-ui.th>Análise / justificativa</x-ui.th><x-ui.th>Solicitante</x-ui.th><x-ui.th>Decisão</x-ui.th><x-ui.th>Inclusão</x-ui.th><x-ui.th>Exclusão</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($records as $r)
            <tr wire:key="serasa-{{ $r->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $r->created_at->format('d/m/Y H:i') }}</x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="match ($r->status) { SerasaRecord::STATUS_PENDING_REVIEW, SerasaRecord::STATUS_APPROVED => 'warning', SerasaRecord::STATUS_INCLUDED => 'danger', default => 'neutral' }">
                        {{ SerasaRecord::STATUSES[$r->status] ?? $r->status }}
                    </x-ui.badge>
                </x-ui.td>
                <x-ui.td>{{ $r->analysis_notes ?? $r->skip_justification }}</x-ui.td>
                <x-ui.td>{{ $r->requester?->name }}</x-ui.td>
                <x-ui.td>{{ $r->decider?->name ?? '—' }} @if ($r->decision_notes) <p class="text-xs text-muted">{{ $r->decision_notes }}</p> @endif</x-ui.td>
                <x-ui.td class="whitespace-nowrap">{{ $r->included_on?->format('d/m/Y') ?? '—' }}</x-ui.td>
                <x-ui.td class="whitespace-nowrap">{{ $r->excluded_on?->format('d/m/Y') ?? '—' }} @if ($r->exclusion_reason) <p class="text-xs text-muted">{{ $r->exclusion_reason }}</p> @endif</x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap">
                    @if ($r->evidence_path)
                        <a class="text-sm text-muted hover:text-foreground" href="{{ route('legal.serasa-evidence', $r) }}" target="_blank">Documentos</a>
                    @endif
                    @if ($r->status === SerasaRecord::STATUS_PENDING_REVIEW && $this->isApprover())
                        <x-ui.button variant="ghost" type="button" wire:click="show('approve:{{ $r->id }}')">Aprovar</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('reject:{{ $r->id }}')">Rejeitar</x-ui.button>
                    @endif
                    @if ($r->status === SerasaRecord::STATUS_APPROVED)
                        <x-ui.button variant="ghost" type="button" wire:click="show('include:{{ $r->id }}')">Registrar inclusão</x-ui.button>
                    @endif
                    @if ($r->status === SerasaRecord::STATUS_INCLUDED)
                        <x-ui.button variant="ghost" type="button" wire:click="show('exclude:{{ $r->id }}')">Registrar exclusão</x-ui.button>
                    @endif
                </x-ui.td>
            </tr>
            @if ($form && str_ends_with($form, ':'.$r->id))
                @php [$action] = explode(':', $form); @endphp
                <tr wire:key="serasa-form-{{ $r->id }}"><td colspan="8" class="bg-surface px-4 py-4">
                    @switch($action)
                        @case('approve')
                        @case('reject')
                            <form wire:submit="decide({{ $r->id }}, {{ $action === 'approve' ? 'true' : 'false' }})" class="max-w-xl space-y-3">
                                <x-ui.textarea name="notes" :label="$action === 'approve' ? 'Observações' : 'Motivo da rejeição'" rows="2" wire:model="notes" />
                                <div class="flex gap-2"><x-ui.button :variant="$action === 'reject' ? 'danger' : 'primary'">{{ $action === 'approve' ? 'Aprovar' : 'Rejeitar' }}</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                        @case('include')
                            <form wire:submit="registerInclusion({{ $r->id }})" class="max-w-xl space-y-3">
                                <x-ui.input name="date" type="date" label="Data da inclusão" :max="today()->toDateString()" wire:model="date" />
                                <div class="flex gap-2"><x-ui.button variant="danger">Registrar inclusão</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                        @case('exclude')
                            <form wire:submit="registerExclusion({{ $r->id }})" class="max-w-xl space-y-3">
                                <x-ui.input name="date" type="date" label="Data da exclusão" :max="today()->toDateString()" wire:model="date" />
                                <x-ui.textarea name="notes" label="Motivo" rows="2" wire:model="notes" />
                                <div class="flex gap-2"><x-ui.button>Registrar exclusão</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                    @endswitch
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
</div>
