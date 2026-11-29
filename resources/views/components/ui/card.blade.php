@props(['title' => null, 'description' => null])

<section {{ $attributes->class('rounded-bt-lg border border-border bg-surface p-6 shadow-bt') }}>
    @if ($title)
        <header class="mb-4">
            <h2 class="text-base font-semibold text-foreground">{{ $title }}</h2>
            @if ($description)
                <p class="mt-1 text-sm text-muted">{{ $description }}</p>
            @endif
        </header>
    @endif
    {{ $slot }}
</section>
