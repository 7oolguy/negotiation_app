{{-- Public payer page: only this charge's instructions. Never render student, debt or guardian data here. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Pagamento · BomTrato</title>
    <style>
        :root { --fg:#09090B; --muted:#71717A; --border:#E4E4E7; --surface:#FAFAFA; --bg:#FFFFFF; --ok:#15803D; }
        @media (prefers-color-scheme: dark) { :root { --fg:#FAFAFA; --muted:#A1A1AA; --border:#27272A; --surface:#18181B; --bg:#09090B; --ok:#4ADE80; } }
        * { box-sizing: border-box; }
        body { margin:0; background:var(--bg); color:var(--fg); font:16px/1.5 Inter, ui-sans-serif, system-ui, sans-serif; }
        main { max-width:480px; margin:0 auto; padding:40px 16px; }
        .brand { font-weight:700; letter-spacing:-.02em; margin-bottom:32px; }
        .card { border:1px solid var(--border); border-radius:12px; padding:24px; background:var(--surface); }
        .label { color:var(--muted); font-size:14px; }
        .amount { font-size:32px; font-weight:700; letter-spacing:-.02em; margin:4px 0 16px; }
        .code { width:100%; font:13px/1.4 ui-monospace, monospace; padding:12px; border:1px solid var(--border); border-radius:8px; background:var(--bg); color:var(--fg); resize:none; word-break:break-all; }
        button, .btn { display:block; width:100%; margin-top:12px; padding:12px; border:0; border-radius:8px; background:var(--fg); color:var(--bg); font:600 15px Inter, system-ui, sans-serif; text-align:center; text-decoration:none; cursor:pointer; }
        .note { color:var(--muted); font-size:14px; margin-top:24px; }
        .status { font-weight:600; }
        .ok { color:var(--ok); }
    </style>
</head>
<body>
<main>
    <div class="brand">BomTrato</div>

    <div class="card">
        <div class="label">Pagamento para</div>
        <div><strong>{{ $beneficiary }}</strong></div>

        <div class="label" style="margin-top:16px">Valor</div>
        <div class="amount">{{ $amount }}</div>
        <div class="label">Vencimento: {{ $charge->due_date->format('d/m/Y') }}</div>

        @if ($charge->status === \App\Models\PaymentCharge::STATUS_PAID)
            <p class="status ok">Pagamento confirmado. Obrigado!</p>
        @elseif ($charge->status === \App\Models\PaymentCharge::STATUS_PARTIALLY_PAID)
            <p class="status">Recebemos um pagamento parcial. Fale com a equipe de atendimento para regularizar o saldo.</p>
        @elseif (! $payable)
            <p class="status">Esta cobrança não está mais disponível. Fale com a equipe de atendimento para receber uma nova.</p>
        @elseif ($charge->method === \App\Models\PaymentCharge::METHOD_PIX)
            <p class="label" style="margin-top:20px">Pix copia e cola</p>
            <textarea id="code" class="code" rows="4" readonly>{{ $charge->pix_copy_paste }}</textarea>
            <button type="button" data-copy>Copiar código Pix</button>
        @else
            <p class="label" style="margin-top:20px">Linha digitável do boleto</p>
            <textarea id="code" class="code" rows="2" readonly>{{ $charge->boleto_digitable_line }}</textarea>
            <button type="button" data-copy>Copiar linha digitável</button>
            @if ($charge->boleto_url)
                <a class="btn" href="{{ $charge->boleto_url }}" target="_blank" rel="noopener noreferrer">Abrir boleto</a>
            @endif
        @endif
    </div>

    <p class="note">O valor é creditado diretamente na conta da instituição de ensino. A confirmação pode levar alguns minutos após o pagamento.</p>
</main>
<script>
    document.querySelector('[data-copy]')?.addEventListener('click', async (e) => {
        const code = document.getElementById('code');
        try { await navigator.clipboard.writeText(code.value); } catch { code.select(); document.execCommand('copy'); }
        e.target.textContent = 'Copiado!';
    });
</script>
</body>
</html>
