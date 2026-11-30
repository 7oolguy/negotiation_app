{{-- Labelled select. $options: value => label. Works with wire:model. --}}
@props(['name', 'label' => null, 'options' => [], 'placeholder' => null])

@php $error = $errors->first($name); @endphp

<div class="space-y-1.5">
    @if ($label)
        <label for="{{ $name }}" class="block text-sm font-medium text-foreground">{{ $label }}</label>
    @endif
    <select id="{{ $name }}" name="{{ $name }}" {{ $attributes->class([
        'block w-full rounded-bt border bg-background px-3 py-2 text-sm text-foreground focus:outline-2 focus:outline-primary',
        'border-danger' => $error, 'border-border' => ! $error,
    ]) }}>
        @if ($placeholder !== null)
            <option value="">{{ $placeholder }}</option>
        @endif
        @foreach ($options as $value => $text)
            <option value="{{ $value }}">{{ $text }}</option>
        @endforeach
    </select>
    @if ($error)
        <p class="text-sm text-danger">{{ $error }}</p>
    @endif
</div>
