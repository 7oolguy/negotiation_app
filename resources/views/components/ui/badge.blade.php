{{-- Status badge. Tones: neutral | success | warning | danger. --}}
@props(['tone' => 'neutral'])

<span {{ $attributes->class([
    'inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-medium',
    'border-border text-muted' => $tone === 'neutral',
    'border-success text-success' => $tone === 'success',
    'border-warning text-warning' => $tone === 'warning',
    'border-danger text-danger' => $tone === 'danger',
]) }}>{{ $slot }}</span>
