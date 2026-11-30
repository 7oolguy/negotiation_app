{{--
    Livewire pagination for the web app (overrides livewire::tailwind).
    Styled only with the design tokens; Filament tables use their own pagination.
--}}
@php
    $scrollTo ??= 'body';
    $scroll = $scrollTo !== false ? "(\$el.closest('{$scrollTo}') || document.querySelector('{$scrollTo}')).scrollIntoView()" : '';
    $btn = 'inline-flex min-w-9 items-center justify-center rounded-bt border px-3 py-1.5 text-sm transition';
    $idle = 'border-border bg-background text-foreground hover:bg-accent';
    $off = 'border-border bg-background text-muted opacity-50 cursor-default';
@endphp

<div>
    @if ($paginator->hasPages())
        <nav role="navigation" aria-label="Paginação" class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-muted">
                Mostrando <span class="font-medium text-foreground">{{ $paginator->firstItem() }}</span>–<span class="font-medium text-foreground">{{ $paginator->lastItem() }}</span>
                de <span class="font-medium text-foreground">{{ $paginator->total() }}</span>
            </p>

            <div class="flex flex-wrap items-center gap-1">
                @if ($paginator->onFirstPage())
                    <span class="{{ $btn }} {{ $off }}" aria-disabled="true">Anterior</span>
                @else
                    <button type="button" wire:click="previousPage('{{ $paginator->getPageName() }}')" x-on:click="{{ $scroll }}" wire:loading.attr="disabled" class="{{ $btn }} {{ $idle }}" rel="prev">Anterior</button>
                @endif

                {{-- Page numbers hidden on small screens: previous/next is enough there. --}}
                <span class="hidden items-center gap-1 sm:flex">
                    @foreach ($elements as $element)
                        @if (is_string($element))
                            <span class="px-2 text-sm text-muted">{{ $element }}</span>
                        @endif

                        @if (is_array($element))
                            @foreach ($element as $page => $url)
                                <span wire:key="paginator-{{ $paginator->getPageName() }}-page{{ $page }}">
                                    @if ($page == $paginator->currentPage())
                                        <span aria-current="page" class="{{ $btn }} border-primary bg-primary font-medium text-on-primary">{{ $page }}</span>
                                    @else
                                        <button type="button" wire:click="gotoPage({{ $page }}, '{{ $paginator->getPageName() }}')" x-on:click="{{ $scroll }}" class="{{ $btn }} {{ $idle }}" aria-label="Ir para a página {{ $page }}">{{ $page }}</button>
                                    @endif
                                </span>
                            @endforeach
                        @endif
                    @endforeach
                </span>

                @if ($paginator->hasMorePages())
                    <button type="button" wire:click="nextPage('{{ $paginator->getPageName() }}')" x-on:click="{{ $scroll }}" wire:loading.attr="disabled" class="{{ $btn }} {{ $idle }}" rel="next">Próxima</button>
                @else
                    <span class="{{ $btn }} {{ $off }}" aria-disabled="true">Próxima</span>
                @endif
            </div>
        </nav>
    @endif
</div>
