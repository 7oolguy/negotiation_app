@php
    use App\Support\Money;
    use App\Models\CommissionEntry;
@endphp

<div class="space-y-6">
    <a href="{{ route('app.finance.invoices.index') }}" class="text-sm text-muted hover:text-foreground">← Faturas de comissão</a>

    <div class="flex flex-wrap items-end justify-between gap-4">
        <dl class="flex flex-wrap gap-8" data-tour="invoice.summary">
            <div><dt class="text-sm text-muted">Escola</dt><dd class="font-medium">{{ $invoice->school?->name }}</dd></div>
            <div><dt class="text-sm text-muted">Competência</dt><dd class="font-medium">{{ $invoice->period_start->format('m/Y') }}</dd></div>
            <div><dt class="text-sm text-muted">Total</dt><dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($invoice->total_cents) }}</dd></div>
            <div><dt class="text-sm text-muted">Fechada em</dt><dd class="font-medium">{{ $invoice->created_at->format('d/m/Y H:i') }}</dd></div>
        </dl>
        <div class="flex gap-2" data-tour="invoice.exports">
            <x-ui.button variant="secondary" :href="route('commission-invoices.csv', $invoice)">Exportar CSV</x-ui.button>
            <x-ui.button variant="secondary" :href="route('commission-invoices.pdf', $invoice)">Exportar PDF</x-ui.button>
        </div>
    </div>

    <x-ui.section data-tour="invoice.lines" title="Lançamentos">
        <x-ui.table :empty="$invoice->lines->isEmpty() ? 'Sem lançamentos.' : null">
            <x-slot:head>
                <tr><x-ui.th>Lançado em</x-ui.th><x-ui.th>Dívida</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th align="right">Base</x-ui.th><x-ui.th align="right">Taxa</x-ui.th><x-ui.th align="right">Valor</x-ui.th></tr>
            </x-slot:head>
            @foreach ($invoice->lines as $line)
                <tr wire:key="line-{{ $line->id }}">
                    <x-ui.td class="whitespace-nowrap">{{ $line->entry->created_at->format('d/m/Y') }}</x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ route('app.debts.show', $line->entry->debt_id) }}">#{{ $line->entry->debt_id }} · {{ $line->entry->debt?->student?->name }}</a></x-ui.td>
                    <x-ui.td>{{ $line->entry->type === CommissionEntry::TYPE_REVERSAL ? 'Estorno / crédito' : 'Comissão' }}</x-ui.td>
                    <x-ui.td align="right">{{ Money::brl($line->entry->base_cents) }}</x-ui.td>
                    <x-ui.td align="right">{{ Money::bps($line->entry->rate_bps) }}</x-ui.td>
                    <x-ui.td align="right">{{ Money::brl($line->amount_cents) }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>
</div>
