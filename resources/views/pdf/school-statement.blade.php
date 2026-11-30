@extends('pdf.layout')
@php($brl = fn (int $cents): string => 'R$ '.number_format($cents / 100, 2, ',', '.'))

@section('title', 'Prestação de contas '.$s['period_start']->format('m/Y'))

@section('content')
    <h1>Prestação de contas · {{ $s['period_start']->format('m/Y') }}</h1>
    <div class="muted">{{ $school->name }}</div>

    <table class="grid">
        <tr>
            <td><div class="label">Cobrado (Pix/boleto emitidos)</div><div class="value">{{ $brl($s['charged_cents']) }}</div></td>
            <td><div class="label">Negociado (acordos do mês)</div><div class="value">{{ $brl($s['negotiated_cents']) }}</div></td>
            <td><div class="label">Comissão faturada</div><div class="value">{{ $s['commission_invoice'] ? $brl($s['commission_invoice']->total_cents) : 'Mês não fechado' }}</div></td>
        </tr>
        <tr>
            <td><div class="label">Recebido via {{ config('app.name') }}</div><div class="value">{{ $brl($s['received_platform_cents']) }}</div></td>
            <td><div class="label">Pago direto à escola</div><div class="value">{{ $brl($s['received_direct_cents']) }}</div></td>
            <td><div class="label">Total recebido</div><div class="value">{{ $brl($s['received_cents']) }}</div></td>
        </tr>
    </table>
    <p class="muted">Cobrado e negociado não são dinheiro recebido. Todo valor recebido é creditado em contas da própria escola: na conta recebedora vinculada à plataforma ou diretamente.</p>

    <h1 style="font-size:12px; margin-top:16px">Recebimentos confirmados</h1>
    @if ($s['receipts']->isEmpty())
        <p class="muted">Nenhum recebimento confirmado neste mês.</p>
    @else
        <table class="rows">
            <thead><tr><th>Data</th><th>Aluno</th><th>Referência</th><th>Recebido por</th><th>Tipo</th><th class="right">Valor</th></tr></thead>
            <tbody>
                @foreach ($s['receipts'] as $r)
                    <tr>
                        <td>{{ \Carbon\Carbon::parse($r->paid_at)->format('d/m/Y') }}</td>
                        <td>{{ $r->student_name }}</td>
                        <td>{{ $r->external_reference ?? '—' }}</td>
                        <td>{{ $r->source === 'external' ? 'Direto à escola' : config('app.name') }}</td>
                        <td>{{ $r->type === 'refund' ? 'Estorno' : 'Pagamento' }}</td>
                        <td class="right">{{ $brl((int) $r->amount_cents) }}</td>
                    </tr>
                @endforeach
                <tr class="total"><td colspan="5">Total recebido</td><td class="right">{{ $brl($s['received_cents']) }}</td></tr>
            </tbody>
        </table>
    @endif
@endsection
