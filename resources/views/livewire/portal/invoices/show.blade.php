@php
    use App\Support\Money;
    use App\Models\CommissionDispute;
    use App\Models\CommissionEntry;
@endphp

<div class="space-y-6">
    <a href="{{ route('portal.invoices.index') }}" class="text-sm text-muted hover:text-foreground">← Faturas</a>

    @if (session('status'))
        <x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>
    @endif

    <div class="flex flex-wrap items-end justify-between gap-4">
        <dl class="flex flex-wrap gap-8" data-tour="pinvoice.summary">
            <div><dt class="text-sm text-muted">Escola</dt><dd class="font-medium">{{ $invoice->school?->name }}</dd></div>
            <div><dt class="text-sm text-muted">Competência</dt><dd class="font-medium">{{ $invoice->period_start->format('m/Y') }}</dd></div>
            <div><dt class="text-sm text-muted">Total</dt><dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($invoice->total_cents) }}</dd></div>
        </dl>
        <div class="flex gap-2" data-tour="pinvoice.exports">
            <x-ui.button variant="secondary" :href="route('commission-invoices.csv', $invoice)">CSV</x-ui.button>
            <x-ui.button variant="secondary" :href="route('commission-invoices.pdf', $invoice)">PDF</x-ui.button>
        </div>
    </div>

    <x-ui.table data-tour="pinvoice.lines" :empty="$invoice->lines->isEmpty() ? 'Sem lançamentos.' : null">
        <x-slot:head>
            <tr><x-ui.th>Aluno</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th align="right">Base</x-ui.th><x-ui.th align="right">Taxa</x-ui.th>
                <x-ui.th align="right">Valor</x-ui.th><x-ui.th>Contestação</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($invoice->lines as $line)
            @php
                $entry = $line->entry;
                $dispute = $entry->disputes->sortByDesc('id')->first();
                $canContest = $entry->type === CommissionEntry::TYPE_COMMISSION && ! $entry->disputes->contains('status', CommissionDispute::STATUS_OPEN);
            @endphp
            <tr wire:key="line-{{ $line->id }}">
                <x-ui.td>{{ $entry->debt?->student?->name }}</x-ui.td>
                <x-ui.td>{{ $entry->type === CommissionEntry::TYPE_REVERSAL ? 'Estorno / crédito' : 'Comissão' }}</x-ui.td>
                <x-ui.td align="right">{{ Money::brl($entry->base_cents) }}</x-ui.td>
                <x-ui.td align="right">{{ Money::bps($entry->rate_bps) }}</x-ui.td>
                <x-ui.td align="right">{{ Money::brl($line->amount_cents) }}</x-ui.td>
                <x-ui.td>
                    @if ($dispute)
                        <x-ui.badge :tone="$dispute->status === CommissionDispute::STATUS_OPEN ? 'warning' : 'neutral'">
                            {{ match ($dispute->status) { CommissionDispute::STATUS_OPEN => 'Em análise', CommissionDispute::STATUS_UPHELD => 'Mantida', CommissionDispute::STATUS_CANCELLED => 'Cancelada (crédito)', default => $dispute->status } }}
                        </x-ui.badge>
                    @else
                        —
                    @endif
                </x-ui.td>
                <x-ui.td align="right">
                    @if ($canContest && $contesting !== $entry->id)
                        <x-ui.button variant="ghost" type="button" data-tour="pinvoice.contest" wire:click="$set('contesting', {{ $entry->id }})">Contestar</x-ui.button>
                    @endif
                </x-ui.td>
            </tr>
            @if ($contesting === $entry->id)
                <tr wire:key="contest-{{ $line->id }}">
                    <td colspan="7" class="bg-surface px-4 py-4">
                        <form wire:submit="contest" class="max-w-xl space-y-3">
                            <p class="text-sm text-muted">O escritório analisa a contestação. Se procedente, o valor volta como crédito na próxima fatura.</p>
                            <x-ui.textarea name="reason" label="Motivo da contestação" wire:model="reason" />
                            <div class="flex gap-2">
                                <x-ui.button>Enviar contestação</x-ui.button>
                                <x-ui.button variant="ghost" type="button" wire:click="$set('contesting', null)">Cancelar</x-ui.button>
                            </div>
                        </form>
                    </td>
                </tr>
            @endif
        @endforeach
    </x-ui.table>
</div>
