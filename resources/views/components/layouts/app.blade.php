{{-- Staff area (/app): sidebar navigation + content. Menu items: App\Support\StaffNavigation. --}}
@props(['title' => null])

<x-layouts.base :title="$title">
    <div class="min-h-screen md:flex">
        <aside class="border-b border-border bg-surface md:w-64 md:shrink-0 md:border-b-0 md:border-r">
            <div class="flex h-full flex-col gap-6 p-4">
                <a href="{{ route('app.dashboard') }}" class="text-xl"><x-brand.logo /></a>
                <nav class="flex flex-col gap-1" aria-label="Principal" data-tour="layout.nav">
                    @php $previousGroup = null; @endphp
                    @foreach (\App\Support\StaffNavigation::for(auth()->user()) as $item)
                        @if ($item['group'] && $item['group'] !== $previousGroup)
                            <p class="mt-4 px-3 text-xs font-medium uppercase tracking-wide text-muted">{{ $item['group'] }}</p>
                        @endif
                        @php $previousGroup = $item['group']; @endphp
                        <x-ui.nav-link :href="$item['url']" :active="$item['active']">{{ $item['label'] }}</x-ui.nav-link>
                    @endforeach
                </nav>
                <x-layouts.user-menu class="mt-auto" :account-url="route('app.account')" data-tour="layout.user-menu" />
            </div>
        </aside>
        {{-- min-w-0: lets wide tables scroll inside their own box instead of stretching the page. --}}
        <main class="min-w-0 flex-1 p-6 md:p-10">
            @if ($title)
                <h1 class="mb-6 text-2xl font-bold tracking-tight">{{ $title }}</h1>
            @endif
            {{ $slot }}
        </main>
        <x-tour />
    </div>
</x-layouts.base>
