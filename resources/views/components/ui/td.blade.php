@props(['align' => 'left'])
{{-- Right-aligned cells hold numbers/money: never wrap "R$" away from the value. --}}
<td {{ $attributes->class(['px-4 py-3 align-top', 'text-right tabular-nums whitespace-nowrap' => $align === 'right']) }}>{{ $slot }}</td>
