{{-- School portal (/portal): top bar + content, read-only by design. --}}
@props(['title' => null])

<x-layouts.base :title="$title">
    <header class="border-b border-border bg-surface">
        <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-4 px-4 py-3">
            <div class="flex items-center gap-6">
                <a href="{{ route('portal.dashboard') }}" class="font-heading text-xl font-bold tracking-tight">BomTrato</a>
                <nav class="flex gap-1" aria-label="Principal">
                    <x-ui.nav-link :href="route('portal.dashboard')" :active="request()->routeIs('portal.dashboard')">Início</x-ui.nav-link>
                </nav>
            </div>
            <x-layouts.user-menu :account-url="route('portal.account')" />
        </div>
    </header>
    <main class="mx-auto max-w-6xl px-4 py-8">
        @if ($title)
            <h1 class="mb-6 text-2xl font-bold tracking-tight">{{ $title }}</h1>
        @endif
        {{ $slot }}
    </main>
</x-layouts.base>
