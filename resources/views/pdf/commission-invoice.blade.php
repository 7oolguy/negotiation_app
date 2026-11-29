@extends('pdf.layout')
@php($brl = fn (int $cents): string => 'R$ '.number_format($cents / 100, 2, ',', '.'))

@section('title', 'Fatura de comissão '.$invoice->period_start->format('m/Y'))

@section('content')
    <h1>Fatura de comissão #{{ $invoice->id }} · {{ $invoice->period_start->format('m/Y') }}</h1>
    <div class="muted">{{ $invoice->school->name }} · fechada em {{ $invoice->created_at->format('d/m/Y') }}</div>

    <table class="rows" style="margin-top:14px">
        <thead><tr><th>Lançamento</th><th>Data</th><th>Aluno</th><th>Tipo</th><th class="right">Base</th><th class="right">Taxa</th><th class="right">Valor</th></tr></thead>
        <tbody>
            @foreach ($invoice->lines as $line)
                @php($e = $line->entry)
                <tr>
                    <td>#{{ $e->id }}</td>
                    <td>{{ $e->created_at->format('d/m/Y') }}</td>
                    <td>{{ $e->debt?->student?->name }}</td>
                    <td>{{ $e->type === 'reversal' ? 'Estorno / crédito' : 'Comissão' }}</td>
                    <td class="right">{{ $brl($e->base_cents) }}</td>
                    <td class="right">{{ number_format($e->rate_bps / 100, 2, ',', '.') }}%</td>
                    <td class="right">{{ $brl($line->amount_cents) }}</td>
                </tr>
            @endforeach
            <tr class="total"><td colspan="6">Total</td><td class="right">{{ $brl($invoice->total_cents) }}</td></tr>
        </tbody>
    </table>
@endsection
