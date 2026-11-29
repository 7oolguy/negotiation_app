@php
    use App\Models\JudicialCase;
    use App\Support\JudicialPresenter;
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($form === 'review')
        <x-ui.card class="max-w-2xl">
            <form wire:submit="openReview" class="space-y-4">
                <h2 class="font-semibold">Solicitar análise judicial</h2>
                <p class="text-sm text-muted">A decisão de ajuizar cabe a um gestor diferente de quem solicita.</p>
                <x-ui.textarea name="reviewNotes" label="Fundamentos" wire:model="reviewNotes" />
                <div class="flex gap-2"><x-ui.button>Solicitar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
        </x-ui.card>
    @else
        <x-ui.button type="button" wire:click="show('review')">Solicitar análise judicial</x-ui.button>
    @endif

    <x-ui.table :empty="$cases->isEmpty() ? 'Sem casos judiciais.' : null">
        <x-slot:head>
            <tr><x-ui.th>Aberto</x-ui.th><x-ui.th>Etapa</x-ui.th><x-ui.th>Fundamentos</x-ui.th><x-ui.th>Decisão</x-ui.th><x-ui.th>Processo</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($cases as $case)
            <tr wire:key="case-{{ $case->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $case->created_at->format('d/m/Y') }}</x-ui.td>
                <x-ui.td><x-ui.badge :tone="JudicialPresenter::stageTone($case->stage)">{{ JudicialCase::STAGES[$case->stage] ?? $case->stage }}</x-ui.badge></x-ui.td>
                <x-ui.td>{{ $case->review_notes }}</x-ui.td>
                <x-ui.td>{{ $case->reviewer?->name ?? '—' }} @if ($case->review_decision_notes) <p class="text-xs text-muted">{{ $case->review_decision_notes }}</p> @endif</x-ui.td>
                <x-ui.td>{{ $case->case_number ?? '—' }}</x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap">
                    @include('livewire.app.legal.partials.stage-buttons')
                    <x-ui.button variant="secondary" :href="route('app.legal.cases.show', $case)">Abrir caso</x-ui.button>
                </x-ui.td>
            </tr>
            @if ($form && str_ends_with($form, ':'.$case->id))
                <tr wire:key="case-form-{{ $case->id }}"><td colspan="6" class="bg-surface px-4 py-4">
                    @include('livewire.app.legal.partials.stage-form')
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
</div>
