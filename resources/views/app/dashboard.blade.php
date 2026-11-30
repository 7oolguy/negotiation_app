{{-- Staff home: one card per desk the user may open ($desks from StaffHomeController). --}}
<x-layouts.app title="Olá, {{ auth()->user()->name }}">
    @if ($desks)
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-tour="home.desks">
            @foreach ($desks as $desk)
                <x-ui.card :title="$desk['label']" :description="$desk['description']">
                    <x-ui.button variant="secondary" :href="$desk['url']">Abrir</x-ui.button>
                </x-ui.card>
            @endforeach
        </div>
    @else
        <p class="text-muted">Nenhuma área disponível para o seu perfil.</p>
    @endif
</x-layouts.app>
