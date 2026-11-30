{{-- Avenca logo for the Filament admin (its CSS doesn't load the web app's tokens, so colors are inline). --}}
@php $green = ($dark ?? false) ? '#6FCB98' : '#1E6B47'; @endphp
<span style="display:inline-flex;align-items:center;gap:.45em;font-weight:600;letter-spacing:-.02em;font-size:1.25rem;line-height:1">
    <svg viewBox="-11 -10 25.5 24" style="height:1.1em;width:auto" fill="none" stroke="{{ $green }}" stroke-width="4.8" stroke-linecap="round" aria-hidden="true">
        <path d="M8,-7 L8,7 Q8,10.6 11.4,10.6"/>
        <path d="M8,1 A8,8 0 0 0 -8,1 A5,5 0 0 0 2,1"/>
    </svg>
    <span style="text-transform:lowercase">{{ config('app.name') }}</span>
</span>
