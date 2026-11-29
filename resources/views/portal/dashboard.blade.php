<x-layouts.portal title="Olá, {{ auth()->user()->name }}">
    <x-ui.card title="Suas escolas" description="O acompanhamento detalhado continua no portal atual enquanto esta área é construída.">
        <ul class="mb-4 space-y-1 text-sm">
            @foreach (auth()->user()->schools()->orderBy('name')->pluck('name') as $school)
                <li>{{ $school }}</li>
            @endforeach
        </ul>
        <x-ui.button variant="secondary" :href="route('filament.escola.pages.dashboard')">Abrir portal atual</x-ui.button>
    </x-ui.card>
</x-layouts.portal>
