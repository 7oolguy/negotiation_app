@php
    use App\Models\JudicialCase;
    use App\Support\JudicialPresenter;
@endphp

<div class="space-y-4">
    <div class="flex flex-wrap items-end gap-3">
        <div class="w-full sm:w-72" data-tour="cases.search"><x-ui.input name="search" label="Buscar" placeholder="Responsável ou nº do processo" wire:model.live.debounce.400ms="search" /></div>
        <div class="w-full sm:w-56" data-tour="cases.stage"><x-ui.select name="stage" label="Etapa" :options="JudicialCase::STAGES" placeholder="Todas" wire:model.live="stage" /></div>
    </div>

    <x-ui.table data-tour="cases.table" :empty="$cases->isEmpty() ? 'Nenhum caso judicial.' : null">
        <x-slot:head><tr><x-ui.th>Aberto</x-ui.th><x-ui.th>Responsável</x-ui.th><x-ui.th>Escola</x-ui.th><x-ui.th>Etapa</x-ui.th><x-ui.th>Processo</x-ui.th><x-ui.th>Vara</x-ui.th></tr></x-slot:head>
        @foreach ($cases as $case)
            <tr wire:key="case-{{ $case->id }}" class="hover:bg-accent">
                <x-ui.td class="whitespace-nowrap">{{ $case->created_at->format('d/m/Y') }}</x-ui.td>
                <x-ui.td><a class="font-medium hover:underline" href="{{ route('app.legal.cases.show', $case) }}">{{ $case->debt?->guardian?->name ?? 'Dívida #'.$case->debt_id }}</a></x-ui.td>
                <x-ui.td>{{ $case->debt?->school?->name }}</x-ui.td>
                <x-ui.td><x-ui.badge :tone="JudicialPresenter::stageTone($case->stage)">{{ JudicialCase::STAGES[$case->stage] ?? $case->stage }}</x-ui.badge></x-ui.td>
                <x-ui.td>{{ $case->case_number ?? '—' }}</x-ui.td>
                <x-ui.td>{{ $case->court ?? '—' }}</x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>
    {{ $cases->links() }}
</div>
