@php
    use App\Support\Money;
    use App\Livewire\App\Finance\Invoices\Index;
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($form === 'close')
        <x-ui.card class="max-w-2xl">
            <form wire:submit="closeMonth" class="space-y-4">
                <h2 class="font-semibold">Fechar mês</h2>
                <p class="text-sm text-muted">Gera a fatura com os lançamentos ainda não faturados até o fim do mês. Comissões contestadas ficam retidas. Repetir o fechamento devolve a mesma fatura.</p>
                <x-ui.select name="schoolId" label="Escola" :options="$schools" placeholder="Selecione" wire:model="schoolId" />
                <x-ui.select name="month" label="Competência" :options="Index::closableMonths()" wire:model="month" />
                <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Fechar mês</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif

    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="w-full sm:w-64" data-tour="inv.school-filter"><x-ui.select name="filterSchoolId" label="Escola" :options="$schools" placeholder="Todas" wire:model.live="filterSchoolId" /></div>
        @if ($form !== 'close')
            <x-ui.button type="button" data-tour="inv.close-month" wire:click="show('close')">Fechar mês</x-ui.button>
        @endif
    </div>

    <x-ui.table data-tour="inv.table" :empty="$invoices->isEmpty() ? 'Nenhuma fatura emitida.' : null">
        <x-slot:head>
            <tr><x-ui.th>Competência</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th align="right">Lançamentos</x-ui.th><x-ui.th align="right">Total</x-ui.th><x-ui.th>Fechada em</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($invoices as $i)
            <tr wire:key="invoice-{{ $i->id }}" class="hover:bg-accent">
                <x-ui.td><a class="font-medium hover:underline" href="{{ route('app.finance.invoices.show', $i) }}">{{ $i->period_start->format('m/Y') }}</a></x-ui.td>
                <x-ui.td>{{ $i->school?->name }}</x-ui.td>
                <x-ui.td align="right">{{ $i->lines_count }}</x-ui.td>
                <x-ui.td align="right" class="font-semibold">{{ Money::brl($i->total_cents) }}</x-ui.td>
                <x-ui.td class="whitespace-nowrap">{{ $i->created_at->format('d/m/Y H:i') }}</x-ui.td>
                <x-ui.td align="right" class="space-x-3 whitespace-nowrap text-sm" data-tour="inv.exports">
                    <a class="text-muted hover:text-foreground" href="{{ route('app.finance.invoices.show', $i) }}">Ver</a>
                    <a class="text-muted hover:text-foreground" href="{{ route('commission-invoices.csv', $i) }}">CSV</a>
                    <a class="text-muted hover:text-foreground" href="{{ route('commission-invoices.pdf', $i) }}">PDF</a>
                </x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>
    {{ $invoices->links() }}
</div>
