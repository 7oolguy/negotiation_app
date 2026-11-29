@props(['align' => 'left'])
<th {{ $attributes->class(['px-4 py-3 font-medium', 'text-right' => $align === 'right']) }}>{{ $slot }}</th>
