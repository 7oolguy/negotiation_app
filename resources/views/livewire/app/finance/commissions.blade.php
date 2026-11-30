@php
    use App\Support\Money;
    use App\Models\CommissionDispute;
    use App\Models\CommissionEntry;
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    <div class="flex flex-wrap items-end gap-3" data-tour="comm.filters">
        <div class="w-full sm:w-64"><x-ui.select name="schoolId" label="Escola" :options="$schools" placeholder="Todas" wire:model.live="schoolId" /></div>
        <div class="w-full sm:w-48"><x-ui.select name="disputed" label="Contestadas" :options="['1' => 'Sim', '0' => 'Não']" placeholder="Todas" wire:model.live="disputed" /></div>
    </div>

    <x-ui.table data-tour="comm.table" :empty="$entries->isEmpty() ? 'Nenhum lançamento encontrado.' : null">
        <x-slot:head>
            <tr><x-ui.th>Lançado em</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th>Dívida</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th align="right">Base</x-ui.th><x-ui.th align="right">Taxa</x-ui.th><x-ui.th align="right">Valor</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($entries as $e)
            @php
                $open = $e->disputes->firstWhere('status', CommissionDispute::STATUS_OPEN);
                $reversal = $e->type === CommissionEntry::TYPE_REVERSAL;
            @endphp
            <tr wire:key="entry-{{ $e->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $e->created_at->format('d/m/Y H:i') }}</x-ui.td>
                <x-ui.td>{{ $e->school?->name }}</x-ui.td>
                <x-ui.td><a class="hover:underline" href="{{ route('app.debts.show', $e->debt_id) }}">#{{ $e->debt_id }} · {{ $e->debt?->student?->name }}</a></x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="$reversal ? 'danger' : 'success'">{{ $reversal ? 'Estorno' : 'Comissão' }}</x-ui.badge>
                    @if ($e->reason) <p class="mt-1 text-xs text-muted">{{ $e->reason }}</p> @endif
                </x-ui.td>
                <x-ui.td align="right">{{ Money::brl($e->base_cents) }}</x-ui.td>
                <x-ui.td align="right">{{ Money::bps($e->rate_bps) }}</x-ui.td>
                <x-ui.td align="right" class="font-semibold">{{ Money::brl($e->amount_cents) }}</x-ui.td>
                <x-ui.td>
                    @if ($open)
                        <x-ui.badge tone="warning">Contestada (retida)</x-ui.badge>
                    @elseif ($e->invoiceLine)
                        <x-ui.badge>Faturada · {{ $e->invoiceLine->invoice->period_start->format('m/Y') }}</x-ui.badge>
                    @else
                        <x-ui.badge tone="success">A faturar</x-ui.badge>
                    @endif
                </x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap" data-tour="comm.actions">
                    @if ($open)
                        <x-ui.button variant="ghost" type="button" wire:click="show('uphold:{{ $e->id }}')">Manter comissão</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('cancel:{{ $e->id }}')">Cancelar comissão</x-ui.button>
                    @elseif (! $reversal)
                        <x-ui.button variant="ghost" type="button" wire:click="show('dispute:{{ $e->id }}')">Contestar</x-ui.button>
                    @endif
                </x-ui.td>
            </tr>
            @if ($form && str_ends_with($form, ':'.$e->id))
                @php [$action] = explode(':', $form); @endphp
                <tr wire:key="entry-form-{{ $e->id }}"><td colspan="9" class="bg-surface px-4 py-4">
                    @if ($action === 'dispute')
                        <form wire:submit="dispute({{ $e->id }})" class="max-w-xl space-y-3">
                            <p class="text-sm text-muted">A comissão fica fora das faturas até a contestação ser resolvida.</p>
                            <x-ui.textarea name="notes" label="Motivo" rows="2" wire:model="notes" />
                            <div class="flex gap-2"><x-ui.button>Contestar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                        </form>
                    @elseif (in_array($action, ['uphold', 'cancel'], true) && $open)
                        <form wire:submit="resolve({{ $e->id }}, {{ $action === 'uphold' ? 'true' : 'false' }})" class="max-w-xl space-y-3">
                            <p class="text-sm text-muted">
                                Contestação: {{ $open->reason }}
                                @if ($action === 'cancel') · Cancelar gera um estorno; se já faturada, vira crédito na próxima fatura. @endif
                            </p>
                            <x-ui.textarea name="notes" label="Resolução" rows="2" wire:model="notes" />
                            <div class="flex gap-2">
                                <x-ui.button :variant="$action === 'cancel' ? 'danger' : 'primary'">{{ $action === 'uphold' ? 'Manter comissão' : 'Cancelar comissão' }}</x-ui.button>
                                <x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Voltar</x-ui.button>
                            </div>
                        </form>
                    @endif
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
    {{ $entries->links() }}
</div>
