{{-- A case's status badges (stage or situation, plus negotiation) and the suspension reason. Staff only. --}}
@props(['debt'])

<div class="flex flex-wrap gap-1">
    @foreach (\App\Support\DebtPresenter::badges($debt) as $badge)
        <x-ui.badge :tone="$badge['tone']">{{ $badge['label'] }}</x-ui.badge>
    @endforeach
</div>
@if ($suspension = \App\Support\DebtPresenter::suspensionLabel($debt))
    <p class="mt-1 text-xs text-warning">{{ $suspension }}</p>
@endif
