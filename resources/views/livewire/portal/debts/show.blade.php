@php
    use App\Support\Money;
    use App\Models\Agreement;
    use App\Models\CollectionAction;
    use App\Models\Debt;
    use App\Models\PaymentTransaction;
    use App\Support\DebtPresenter;
    use App\Livewire\Portal\Debts\Show;

    $closed = in_array($debt->status, [Debt::STATUS_SETTLED, Debt::STATUS_WRITTEN_OFF], true);
@endphp

<div class="space-y-8">
    <a href="{{ route('portal.debts.index') }}" class="text-sm text-muted hover:text-foreground">← Dívidas</a>

    @if (session('status'))
        <x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>
    @endif

    <x-ui.card data-tour="pdebt.summary">
        <dl class="grid gap-4 sm:grid-cols-4">
            <div><dt class="text-sm text-muted">Responsável financeiro</dt><dd class="font-medium">{{ $debt->guardian?->name }}</dd></div>
            <div><dt class="text-sm text-muted">Escola</dt><dd class="font-medium">{{ $debt->school?->name }}</dd></div>
            <div><dt class="text-sm text-muted">Referência</dt><dd class="font-medium">{{ $debt->external_reference ?? '—' }}</dd></div>
            <div>
                <dt class="text-sm text-muted">Situação</dt>
                <dd><x-ui.badge :tone="DebtPresenter::statusTone($debt->status)">{{ DebtPresenter::statusLabel($debt->status) }}</x-ui.badge></dd>
                @if ($hold = DebtPresenter::holdLabel($debt))
                    <dd class="mt-1 text-xs text-warning">{{ $hold }}</dd>
                @endif
            </div>
            <div><dt class="text-sm text-muted">Valor original</dt><dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($debt->totalAmountCents()) }}</dd></div>
            <div><dt class="text-sm text-muted">Recebido (confirmado)</dt><dd class="font-heading text-lg font-bold tabular-nums text-success">{{ Money::brl((int) $debt->paymentAllocations->sum('amount_cents')) }}</dd></div>
            <div><dt class="text-sm text-muted">Saldo original em aberto</dt><dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($closed ? 0 : $debt->remainingCents()) }}</dd></div>
        </dl>
    </x-ui.card>

    <x-ui.section data-tour="pdebt.report" title="Pagamento recebido pela escola" description="Use quando o responsável pagou diretamente à escola. O escritório confere antes de dar baixa.">
        @foreach ($pendingReports as $report)
            <x-ui.alert>Informado em {{ $report->created_at->format('d/m/Y') }}: {{ Money::brl($report->reported_amount_cents) }} pago em {{ $report->paid_on->format('d/m/Y') }}, aguardando conferência.</x-ui.alert>
        @endforeach

        @if (! $reporting)
            <x-ui.button variant="secondary" type="button" wire:click="$set('reporting', true)">Informar pagamento recebido</x-ui.button>
        @else
            <x-ui.card class="max-w-xl">
                <form wire:submit="report" class="space-y-4">
                    <x-ui.input name="amount" label="Valor pago (R$)" placeholder="1.250,00" inputmode="decimal" wire:model="amount" required />
                    <x-ui.input name="paidOn" type="date" label="Data do pagamento" :max="today()->toDateString()" wire:model="paidOn" required />
                    <x-ui.select name="method" label="Forma" :options="Show::METHODS" placeholder="Não informar" wire:model="method" />
                    <div class="space-y-1.5">
                        <label for="evidence" class="block text-sm font-medium">Comprovante (PDF ou imagem, até 5 MB)</label>
                        <input id="evidence" type="file" wire:model="evidence" accept=".pdf,.jpg,.jpeg,.png,.webp" class="block w-full text-sm text-muted file:mr-3 file:rounded-bt file:border file:border-border file:bg-background file:px-3 file:py-1.5 file:text-foreground">
                        <div wire:loading wire:target="evidence" class="text-sm text-muted">Enviando arquivo…</div>
                        @error('evidence') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex gap-2">
                        <x-ui.button wire:loading.attr="disabled">Enviar para conferência</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="$set('reporting', false)">Cancelar</x-ui.button>
                    </div>
                </form>
            </x-ui.card>
        @endif
    </x-ui.section>

    <x-ui.section data-tour="pdebt.agreements" title="Acordos">
        <x-ui.table :empty="$debt->agreements->isEmpty() ? 'Nenhuma negociação registrada.' : null">
            <x-slot:head>
                <tr><x-ui.th>Data</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th align="right">Valor negociado</x-ui.th>
                    <x-ui.th>Plano</x-ui.th><x-ui.th align="right">Pago</x-ui.th></tr>
            </x-slot:head>
            @foreach ($debt->agreements->sortByDesc('created_at') as $agreement)
                <tr>
                    <x-ui.td>{{ $agreement->created_at->format('d/m/Y') }}</x-ui.td>
                    <x-ui.td>{{ Agreement::KINDS[$agreement->kind] ?? $agreement->kind }}</x-ui.td>
                    <x-ui.td><x-ui.badge>{{ Agreement::STATUSES[$agreement->status] ?? $agreement->status }}</x-ui.badge></x-ui.td>
                    <x-ui.td align="right">{{ Money::brl($agreement->negotiated_total_cents) }}</x-ui.td>
                    <x-ui.td>{{ ($agreement->entry_amount_cents > 0 ? 'Entrada '.Money::brl($agreement->entry_amount_cents).' + ' : '').$agreement->installments_count.'x' }}</x-ui.td>
                    <x-ui.td align="right">{{ Money::brl((int) $agreement->installments->sum('paid_cents')) }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>

    <x-ui.section data-tour="pdebt.payments" title="Pagamentos confirmados">
        <x-ui.table :empty="$debt->paymentAllocations->isEmpty() ? 'Nenhum pagamento confirmado.' : null">
            <x-slot:head>
                <tr><x-ui.th>Data</x-ui.th><x-ui.th>Recebido por</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th align="right">Valor</x-ui.th></tr>
            </x-slot:head>
            @foreach ($debt->paymentAllocations->sortByDesc('id') as $allocation)
                <tr>
                    <x-ui.td>{{ $allocation->transaction->paid_at->format('d/m/Y') }}</x-ui.td>
                    <x-ui.td>{{ $allocation->transaction->source === PaymentTransaction::SOURCE_EXTERNAL ? 'Direto à escola' : config('app.name') }}</x-ui.td>
                    <x-ui.td>{{ $allocation->transaction->type === PaymentTransaction::TYPE_REFUND ? 'Estorno' : 'Pagamento' }}</x-ui.td>
                    <x-ui.td align="right">{{ Money::brl($allocation->amount_cents) }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>

    {{-- publicCollectionActions excludes internal notes at the query level. --}}
    <x-ui.section data-tour="pdebt.history" title="Histórico de cobrança" description="Somente eventos compartilhados com a escola.">
        <x-ui.table :empty="$debt->publicCollectionActions->isEmpty() ? 'Nenhum contato registrado.' : null">
            <x-slot:head>
                <tr><x-ui.th>Data</x-ui.th><x-ui.th>Canal</x-ui.th><x-ui.th>Resultado</x-ui.th><x-ui.th>Observação</x-ui.th></tr>
            </x-slot:head>
            @foreach ($debt->publicCollectionActions->sortByDesc('acted_at') as $action)
                <tr>
                    <x-ui.td class="whitespace-nowrap">{{ $action->acted_at->format('d/m/Y H:i') }}</x-ui.td>
                    <x-ui.td>{{ CollectionAction::CHANNELS[$action->channel] ?? $action->channel }}</x-ui.td>
                    <x-ui.td>{{ CollectionAction::OUTCOMES[$action->outcome] ?? $action->outcome }}</x-ui.td>
                    <x-ui.td>{{ $action->notes ?? '—' }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>
</div>
