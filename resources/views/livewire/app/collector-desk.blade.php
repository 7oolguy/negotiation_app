@php
    use App\Support\Money;
    use App\Models\CollectionTask;
    use App\Models\Debt;
    use App\Support\DebtPresenter;
@endphp

<div class="space-y-10">
    <x-ui.section data-tour="desk.tasks" title="Tarefas de hoje" description="Retornos pendentes com prazo até hoje, incluindo atrasados.">
        <x-ui.table :empty="$tasks->isEmpty() ? 'Nenhuma tarefa para hoje.' : null">
            <x-slot:head>
                <tr><x-ui.th>Prazo</x-ui.th><x-ui.th>Tarefa</x-ui.th><x-ui.th>Caso</x-ui.th><x-ui.th>Responsável</x-ui.th><x-ui.th></x-ui.th></tr>
            </x-slot:head>
            @foreach ($tasks as $task)
                <tr wire:key="task-{{ $task->id }}">
                    <x-ui.td class="whitespace-nowrap {{ $task->due_at->isPast() ? 'font-medium text-danger' : '' }}">{{ $task->due_at->format('d/m H:i') }}</x-ui.td>
                    <x-ui.td>
                        {{ $task->title }}
                        @if ($task->priority === 'high') <x-ui.badge tone="warning">Alta</x-ui.badge> @endif
                    </x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ route('app.debts.show', $task->debt) }}">{{ $task->debt?->guardian?->name }}</a>
                        <p class="text-xs text-muted">{{ $task->debt?->student?->name }}</p></x-ui.td>
                    <x-ui.td>{{ $task->assignee?->name }}</x-ui.td>
                    <x-ui.td align="right"><x-ui.button variant="ghost" type="button" data-tour="desk.task-complete" wire:click="completeTask({{ $task->id }})">Concluir</x-ui.button></x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>

    <x-ui.section title="Carteira atribuída" description="Casos com atribuição ativa.">
        <div class="flex flex-wrap items-end gap-3" data-tour="desk.filters">
            <div class="w-full sm:w-56"><x-ui.select name="status" label="Status" :options="Debt::STATUSES" placeholder="Todos" wire:model.live="status" /></div>
            <div class="w-full sm:w-48"><x-ui.select name="paused" label="Retenção" :options="['1' => 'Com retenção', '0' => 'Liberados']" placeholder="Todos" wire:model.live="paused" /></div>
            @if ($collectors)
                <div class="w-full sm:w-56" data-tour="desk.collector-filter"><x-ui.select name="collectorId" label="Cobrador" :options="$collectors" placeholder="Todos" wire:model.live="collectorId" /></div>
            @endif
        </div>

        <x-ui.table data-tour="desk.portfolio" :empty="$portfolio->isEmpty() ? 'Nenhum caso atribuído.' : null">
            <x-slot:head>
                <tr><x-ui.th>Responsável</x-ui.th><x-ui.th>Escola</x-ui.th>@if ($collectors)<x-ui.th>Cobrador</x-ui.th>@endif
                    <x-ui.th>Status</x-ui.th><x-ui.th align="right">Total</x-ui.th><x-ui.th align="right">Tarefas</x-ui.th></tr>
            </x-slot:head>
            @foreach ($portfolio as $debt)
                <tr wire:key="debt-{{ $debt->id }}" class="hover:bg-accent">
                    <x-ui.td>
                        <a href="{{ route('app.debts.show', $debt) }}" class="font-medium hover:underline">{{ $debt->guardian?->name }}</a>
                        <p class="text-xs text-muted">{{ $debt->student?->name }}{{ $debt->external_reference ? ' · '.$debt->external_reference : '' }}</p>
                    </x-ui.td>
                    <x-ui.td>{{ $debt->school?->name }}</x-ui.td>
                    @if ($collectors)<x-ui.td>{{ $debt->activeAssignment?->collector?->name }}</x-ui.td>@endif
                    <x-ui.td>
                        <x-ui.badge :tone="DebtPresenter::statusTone($debt->status)">{{ DebtPresenter::statusLabel($debt->status) }}</x-ui.badge>
                        @if ($hold = DebtPresenter::holdLabel($debt)) <p class="mt-1 text-xs text-warning">{{ $hold }}</p> @endif
                    </x-ui.td>
                    <x-ui.td align="right">{{ Money::brl($debt->totalAmountCents()) }}</x-ui.td>
                    <x-ui.td align="right">{{ $debt->pending_tasks_count ?: '—' }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
        {{ $portfolio->links() }}
    </x-ui.section>
</div>
