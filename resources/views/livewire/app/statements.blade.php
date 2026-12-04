@php use App\Support\Money; @endphp

<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="flex flex-wrap gap-3">
            <div class="w-full sm:w-64"><x-ui.select name="schoolId" label="Escola" :options="$this->schoolOptions()" wire:model.live="schoolId" /></div>
            <div class="w-40"><x-ui.select name="month" label="Competência" :options="$this->monthOptions()" wire:model.live="month" /></div>
        </div>
        @if ($statement)
            <div class="flex flex-wrap gap-2">
                <x-ui.button variant="secondary" :href="route('school-statements.csv', ['school' => $schoolId, 'month' => $exportMonth])">Exportar CSV</x-ui.button>
                <x-ui.button variant="secondary" :href="route('school-statements.pdf', ['school' => $schoolId, 'month' => $exportMonth])">Exportar PDF</x-ui.button>
                @if ($canClose && ! $statement['statement'])
                    <x-ui.button type="button" wire:click="close" wire:confirm="Fechar o mês? Os valores ficam congelados e não podem ser alterados." :disabled="! $statement['fee_complete'] || ! $isPastMonth">Fechar mês</x-ui.button>
                @endif
            </div>
        @endif
    </div>

    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if (! $statement)
        <x-ui.alert tone="warning">Selecione uma escola e uma competência válidas.</x-ui.alert>
    @else
        @if (! $statement['statement'] && ! $isPastMonth)
            <p class="text-sm text-muted">Mês em andamento: pode ser fechado a partir do mês que vem.</p>
        @endif

        @include('partials.statement', ['s' => $statement])

        <x-ui.section title="Despesas autorizadas" description="Custos pagos pelo escritório em nome da escola (custas, cartório, correio), reembolsados nesta prestação de contas.">
            <x-ui.table :empty="$statement['expenses']->isEmpty() ? 'Nenhuma despesa neste mês.' : null">
                <x-slot:head><tr><x-ui.th>Data</x-ui.th><x-ui.th>Despesa</x-ui.th><x-ui.th>Caso</x-ui.th><x-ui.th>Autorização</x-ui.th><x-ui.th align="right">Valor</x-ui.th><x-ui.th></x-ui.th></tr></x-slot:head>
                @foreach ($statement['expenses'] as $e)
                    <tr wire:key="expense-{{ $e->id }}">
                        <x-ui.td class="whitespace-nowrap">{{ $e->incurred_on->format('d/m/Y') }}</x-ui.td>
                        <x-ui.td>{{ $e->description }}</x-ui.td>
                        <x-ui.td>@if ($e->debt_id)<a class="hover:underline" href="{{ route('app.debts.show', $e->debt_id) }}">{{ $e->debt?->external_reference ?? '#'.$e->debt_id }}</a>@else — @endif</x-ui.td>
                        <x-ui.td>{{ $e->authorization }}</x-ui.td>
                        <x-ui.td align="right" class="tabular-nums">{{ Money::brl($e->amount_cents) }}</x-ui.td>
                        <x-ui.td align="right">
                            @unless ($statement['statement'])
                                <x-ui.button variant="ghost" type="button" wire:click="removeExpense({{ $e->id }})" wire:confirm="Remover esta despesa?">Remover</x-ui.button>
                            @endunless
                        </x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>

            @unless ($statement['statement'])
                @if ($form === 'expense')
                    <x-ui.card class="max-w-2xl">
                        <form wire:submit="addExpense" class="space-y-4">
                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-ui.input name="description" label="Despesa" placeholder="Custas iniciais" wire:model="description" />
                                <x-ui.input name="amount" label="Valor (R$)" placeholder="350,00" inputmode="decimal" wire:model="amount" />
                                <x-ui.input name="incurredOn" type="date" label="Data" :max="today()->toDateString()" wire:model="incurredOn" />
                                <x-ui.input name="caseReference" label="Referência do caso (opcional)" placeholder="DEMO-009" wire:model="caseReference" />
                            </div>
                            <x-ui.textarea name="authorization" label="Quem autorizou e como" rows="2" placeholder="Cláusula 5 do contrato; e-mail da escola de 02/12" wire:model="authorization" />
                            <div class="space-y-1.5">
                                <label for="evidence" class="block text-sm font-medium">Comprovante (PDF ou imagem, até 5 MB)</label>
                                <input id="evidence" type="file" wire:model="evidence" accept=".pdf,.jpg,.jpeg,.png,.webp" class="block w-full text-sm text-muted file:mr-3 file:rounded-bt file:border file:border-border file:bg-background file:px-3 file:py-1.5 file:text-foreground">
                                @error('evidence') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Registrar despesa</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                        </form>
                    </x-ui.card>
                @else
                    <x-ui.button variant="secondary" type="button" wire:click="show('expense')">Registrar despesa</x-ui.button>
                @endif
            @endunless
        </x-ui.section>
    @endif
</div>
