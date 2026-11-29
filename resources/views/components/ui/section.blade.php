{{-- Titled block inside a page (lighter than a card). --}}
@props(['title', 'description' => null])

<section {{ $attributes->class('space-y-3') }}>
    <header>
        <h2 class="text-base font-semibold">{{ $title }}</h2>
        @if ($description)
            <p class="text-sm text-muted">{{ $description }}</p>
        @endif
    </header>
    {{ $slot }}
</section>
