@php
    use App\Support\Money;
    use App\Models\Debt;
    use App\Support\DebtPresenter;
@endphp

<div class="space-y-4">
    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-72" data-tour="pdebts.search">
            <x-ui.input name="search" label="Buscar" placeholder="Aluno, responsável ou referência" wire:model.live.debounce.300ms="search" />
        </div>
        <div class="w-full sm:w-56" data-tour="pdebts.status">
            <x-ui.select name="status" label="Situação" :options="Debt::STATUSES" placeholder="Todas" wire:model.live="status" />
        </div>
    </div>

    <x-ui.table data-tour="pdebts.table" :empty="$debts->isEmpty() ? 'Nenhuma dívida encontrada.' : null">
        <x-slot:head>
            <tr><x-ui.th>Aluno</x-ui.th><x-ui.th>Responsável</x-ui.th><x-ui.th>Referência</x-ui.th><x-ui.th>Situação</x-ui.th>
                <x-ui.th align="right">Valor original</x-ui.th><x-ui.th align="right">Recebido</x-ui.th></tr>
        </x-slot:head>
        @foreach ($debts as $debt)
            <tr wire:key="debt-{{ $debt->id }}" class="hover:bg-accent">
                <x-ui.td>
                    <a href="{{ route('portal.debts.show', $debt) }}" class="font-medium underline-offset-2 hover:underline">{{ $debt->student?->name }}</a>
                    <p class="text-xs text-muted">{{ $debt->school?->name }}</p>
                </x-ui.td>
                <x-ui.td>{{ $debt->guardian?->name }}</x-ui.td>
                <x-ui.td>{{ $debt->external_reference ?? '—' }}</x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="DebtPresenter::statusTone($debt->status)">{{ DebtPresenter::statusLabel($debt->status) }}</x-ui.badge>
                    @if ($hold = DebtPresenter::holdLabel($debt))
                        <p class="mt-1 text-xs text-warning">{{ $hold }}</p>
                    @endif
                </x-ui.td>
                <x-ui.td align="right">{{ Money::brl($debt->totalAmountCents()) }}</x-ui.td>
                <x-ui.td align="right">{{ Money::brl((int) $debt->recovered_cents) }}</x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>

    {{ $debts->links() }}
</div>
