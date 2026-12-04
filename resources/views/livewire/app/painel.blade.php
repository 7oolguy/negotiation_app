@php
    use App\Livewire\App\Painel;
    use App\Services\PendingWork;
@endphp

<div class="space-y-6">
    {{-- Counters double as the type filter. --}}
    <div class="flex flex-wrap gap-2" aria-label="Pendências por tipo">
        <button type="button" wire:click="$set('type', '')" @class(['rounded-full border px-3 py-1 text-sm', 'border-primary font-medium' => $type === '', 'border-border text-muted hover:text-foreground' => $type !== ''])>
            Tudo <span class="tabular-nums">{{ $counts->sum() }}</span>
        </button>
        @foreach (PendingWork::TYPES as $key => $label)
            @if ($counts->get($key))
                <button type="button" wire:click="$set('type', '{{ $key }}')" @class(['rounded-full border px-3 py-1 text-sm', 'border-primary font-medium' => $type === $key, 'border-border text-muted hover:text-foreground' => $type !== $key])>
                    {{ $label }} <span class="tabular-nums">{{ $counts->get($key) }}</span>
                </button>
            @endif
        @endforeach
    </div>

    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-48"><x-ui.select name="days" label="Prazo" :options="Painel::HORIZONS" wire:model.live="days" /></div>
        @if (count($schools) > 1)
            <div class="w-full sm:w-64"><x-ui.select name="schoolId" label="Escola" :options="$schools" placeholder="Todas" wire:model.live="schoolId" /></div>
        @endif
        @if ($collectors)
            <div class="w-full sm:w-56"><x-ui.select name="collectorId" label="Responsável" :options="$collectors" placeholder="Todos" wire:model.live="collectorId" /></div>
        @endif
    </div>

    <x-ui.table :empty="$items->isEmpty() ? 'Nada pendente. Bom trabalho!' : null">
        <x-slot:head><tr><x-ui.th>Prazo</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th>O que fazer</x-ui.th><x-ui.th>Caso</x-ui.th><x-ui.th></x-ui.th></tr></x-slot:head>
        @foreach ($items as $item)
            <tr wire:key="{{ $item['key'] }}">
                <x-ui.td @class(['whitespace-nowrap', 'font-medium text-danger' => $item['overdue']])>
                    {{ $item['due']?->format($item['due']->format('H:i') === '00:00' ? 'd/m/Y' : 'd/m/Y H:i') ?? '—' }}
                    @if ($item['overdue']) <p class="text-xs font-normal">Atrasado</p> @endif
                </x-ui.td>
                <x-ui.td><x-ui.badge>{{ $item['label'] }}</x-ui.badge></x-ui.td>
                <x-ui.td>
                    <a class="font-medium hover:underline" href="{{ $item['url'] }}">{{ $item['title'] }}</a>
                    @if ($item['detail']) <p class="text-xs text-muted">{{ $item['detail'] }}</p> @endif
                </x-ui.td>
                <x-ui.td>
                    @if ($item['debt'])
                        <a class="hover:underline" href="{{ route('app.debts.show', $item['debt']) }}">{{ $item['debt']->guardian?->name }}</a>
                        <p class="text-xs text-muted">{{ $item['debt']->external_reference }}</p>
                    @endif
                </x-ui.td>
                <x-ui.td align="right">
                    @if ($item['task_id'])
                        <x-ui.button variant="ghost" type="button" wire:click="completeTask({{ $item['task_id'] }})">Concluir</x-ui.button>
                    @endif
                </x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>
</div>
