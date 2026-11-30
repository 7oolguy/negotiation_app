@props(['href', 'active' => false])

<a href="{{ $href }}" @if ($active) aria-current="page" @endif {{ $attributes->class([
    'flex items-center gap-2 rounded-bt px-3 py-2 text-sm transition',
    'bg-primary text-on-primary font-medium' => $active,
    'text-foreground hover:bg-accent' => ! $active,
]) }}>{{ $slot }}</a>
