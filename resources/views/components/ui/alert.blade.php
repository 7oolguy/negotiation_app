{{-- Inline message. Tones: info | success | warning | danger. --}}
@props(['tone' => 'info'])

<div role="status" {{ $attributes->class([
    'rounded-bt border px-4 py-3 text-sm',
    'border-border bg-accent text-foreground' => $tone === 'info',
    'border-success text-success' => $tone === 'success',
    'border-warning text-warning' => $tone === 'warning',
    'border-danger text-danger' => $tone === 'danger',
]) }}>{{ $slot }}</div>
