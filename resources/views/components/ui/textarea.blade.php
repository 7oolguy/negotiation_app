@props(['name', 'label', 'rows' => 3])

@php $error = $errors->first($name); @endphp

<div class="space-y-1.5">
    <label for="{{ $name }}" class="block text-sm font-medium text-foreground">{{ $label }}</label>
    <textarea id="{{ $name }}" name="{{ $name }}" rows="{{ $rows }}" {{ $attributes->class([
        'block w-full rounded-bt border bg-background px-3 py-2 text-sm text-foreground focus:outline-2 focus:outline-primary',
        'border-danger' => $error, 'border-border' => ! $error,
    ]) }}>{{ $slot }}</textarea>
    @if ($error)
        <p class="text-sm text-danger">{{ $error }}</p>
    @endif
</div>
