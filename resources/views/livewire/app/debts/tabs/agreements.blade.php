@php
    use App\Support\Money;
    use App\Models\Agreement;
    use App\Models\AgreementInstallment;

    $pct = fn (?int $bps): string => $bps === null ? 'não configurado' : number_format($bps / 100, 2, ',', '.').'%';
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($form === 'propose')
        <x-ui.card class="max-w-2xl">
            <form wire:submit="propose" class="space-y-4">
                <h2 class="font-semibold">Nova promessa ou acordo</h2>
                <p class="text-sm text-muted">
                    Valor original {{ Money::brl($debt->totalAmountCents()) }}. Limites do contrato: desconto máx. {{ $pct($limits['max_discount_bps']) }},
                    parcelas máx. {{ $limits['max_installments'] ?? 'não configurado' }}, entrada mín. {{ $pct($limits['min_entry_bps']) }}.
                    Fora dos limites vai para aprovação do gestor.
                </p>
                <x-ui.select name="kind" label="Tipo" :options="Agreement::KINDS" wire:model.live="kind" />
                <div class="grid gap-4 sm:grid-cols-3">
                    <x-ui.input name="discount" label="Desconto (R$)" inputmode="decimal" wire:model="discount" />
                    @if ($kind === Agreement::KIND_AGREEMENT)
                        <x-ui.input name="entry" label="Entrada (R$)" inputmode="decimal" wire:model="entry" />
                        <x-ui.input name="installments" type="number" min="0" max="360" label="Parcelas (além da entrada)" wire:model="installments" />
                    @endif
                </div>
                <x-ui.input name="firstDueDate" type="date" :label="$kind === Agreement::KIND_PROMISE ? 'Data prometida' : 'Primeiro vencimento'" :min="today()->toDateString()" wire:model="firstDueDate" />
                <x-ui.textarea name="notes" label="Observações internas (nunca exibidas para a escola)" rows="2" wire:model="notes" />
                <div class="flex gap-2"><x-ui.button>Registrar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
        </x-ui.card>
    @else
        <x-ui.button type="button" wire:click="show('propose')">Nova negociação</x-ui.button>
    @endif

    <x-ui.table :empty="$agreements->isEmpty() ? 'Nenhuma negociação.' : null">
        <x-slot:head>
            <tr><x-ui.th>Criado</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th align="right">Negociado</x-ui.th><x-ui.th>Plano</x-ui.th><x-ui.th>Por</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($agreements as $a)
            <tr wire:key="agreement-{{ $a->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $a->created_at->format('d/m/Y') }}</x-ui.td>
                <x-ui.td>{{ Agreement::KINDS[$a->kind] ?? $a->kind }}</x-ui.td>
                <x-ui.td class="min-w-56">
                    <x-ui.badge :tone="match ($a->status) { Agreement::STATUS_SIGNED, Agreement::STATUS_COMPLETED => 'success', Agreement::STATUS_PENDING_APPROVAL => 'warning', Agreement::STATUS_BROKEN, Agreement::STATUS_REJECTED => 'danger', default => 'neutral' }">
                        {{ Agreement::STATUSES[$a->status] ?? $a->status }}
                    </x-ui.badge>
                    @if ($a->requires_approval && $a->approval_reasons) <p class="mt-1 text-xs text-muted">{{ implode(' ', $a->approval_reasons) }}</p> @endif
                </x-ui.td>
                <x-ui.td align="right">{{ Money::brl($a->negotiated_total_cents) }}
                    @if ($a->discount_cents > 0) <p class="text-xs text-muted">desconto {{ Money::brl($a->discount_cents) }}</p> @endif</x-ui.td>
                <x-ui.td class="whitespace-nowrap">{{ ($a->entry_amount_cents > 0 ? 'Entrada '.Money::brl($a->entry_amount_cents).' + ' : '').$a->installments_count.'x' }}
                    @if ($a->installments->isNotEmpty())
                        <button type="button" class="block text-xs text-muted underline" wire:click="$set('expanded', {{ $expanded === $a->id ? 'null' : $a->id }})">{{ $expanded === $a->id ? 'Ocultar parcelas' : 'Ver parcelas' }}</button>
                    @endif
                </x-ui.td>
                <x-ui.td>{{ $a->creator?->name }} @if ($a->approver) <p class="text-xs text-muted">decisão: {{ $a->approver->name }}</p> @endif</x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap">
                    @if ($a->status === Agreement::STATUS_PENDING_APPROVAL && $this->isApprover())
                        <x-ui.button variant="ghost" type="button" wire:click="show('approve:{{ $a->id }}')">Aprovar</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('reject:{{ $a->id }}')">Reprovar</x-ui.button>
                    @endif
                    @if ($a->kind === Agreement::KIND_AGREEMENT && $a->status === Agreement::STATUS_APPROVED)
                        <x-ui.button variant="ghost" type="button" wire:click="show('sign:{{ $a->id }}')">Registrar assinatura</x-ui.button>
                    @endif
                    @if ($a->acceptance_evidence_path)
                        <a class="text-sm text-muted hover:text-foreground" href="{{ route('agreements.evidence', $a) }}" target="_blank">Evidência</a>
                    @endif
                    @if (in_array($a->status, [Agreement::STATUS_APPROVED, Agreement::STATUS_SIGNED], true))
                        <x-ui.button variant="ghost" type="button" wire:click="show('broken:{{ $a->id }}')">Quebrado</x-ui.button>
                    @endif
                    @if ($a->isOpen())
                        <x-ui.button variant="ghost" type="button" wire:click="show('cancel:{{ $a->id }}')">Cancelar</x-ui.button>
                    @endif
                </x-ui.td>
            </tr>
            @if ($expanded === $a->id)
                <tr wire:key="installments-{{ $a->id }}"><td colspan="7" class="bg-surface px-4 py-3 text-sm">
                    @foreach ($a->installments as $i)
                        <p>{{ $i->isEntry() ? 'Entrada' : "Parcela {$i->installment_number}" }} · venc. {{ $i->due_date->format('d/m/Y') }} · {{ Money::brl($i->amount_cents) }} · pago {{ Money::brl($i->paid_cents) }} · {{ AgreementInstallment::STATUSES[$i->status] ?? $i->status }}</p>
                    @endforeach
                </td></tr>
            @endif
            @if ($form && str_ends_with($form, ':'.$a->id))
                <tr wire:key="form-{{ $a->id }}"><td colspan="7" class="bg-surface px-4 py-4">
                    @if (str_starts_with($form, 'sign:'))
                        <form wire:submit="sign({{ $a->id }})" class="max-w-xl space-y-3">
                            <p class="text-sm text-muted">A assinatura formaliza o acordo, mas não quita a dívida: a baixa só ocorre após a confirmação dos pagamentos.</p>
                            <x-ui.select name="acceptanceChannel" label="Canal do aceite" :options="Agreement::ACCEPTANCE_CHANNELS" placeholder="Selecione" wire:model="acceptanceChannel" />
                            <x-ui.input name="acceptedAt" type="datetime-local" label="Data/hora do aceite" wire:model="acceptedAt" />
                            <div class="space-y-1.5">
                                <label class="block text-sm font-medium" for="acceptanceEvidence">Evidência do aceite (obrigatória)</label>
                                <input id="acceptanceEvidence" type="file" wire:model="acceptanceEvidence" class="block w-full text-sm text-muted file:mr-3 file:rounded-bt file:border file:border-border file:bg-background file:px-3 file:py-1.5 file:text-foreground">
                                @error('acceptanceEvidence') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex gap-2"><x-ui.button>Registrar assinatura</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                        </form>
                    @elseif (str_starts_with($form, 'approve:') || str_starts_with($form, 'reject:'))
                        <form wire:submit="decide({{ $a->id }})" class="max-w-xl space-y-3">
                            <x-ui.textarea name="reason" :label="str_starts_with($form, 'approve:') ? 'Observações da aprovação' : 'Motivo da reprovação'" rows="2" wire:model="reason" />
                            <div class="flex gap-2"><x-ui.button :variant="str_starts_with($form, 'reject:') ? 'danger' : 'primary'">{{ str_starts_with($form, 'approve:') ? 'Aprovar' : 'Reprovar' }}</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                        </form>
                    @else
                        <form wire:submit="close({{ $a->id }})" class="max-w-xl space-y-3">
                            <x-ui.textarea name="reason" :label="str_starts_with($form, 'broken:') ? 'Motivo da quebra' : 'Motivo do cancelamento'" rows="2" wire:model="reason" />
                            <div class="flex gap-2"><x-ui.button variant="danger">Confirmar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                        </form>
                    @endif
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
</div>
