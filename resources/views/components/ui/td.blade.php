@props(['align' => 'left'])
<td {{ $attributes->class(['px-4 py-3 align-top', 'text-right tabular-nums' => $align === 'right']) }}>{{ $slot }}</td>
