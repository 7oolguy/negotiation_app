@php use App\Support\Money; @endphp

<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="flex flex-wrap gap-3">
            @if (count($this->schoolOptions()) > 1)
                <div class="w-full sm:w-64">
                    <x-ui.select name="schoolId" label="Escola" :options="$this->schoolOptions()" wire:model.live="schoolId" />
                </div>
            @endif
            <div class="w-40">
                <x-ui.select name="month" label="Competência" :options="$this->monthOptions()" wire:model.live="month" />
            </div>
        </div>
        @if ($statement)
            <div class="flex gap-2">
                <x-ui.button variant="secondary" :href="route('school-statements.csv', ['school' => $schoolId, 'month' => $exportMonth])">Exportar CSV</x-ui.button>
                <x-ui.button variant="secondary" :href="route('school-statements.pdf', ['school' => $schoolId, 'month' => $exportMonth])">Exportar PDF</x-ui.button>
            </div>
        @endif
    </div>

    @if (! $statement)
        <x-ui.alert tone="warning">Selecione uma escola e uma competência válidas.</x-ui.alert>
    @else
        @include('partials.statement', ['s' => $statement])

        @if ($statement['expenses']->isNotEmpty())
            <x-ui.section title="Despesas autorizadas">
                <x-ui.table>
                    <x-slot:head><tr><x-ui.th>Data</x-ui.th><x-ui.th>Despesa</x-ui.th><x-ui.th>Autorização</x-ui.th><x-ui.th align="right">Valor</x-ui.th></tr></x-slot:head>
                    @foreach ($statement['expenses'] as $e)
                        <tr><x-ui.td>{{ $e->incurred_on->format('d/m/Y') }}</x-ui.td><x-ui.td>{{ $e->description }}</x-ui.td><x-ui.td>{{ $e->authorization }}</x-ui.td><x-ui.td align="right">{{ Money::brl($e->amount_cents) }}</x-ui.td></tr>
                    @endforeach
                </x-ui.table>
            </x-ui.section>
        @endif
    @endif
</div>
