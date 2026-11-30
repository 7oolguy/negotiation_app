{{-- Guided tour of the current page: "?" button + steps (config/tours.php) for resources/js/tour.js. Renders nothing on pages without a tour. --}}
@php
    $page = request()->route()?->getName();
    $steps = \App\Support\Tour::steps($page);
@endphp

@if ($steps)
    <script type="application/json" id="tour-steps">@json($steps)</script>
    <button type="button" data-tour="layout.tour" data-tour-open
        data-tour-page="{{ $page }}" data-tour-seen-url="{{ route('tour.seen') }}"
        @if (! auth()->user()->hasSeenTour($page)) data-tour-autostart @endif
        class="fixed bottom-5 right-5 z-40 flex size-11 items-center justify-center rounded-full bg-primary text-lg font-bold text-on-primary shadow-bt transition hover:opacity-90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
        aria-label="Ver o tour desta tela" title="Tour desta tela">?</button>
@endif
