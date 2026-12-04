@php
    use App\Support\Money;
    use App\Models\Payment;
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-64"><x-ui.select name="status" label="Situação" :options="Payment::STATUSES" placeholder="Todos" wire:model.live="status" /></div>
    </div>

    <x-ui.table :empty="$payments->isEmpty() ? 'Nenhum pagamento encontrado.' : null">
        <x-slot:head>
            <tr><x-ui.th>Pago em</x-ui.th><x-ui.th>Caso</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th>Recebido por</x-ui.th><x-ui.th>Forma</x-ui.th><x-ui.th align="right">Valor</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th>Informado por</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($payments as $p)
            <tr wire:key="payment-{{ $p->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $p->paid_on?->format('d/m/Y') }}</x-ui.td>
                <x-ui.td><a class="hover:underline" href="{{ route('app.debts.show', $p->debt_id) }}">#{{ $p->debt_id }} · {{ $p->debt?->student?->name }}</a></x-ui.td>
                <x-ui.td>{{ $p->debt?->school?->name }}</x-ui.td>
                <x-ui.td>{{ Payment::RECEIVERS[$p->received_by] ?? $p->received_by }}</x-ui.td>
                <x-ui.td>{{ Payment::METHODS[$p->method] ?? '—' }}</x-ui.td>
                <x-ui.td align="right">{{ Money::brl($p->amount_cents) }}</x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="$p->statusTone()">{{ Payment::STATUSES[$p->status] ?? $p->status }}</x-ui.badge>
                    @if ($p->review_notes) <p class="mt-1 text-xs text-muted">{{ $p->review_notes }}</p> @endif
                    @if ($p->refund_reason) <p class="mt-1 text-xs text-muted">Estorno: {{ $p->refund_reason }}</p> @endif
                    @if ($p->unallocated_cents > 0) <p class="mt-1 text-xs text-warning">{{ Money::brl($p->unallocated_cents) }} acima do saldo da dívida</p> @endif
                </x-ui.td>
                <x-ui.td class="whitespace-nowrap">{{ $p->reporter?->name ?? '—' }}<p class="text-xs text-muted">{{ $p->created_at->format('d/m/Y H:i') }}</p></x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap">
                    @if (filled($p->evidence_path))
                        <a class="text-sm text-muted hover:text-foreground" href="{{ route('payments.evidence', $p) }}" target="_blank">Comprovante</a>
                    @endif
                    @if ($p->status === Payment::STATUS_REPORTED)
                        <x-ui.button variant="ghost" type="button" wire:click="show('confirm:{{ $p->id }}')">Confirmar</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('reject:{{ $p->id }}')">Recusar</x-ui.button>
                    @elseif ($p->status === Payment::STATUS_CONFIRMED)
                        <x-ui.button variant="ghost" type="button" wire:click="show('refund:{{ $p->id }}')">Estornar</x-ui.button>
                    @endif
                </x-ui.td>
            </tr>
            @if ($form === 'confirm:'.$p->id)
                <tr wire:key="payment-form-{{ $p->id }}"><td colspan="9" class="bg-surface px-4 py-4">
                    <form wire:submit="confirm({{ $p->id }})" class="max-w-xl space-y-3">
                        <p class="text-sm text-muted">Confirme somente depois de conferir o crédito no extrato de quem recebeu.</p>
                        <x-ui.input name="amount" label="Valor conferido (R$)" inputmode="decimal" wire:model="amount" />
                        <x-ui.textarea name="notes" label="Como foi conferido" rows="2" wire:model="notes" />
                        <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Confirmar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                    </form>
                </td></tr>
            @elseif ($form === 'reject:'.$p->id || $form === 'refund:'.$p->id)
                @php $isRefund = $form === 'refund:'.$p->id; @endphp
                <tr wire:key="payment-form-{{ $p->id }}"><td colspan="9" class="bg-surface px-4 py-4">
                    <form wire:submit="{{ $isRefund ? 'refund' : 'reject' }}({{ $p->id }})" class="max-w-xl space-y-3">
                        @if ($isRefund) <p class="text-sm text-muted">O estorno desfaz o pagamento inteiro: o saldo da dívida volta a ficar em aberto.</p> @endif
                        <x-ui.textarea name="notes" label="Motivo" rows="2" wire:model="notes" />
                        <div class="flex gap-2"><x-ui.button variant="danger">{{ $isRefund ? 'Estornar' : 'Recusar' }}</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                    </form>
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
    {{ $payments->links() }}
</div>
