{{-- Body of a prestação de contas ($s from SchoolStatementService::forMonth). Shared by the portal and the staff page. --}}
@php
    use App\Support\Money;
    use App\Models\Debt;
    use App\Models\Payment;
@endphp

@if ($s['statement'])
    <x-ui.alert tone="success">Mês fechado em {{ $s['statement']->closed_at->format('d/m/Y') }}. Valores congelados.</x-ui.alert>
@elseif (! $s['fee_complete'])
    <x-ui.alert tone="warning">Há recebimentos sem regra de honorários no contrato (veja abaixo). O mês só pode ser fechado depois que o contrato for completado.</x-ui.alert>
@endif

<x-ui.section title="Resumo do mês" description="Todo valor recebido fica com a escola. A escola deve ao escritório os honorários sobre o recebido e as despesas autorizadas.">
    <div class="grid gap-4 sm:grid-cols-4">
        <x-ui.stat label="Negociado (acordos do mês)" :value="Money::brl($s['negotiated_cents'])" hint="Não é dinheiro recebido." />
        <x-ui.stat label="Recebido pela escola" :value="Money::brl($s['received_cents'])" tone="success" />
        <x-ui.stat label="Honorários" :value="Money::brl($s['fee_cents'])" :hint="$s['fee_complete'] ? null : 'Incompleto'" />
        <x-ui.stat label="Despesas autorizadas" :value="Money::brl($s['expenses_cents'])" />
    </div>
    <p class="text-sm">Total devido ao escritório: <strong class="font-heading text-lg tabular-nums">{{ Money::brl($s['total_due_cents']) }}</strong></p>
</x-ui.section>

<x-ui.section title="Recebimentos confirmados" description="Honorários pela taxa da cobrança ou, se o caso estava no judicial quando o pagamento foi confirmado, pela taxa judicial. Estornos aparecem negativos no dia em que ocorreram.">
    <x-ui.table :empty="$s['receipts']->isEmpty() ? 'Nenhum recebimento confirmado neste mês.' : null">
        <x-slot:head>
            <tr><x-ui.th>Data</x-ui.th><x-ui.th>Aluno</x-ui.th><x-ui.th>Referência</x-ui.th><x-ui.th>Pago</x-ui.th><x-ui.th align="right">Valor</x-ui.th><x-ui.th align="right">Taxa</x-ui.th><x-ui.th align="right">Honorários</x-ui.th></tr>
        </x-slot:head>
        @foreach ($s['receipts'] as $r)
            <tr>
                <x-ui.td class="whitespace-nowrap">{{ \Carbon\Carbon::parse($r['date'])->format('d/m/Y') }}@if ($r['is_refund']) <x-ui.badge tone="danger">Estorno</x-ui.badge>@endif</x-ui.td>
                <x-ui.td>{{ $r['student_name'] }}</x-ui.td>
                <x-ui.td>{{ $r['external_reference'] ?? '—' }}</x-ui.td>
                <x-ui.td>{{ Payment::CHANNELS[$r['paid_via']] ?? $r['paid_via'] }}@if ($r['case_stage'] === Debt::STAGE_JUDICIAL) <p class="text-xs text-muted">Caso no judicial</p>@endif</x-ui.td>
                <x-ui.td align="right" class="tabular-nums">{{ Money::brl($r['amount_cents']) }}</x-ui.td>
                <x-ui.td align="right" class="tabular-nums">{{ $r['rate_bps'] !== null ? number_format($r['rate_bps'] / 100, 2, ',', '.').'%' : '—' }}</x-ui.td>
                <x-ui.td align="right" class="tabular-nums">
                    @if ($r['fee_cents'] === null) <span class="text-warning">Não definido</span> @else {{ Money::brl($r['fee_cents']) }} @endif
                    @if ($r['fee_note']) <p class="text-xs text-muted">{{ $r['fee_note'] }}</p> @endif
                </x-ui.td>
            </tr>
        @endforeach
    </x-ui.table>
</x-ui.section>
