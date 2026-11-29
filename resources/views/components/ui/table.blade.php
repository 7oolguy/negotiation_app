{{-- Data table shell. Slots: head (a <tr> of <x-ui.th>) and default (rows). $empty shows when there are no rows. --}}
@props(['empty' => null])

<div {{ $attributes->class('overflow-x-auto rounded-bt-lg border border-border') }}>
    <table class="w-full text-left text-sm">
        <thead class="bg-surface text-xs uppercase tracking-wide text-muted">{{ $head }}</thead>
        <tbody class="divide-y divide-border">
            @if ($empty)
                <tr><td colspan="99" class="px-4 py-8 text-center text-muted">{{ $empty }}</td></tr>
            @else
                {{ $slot }}
            @endif
        </tbody>
    </table>
</div>
