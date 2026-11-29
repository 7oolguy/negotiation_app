@props(['label', 'value', 'hint' => null, 'tone' => null])

<div {{ $attributes->class('rounded-bt-lg border border-border bg-surface p-5 shadow-bt') }}>
    <p class="text-sm text-muted">{{ $label }}</p>
    <p @class(['mt-1 font-heading text-2xl font-bold tabular-nums', 'text-success' => $tone === 'success'])>{{ $value }}</p>
    @if ($hint)
        <p class="mt-1 text-sm text-muted">{{ $hint }}</p>
    @endif
</div>
