{{-- Button or link styled as a button. Variants: primary | secondary | ghost | danger. --}}
@props(['variant' => 'primary', 'href' => null, 'type' => 'submit'])

@php
    $classes = 'inline-flex items-center justify-center gap-2 rounded-bt px-4 py-2 text-sm font-medium transition
        focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:opacity-50 disabled:pointer-events-none '
        .match ($variant) {
            'secondary' => 'border border-border bg-background text-foreground hover:bg-accent',
            'ghost' => 'text-foreground hover:bg-accent',
            'danger' => 'bg-danger text-white hover:opacity-90',
            default => 'bg-primary text-on-primary hover:opacity-90',
        };
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->class($classes) }}>{{ $slot }}</button>
@endif
