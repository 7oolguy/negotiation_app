@php
    use App\Support\Money;
    use App\Models\Debt;
    use App\Support\DebtPresenter;
@endphp

<div class="space-y-4">
    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-80" data-tour="debts.search"><x-ui.input name="search" label="Buscar" placeholder="Aluno, responsável, CPF ou referência" wire:model.live.debounce.300ms="search" /></div>
        <div class="flex flex-wrap items-end gap-3" data-tour="debts.filters"><div class="w-full sm:w-56"><x-ui.select name="status" label="Status" :options="Debt::STATUSES" placeholder="Todos" wire:model.live="status" /></div>
        <div class="w-full sm:w-48"><x-ui.select name="assigned" label="Atribuição" :options="['sim' => 'Com cobrador', 'nao' => 'Sem cobrador']" placeholder="Todas" wire:model.live="assigned" /></div></div>
    </div>

    <x-ui.table data-tour="debts.table" :empty="$debts->isEmpty() ? 'Nenhuma dívida encontrada.' : null">
        <x-slot:head>
            <tr><x-ui.th>Responsável</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th>Cobrador</x-ui.th><x-ui.th>Status</x-ui.th><x-ui.th align="right">Total</x-ui.th></tr>
        </x-slot:head>
        @foreach ($debts as $debt)
            <tr wire:key="debt-{{ $debt->id }}" class="hover:bg-accent">
                <x-ui.td>
                    <a href="{{ route('app.debts.show', $debt) }}" class="font-medium hover:underline">{{ $debt->guardian?->name }}</a>
                    <p class="text-xs text-muted">{{ $debt->student?->name }}{{ $debt->external_reference ? ' · '.$debt->external_reference : '' }}</p>
                </x-ui.td>
                <x-ui.td>{{ $debt->school?->name }}</x-ui.td>
                <x-ui.td>{{ $debt->activeAssignment?->collector?->name ?? '—' }}</x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="DebtPresenter::statusTone($debt->status)">{{ DebtPresenter::statusLabel($debt->status) }}</x-ui.badge>
                    @if ($hold = DebtPresenter::holdLabel($debt)) <p class="mt-1 text-xs text-warning">{{ $hold }}</p> @endif
                </x-ui.td>
                <x-ui.td align="right">{{ Money::brl($debt->totalAmountCents()) }}</x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>
    {{ $debts->links() }}
</div>
