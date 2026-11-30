@php
    use App\Support\Money;
    use App\Livewire\App\Finance\ExternalPayments;
    use App\Models\ExternalPaymentReport;
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-56" data-tour="ext.status-filter"><x-ui.select name="status" label="Status" :options="ExternalPayments::STATUSES" placeholder="Todos" wire:model.live="status" /></div>
    </div>

    <x-ui.table data-tour="ext.table" :empty="$reports->isEmpty() ? 'Nenhum pagamento direto encontrado.' : null">
        <x-slot:head>
            <tr><x-ui.th>Informado em</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th>Dívida</x-ui.th><x-ui.th align="right">Valor informado</x-ui.th><x-ui.th>Pago em</x-ui.th><x-ui.th>Forma</x-ui.th><x-ui.th>Status</x-ui.th><x-ui.th align="right">Valor verificado</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($reports as $r)
            <tr wire:key="report-{{ $r->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $r->created_at->format('d/m/Y H:i') }}</x-ui.td>
                <x-ui.td>{{ $r->debt?->school?->name }}</x-ui.td>
                <x-ui.td><a class="hover:underline" href="{{ route('app.debts.show', $r->debt_id) }}">#{{ $r->debt_id }} · {{ $r->debt?->student?->name }}</a></x-ui.td>
                <x-ui.td align="right">{{ Money::brl($r->reported_amount_cents) }}</x-ui.td>
                <x-ui.td class="whitespace-nowrap">{{ $r->paid_on?->format('d/m/Y') }}</x-ui.td>
                <x-ui.td>{{ $r->payment_method ?: '—' }}</x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="match ($r->status) { ExternalPaymentReport::STATUS_VERIFIED => 'success', ExternalPaymentReport::STATUS_REJECTED => 'danger', default => 'warning' }">
                        {{ ExternalPayments::STATUSES[$r->status] ?? $r->status }}
                    </x-ui.badge>
                    @if ($r->review_notes) <p class="mt-1 text-xs text-muted">{{ $r->review_notes }}</p> @endif
                </x-ui.td>
                <x-ui.td align="right">{{ Money::brl($r->verified_amount_cents) }}</x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap">
                    @if (filled($r->evidence_path))
                        <a data-tour="ext.evidence" class="text-sm text-muted hover:text-foreground" href="{{ route('external-payments.evidence', $r) }}" target="_blank">Comprovante</a>
                    @endif
                    @if ($r->status === ExternalPaymentReport::STATUS_PENDING)
                        <span data-tour="ext.verify" class="inline-flex gap-1">
                        <x-ui.button variant="ghost" type="button" wire:click="show('verify:{{ $r->id }}')">Verificar</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('reject:{{ $r->id }}')">Reprovar</x-ui.button>
                        </span>
                    @endif
                </x-ui.td>
            </tr>
            @if ($form === 'verify:'.$r->id)
                <tr wire:key="report-form-{{ $r->id }}"><td colspan="9" class="bg-surface px-4 py-4">
                    <form wire:submit="verify({{ $r->id }})" class="max-w-xl space-y-3">
                        <p class="text-sm text-muted">Confirme somente após conferir o crédito no extrato da escola.</p>
                        <x-ui.input name="amount" label="Valor conferido (R$)" inputmode="decimal" wire:model="amount" />
                        <x-ui.textarea name="notes" label="Como foi conferido" rows="2" wire:model="notes" />
                        <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Verificar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                    </form>
                </td></tr>
            @elseif ($form === 'reject:'.$r->id)
                <tr wire:key="report-form-{{ $r->id }}"><td colspan="9" class="bg-surface px-4 py-4">
                    <form wire:submit="reject({{ $r->id }})" class="max-w-xl space-y-3">
                        <x-ui.textarea name="notes" label="Motivo" rows="2" wire:model="notes" />
                        <div class="flex gap-2"><x-ui.button variant="danger">Reprovar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                    </form>
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
    {{ $reports->links() }}
</div>
