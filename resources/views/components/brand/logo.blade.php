{{--
    Avenca logo: the spiral "a" (a fern frond unrolling) + the wordmark.
    The symbol takes the brand color token, the name takes the current text color,
    so it works on light and dark without variants. Static files: public/brand/.
--}}
@props(['symbolOnly' => false])

<span {{ $attributes->class('inline-flex items-center gap-2 font-semibold tracking-tight text-foreground') }}>
    <svg viewBox="-11 -10 25.5 24" class="h-[1.1em] w-auto shrink-0" fill="none" stroke="var(--bt-brand)" stroke-width="4.8" stroke-linecap="round" aria-hidden="true">
        <path d="M8,-7 L8,7 Q8,10.6 11.4,10.6"/>
        <path d="M8,1 A8,8 0 0 0 -8,1 A5,5 0 0 0 2,1"/>
    </svg>
    @unless ($symbolOnly)
        <span class="lowercase">{{ config('app.name') }}</span>
    @else
        <span class="sr-only">{{ config('app.name') }}</span>
    @endunless
</span>
