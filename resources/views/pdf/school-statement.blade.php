@extends('pdf.layout')
@php($brl = fn (int $cents): string => 'R$ '.number_format($cents / 100, 2, ',', '.'))

@section('title', 'Prestação de contas '.$s['period_start']->format('m/Y'))

@section('content')
    <h1>Prestação de contas · {{ $s['period_start']->format('m/Y') }}</h1>
    <div class="muted">{{ $school->name }} · {{ $s['statement'] ? 'Fechada em '.$s['statement']->closed_at->format('d/m/Y') : 'Em aberto' }}</div>

    <table class="grid">
        <tr>
            <td><div class="label">Recebido pela escola</div><div class="value">{{ $brl($s['received_cents']) }}</div></td>
            <td><div class="label">Honorários</div><div class="value">{{ $brl($s['fee_cents']) }}{{ $s['fee_complete'] ? '' : ' (incompleto)' }}</div></td>
            <td><div class="label">Despesas autorizadas</div><div class="value">{{ $brl($s['expenses_cents']) }}</div></td>
        </tr>
        <tr>
            <td><div class="label">Negociado (acordos do mês)</div><div class="value">{{ $brl($s['negotiated_cents']) }}</div></td>
            <td colspan="2"><div class="label">Total devido ao escritório</div><div class="value">{{ $brl($s['total_due_cents']) }}</div></td>
        </tr>
    </table>
    <p class="muted">Todo valor recebido fica com a escola. Negociado não é dinheiro recebido.</p>

    <h1 style="font-size:12px; margin-top:16px">Recebimentos confirmados</h1>
    @if ($s['receipts']->isEmpty())
        <p class="muted">Nenhum recebimento confirmado neste mês.</p>
    @else
        <table class="rows">
            <thead><tr><th>Data</th><th>Aluno</th><th>Referência</th><th>Pago</th><th class="right">Valor</th><th class="right">Taxa</th><th class="right">Honorários</th></tr></thead>
            <tbody>
                @foreach ($s['receipts'] as $r)
                    <tr>
                        <td>{{ \Carbon\Carbon::parse($r['date'])->format('d/m/Y') }}{{ $r['is_refund'] ? ' (estorno)' : '' }}</td>
                        <td>{{ $r['student_name'] }}</td>
                        <td>{{ $r['external_reference'] ?? '—' }}</td>
                        <td>{{ \App\Models\Payment::CHANNELS[$r['paid_via']] ?? $r['paid_via'] }}</td>
                        <td class="right">{{ $brl($r['amount_cents']) }}</td>
                        <td class="right">{{ $r['rate_bps'] !== null ? number_format($r['rate_bps'] / 100, 2, ',', '.').'%' : '—' }}</td>
                        <td class="right">{{ $r['fee_cents'] !== null ? $brl($r['fee_cents']) : 'não definido' }}</td>
                    </tr>
                @endforeach
                <tr class="total"><td colspan="4">Total</td><td class="right">{{ $brl($s['received_cents']) }}</td><td></td><td class="right">{{ $brl($s['fee_cents']) }}</td></tr>
            </tbody>
        </table>
    @endif

    @if ($s['expenses']->isNotEmpty())
        <h1 style="font-size:12px; margin-top:16px">Despesas autorizadas</h1>
        <table class="rows">
            <thead><tr><th>Data</th><th>Despesa</th><th>Autorização</th><th class="right">Valor</th></tr></thead>
            <tbody>
                @foreach ($s['expenses'] as $e)
                    <tr><td>{{ $e->incurred_on->format('d/m/Y') }}</td><td>{{ $e->description }}</td><td>{{ $e->authorization }}</td><td class="right">{{ $brl($e->amount_cents) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
