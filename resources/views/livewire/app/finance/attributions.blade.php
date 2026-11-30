@php
    use App\Support\Money;
    use App\Models\AttributionDecision;
    use App\Models\CollectionAction;
    use App\Models\PaymentTransaction;
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-56" data-tour="attr.status-filter"><x-ui.select name="status" label="Status" :options="AttributionDecision::STATUSES" placeholder="Todos" wire:model.live="status" /></div>
    </div>

    <x-ui.table data-tour="attr.table" :empty="$decisions->isEmpty() ? 'Nenhuma atribuição encontrada.' : null">
        <x-slot:head>
            <tr><x-ui.th>Pago em</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th>Dívida</x-ui.th><x-ui.th>Origem</x-ui.th><x-ui.th align="right">Valor líquido</x-ui.th><x-ui.th>Status</x-ui.th><x-ui.th align="right">Base da comissão</x-ui.th><x-ui.th>Decidido por</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($decisions as $d)
            @php $external = $d->allocation->transaction->source === PaymentTransaction::SOURCE_EXTERNAL; @endphp
            <tr wire:key="decision-{{ $d->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $d->allocation->transaction->paid_at?->format('d/m/Y H:i') }}</x-ui.td>
                <x-ui.td>{{ $d->debt?->school?->name }}</x-ui.td>
                <x-ui.td><a class="hover:underline" href="{{ route('app.debts.show', $d->debt_id) }}">#{{ $d->debt_id }} · {{ $d->debt?->student?->name }}</a></x-ui.td>
                <x-ui.td><x-ui.badge :tone="$external ? 'warning' : 'neutral'">{{ $external ? 'Pago direto à escola' : config('app.name') }}</x-ui.badge></x-ui.td>
                <x-ui.td align="right">{{ Money::brl($net($d)) }}</x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="match ($d->status) { AttributionDecision::STATUS_ATTRIBUTED => 'success', AttributionDecision::STATUS_NOT_ATTRIBUTED => 'neutral', default => 'warning' }">
                        {{ AttributionDecision::STATUSES[$d->status] ?? $d->status }}
                    </x-ui.badge>
                    @if ($d->reason) <p class="mt-1 text-xs text-muted">{{ $d->reason }}</p> @endif
                </x-ui.td>
                <x-ui.td align="right">{{ $d->eligible_cents === null ? '—' : Money::brl($d->eligible_cents) }}</x-ui.td>
                <x-ui.td>{{ $d->decider?->name ?? '—' }}</x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap">
                    @if ($d->status === AttributionDecision::STATUS_PENDING)
                        <span data-tour="attr.decide" class="inline-flex gap-1">
                        <x-ui.button variant="ghost" type="button" wire:click="show('attribute:{{ $d->id }}')">Atribuir</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('reject:{{ $d->id }}')">Não atribuir</x-ui.button>
                        </span>
                    @endif
                </x-ui.td>
            </tr>
            @if ($form === 'attribute:'.$d->id)
                <tr wire:key="decision-form-{{ $d->id }}"><td colspan="9" class="bg-surface px-4 py-4">
                    <form wire:submit="attribute({{ $d->id }})" class="max-w-2xl space-y-4">
                        <h2 class="font-semibold">Atribuir recuperação à cobrança</h2>
                        <p class="text-sm text-muted">
                            Pago em {{ $d->allocation->transaction->paid_at?->format('d/m/Y H:i') }} · valor líquido {{ Money::brl($net($d)) }} ·
                            {{ $external ? 'pagamento direto à escola: exige análise criteriosa' : 'pago pela plataforma' }}
                        </p>
                        <fieldset class="space-y-2">
                            <legend class="text-sm font-medium">Ações de cobrança que embasam a atribuição</legend>
                            <p class="text-sm text-muted">Somente ações desta dívida registradas antes do pagamento.</p>
                            @forelse ($evidence as $a)
                                <label class="flex items-start gap-2 text-sm" wire:key="evidence-{{ $a->id }}">
                                    <input type="checkbox" value="{{ $a->id }}" wire:model="actionIds" class="mt-0.5 rounded border-border">
                                    <span>{{ $a->acted_at->format('d/m/Y H:i') }} · {{ CollectionAction::CHANNELS[$a->channel] ?? $a->channel }} · {{ CollectionAction::OUTCOMES[$a->outcome] ?? $a->outcome }}{{ $a->is_internal ? ' (nota interna)' : '' }}</span>
                                </label>
                            @empty
                                <p class="text-sm text-warning">Nenhuma ação de cobrança registrada antes do pagamento.</p>
                            @endforelse
                            @error('actionIds') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        </fieldset>
                        <x-ui.input name="eligible" label="Base da comissão (R$)" inputmode="decimal" wire:model="eligible"
                            hint="Componentes elegíveis são definidos por contrato; ajuste se parte do valor não for comissionável." />
                        <x-ui.textarea name="reason" label="Justificativa" rows="2" wire:model="reason" />
                        <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Atribuir</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                    </form>
                </td></tr>
            @elseif ($form === 'reject:'.$d->id)
                <tr wire:key="decision-form-{{ $d->id }}"><td colspan="9" class="bg-surface px-4 py-4">
                    <form wire:submit="notAttribute({{ $d->id }})" class="max-w-xl space-y-3">
                        <x-ui.textarea name="reason" label="Justificativa" rows="2" wire:model="reason" />
                        <div class="flex gap-2"><x-ui.button variant="secondary">Não atribuir</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                    </form>
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
    {{ $decisions->links() }}
</div>
