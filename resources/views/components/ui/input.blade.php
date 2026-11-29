{{-- Labelled input with validation message. Pass bag="..." for named error bags (e.g. Fortify updatePassword). --}}
@props(['name', 'label', 'type' => 'text', 'bag' => 'default', 'hint' => null])

@php $error = $errors->getBag($bag)->first($name); @endphp

<div class="space-y-1.5">
    <label for="{{ $name }}" class="block text-sm font-medium text-foreground">{{ $label }}</label>
    <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}"
        @if ($type !== 'password') value="{{ old($name, $attributes->get('value')) }}" @endif
        @if ($error) aria-invalid="true" aria-describedby="{{ $name }}-error" @endif
        {{ $attributes->except('value')->class([
            'block w-full rounded-bt border bg-background px-3 py-2 text-sm text-foreground placeholder:text-muted',
            'focus:outline-2 focus:outline-offset-0 focus:outline-primary',
            'border-danger' => $error,
            'border-border' => ! $error,
        ]) }}>
    @if ($error)
        <p id="{{ $name }}-error" class="text-sm text-danger">{{ $error }}</p>
    @elseif ($hint)
        <p class="text-sm text-muted">{{ $hint }}</p>
    @endif
</div>
