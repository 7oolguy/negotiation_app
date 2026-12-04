@php
    use App\Support\Money;
    use App\Models\Debt;
    use App\Livewire\App\Debts\Index;
@endphp

<div class="space-y-4">
    <nav class="flex flex-wrap gap-1 border-b border-border" aria-label="Visões">
        @foreach (Index::VIEWS as $key => $label)
            <button type="button" wire:click="$set('view', '{{ $key }}')" @class([
                '-mb-px border-b-2 px-3 py-2 text-sm',
                'border-primary font-medium text-foreground' => $this->currentView() === $key,
                'border-transparent text-muted hover:text-foreground' => $this->currentView() !== $key,
            ])>{{ $label }}</button>
        @endforeach
    </nav>

    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-80"><x-ui.input name="search" label="Buscar" placeholder="Aluno, responsável, CPF, referência ou processo" wire:model.live.debounce.300ms="search" /></div>
        <div class="w-full sm:w-44"><x-ui.select name="stage" label="Etapa" :options="Debt::STAGES" placeholder="Todas" wire:model.live="stage" /></div>
        <div class="w-full sm:w-44"><x-ui.select name="situation" label="Situação" :options="Debt::SITUATIONS" placeholder="Todas" wire:model.live="situation" /></div>
        @if (count($schools) > 1)
            <div class="w-full sm:w-56"><x-ui.select name="schoolId" label="Escola" :options="$schools" placeholder="Todas" wire:model.live="schoolId" /></div>
        @endif
    </div>

    <x-ui.table :empty="$cases->isEmpty() ? 'Nenhum caso encontrado.' : null">
        <x-slot:head>
            <tr><x-ui.th>Caso</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th>Responsável</x-ui.th><x-ui.th>Etapa / situação</x-ui.th><x-ui.th align="right">Tarefas</x-ui.th><x-ui.th align="right">Saldo</x-ui.th></tr>
        </x-slot:head>
        @foreach ($cases as $debt)
            <tr wire:key="case-{{ $debt->id }}" class="hover:bg-accent">
                <x-ui.td>
                    <a href="{{ route('app.debts.show', $debt) }}" class="font-medium hover:underline">{{ $debt->guardian?->name }}</a>
                    <p class="text-xs text-muted">{{ $debt->student?->name }}{{ $debt->external_reference ? ' · '.$debt->external_reference : '' }}</p>
                </x-ui.td>
                <x-ui.td>{{ $debt->school?->name }}</x-ui.td>
                <x-ui.td>{{ $debt->activeAssignment?->collector?->name ?? '—' }}</x-ui.td>
                <x-ui.td><x-ui.case-badges :debt="$debt" /></x-ui.td>
                <x-ui.td align="right" class="tabular-nums">{{ $debt->pending_tasks_count ?: '—' }}</x-ui.td>
                <x-ui.td align="right" class="tabular-nums">{{ Money::brl($debt->isFinished() ? 0 : $debt->remainingCents()) }}</x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>
    {{ $cases->links() }}
</div>
