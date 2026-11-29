@php
    use App\Filament\Support\Money;
    use App\Models\PaymentCharge;
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($issuing)
        <x-ui.card class="max-w-2xl">
            <form wire:submit="issue" class="space-y-4">
                <h2 class="font-semibold">Gerar cobrança</h2>
                @if (! $this->accountOptions())
                    <x-ui.alert tone="warning">A escola desta dívida não tem conta recebedora verificada.</x-ui.alert>
                @endif
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.select name="accountId" label="Conta recebedora" :options="$this->accountOptions()" wire:model="accountId" />
                    <x-ui.select name="method" label="Meio" :options="[PaymentCharge::METHOD_PIX => 'Pix', PaymentCharge::METHOD_BOLETO => 'Boleto']" wire:model="method" />
                </div>
                @if ($installmentOptions)
                    <x-ui.select name="installmentId" label="Parcela do acordo" :options="$installmentOptions" placeholder="Saldo da dívida (sem parcela específica)" wire:model.live="installmentId" />
                @endif
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-ui.input name="amount" label="Valor (R$)" inputmode="decimal" wire:model="amount" />
                    <x-ui.input name="dueDate" type="date" label="Vencimento" :min="today()->toDateString()" wire:model="dueDate" />
                </div>
                <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Emitir</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('issuing', false)">Cancelar</x-ui.button></div>
            </form>
        </x-ui.card>
    @else
        <x-ui.button type="button" wire:click="startIssue">Gerar cobrança</x-ui.button>
    @endif

    <x-ui.table :empty="$charges->isEmpty() ? 'Nenhuma cobrança emitida.' : null">
        <x-slot:head>
            <tr><x-ui.th>Emitida</x-ui.th><x-ui.th>Meio</x-ui.th><x-ui.th>Vencimento</x-ui.th><x-ui.th align="right">Valor desta dívida</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($charges as $charge)
            <tr wire:key="charge-{{ $charge->id }}">
                <x-ui.td>{{ $charge->created_at->format('d/m/Y') }}</x-ui.td>
                <x-ui.td>{{ strtoupper($charge->method) }}</x-ui.td>
                <x-ui.td>{{ $charge->due_date->format('d/m/Y') }}</x-ui.td>
                <x-ui.td align="right">{{ Money::brl((int) $charge->pivot->amount_cents) }}</x-ui.td>
                <x-ui.td><x-ui.badge :tone="match ($charge->status) { PaymentCharge::STATUS_PAID => 'success', PaymentCharge::STATUS_PARTIALLY_PAID, PaymentCharge::STATUS_CREATED => 'warning', default => 'danger' }">{{ PaymentCharge::STATUSES[$charge->status] ?? $charge->status }}</x-ui.badge></x-ui.td>
                <x-ui.td align="right">
                    {{-- Bearer link: send only to the financial guardian. --}}
                    <div x-data="{ copied: false }" class="inline-flex">
                        <x-ui.button variant="ghost" type="button" x-on:click="navigator.clipboard.writeText('{{ route('payer.charge', $charge->public_token) }}'); copied = true; setTimeout(() => copied = false, 2000)">
                            <span x-text="copied ? 'Copiado' : 'Copiar link do pagador'"></span>
                        </x-ui.button>
                    </div>
                </x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>
</div>
