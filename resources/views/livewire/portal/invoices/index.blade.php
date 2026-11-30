@php use App\Support\Money; @endphp

<div class="space-y-4">
    <x-ui.table data-tour="pinv.table" :empty="$invoices->isEmpty() ? 'Nenhuma fatura emitida.' : null">
        <x-slot:head>
            <tr><x-ui.th>Competência</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th align="right">Lançamentos</x-ui.th><x-ui.th align="right">Total</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($invoices as $invoice)
            <tr wire:key="invoice-{{ $invoice->id }}" class="hover:bg-accent">
                <x-ui.td><a href="{{ route('portal.invoices.show', $invoice) }}" class="font-medium hover:underline">{{ $invoice->period_start->format('m/Y') }}</a></x-ui.td>
                <x-ui.td>{{ $invoice->school?->name }}</x-ui.td>
                <x-ui.td align="right">{{ $invoice->lines_count }}</x-ui.td>
                <x-ui.td align="right" class="font-semibold">{{ Money::brl($invoice->total_cents) }}</x-ui.td>
                <x-ui.td align="right" class="whitespace-nowrap" data-tour="pinv.exports">
                    <a href="{{ route('commission-invoices.csv', $invoice) }}" class="text-muted hover:text-foreground">CSV</a> ·
                    <a href="{{ route('commission-invoices.pdf', $invoice) }}" class="text-muted hover:text-foreground">PDF</a>
                </x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>

    {{ $invoices->links() }}
</div>
