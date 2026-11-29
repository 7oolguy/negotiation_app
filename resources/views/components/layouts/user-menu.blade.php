@props(['accountUrl'])

<div {{ $attributes->class('flex items-center gap-2 text-sm') }}>
    <a href="{{ $accountUrl }}" class="truncate text-muted hover:text-foreground">{{ auth()->user()->name }}</a>
    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <x-ui.button variant="ghost">Sair</x-ui.button>
    </form>
</div>
