{{-- Public payer page: only this charge's instructions. Never render student, debt or guardian data here. --}}
@php use App\Models\PaymentCharge; @endphp

<x-layouts.base title="Pagamento">
    @push('head')
        <meta name="robots" content="noindex, nofollow">
    @endpush

    <main class="mx-auto max-w-md px-4 py-10">
        <p class="mb-8 font-heading text-xl font-bold tracking-tight">BomTrato</p>

        <x-ui.card>
            <p class="text-sm text-muted">Pagamento para</p>
            <p class="font-semibold">{{ $beneficiary }}</p>

            <p class="mt-4 text-sm text-muted">Valor</p>
            <p class="mb-4 mt-1 font-heading text-3xl font-bold tabular-nums">{{ $amount }}</p>
            <p class="text-sm text-muted">Vencimento: {{ $charge->due_date->format('d/m/Y') }}</p>

            <div class="mt-5 space-y-3">
                @if ($charge->status === PaymentCharge::STATUS_PAID)
                    <x-ui.alert tone="success">Pagamento confirmado. Obrigado!</x-ui.alert>
                @elseif ($charge->status === PaymentCharge::STATUS_PARTIALLY_PAID)
                    <x-ui.alert tone="warning">Recebemos um pagamento parcial. Fale com a equipe de atendimento para regularizar o saldo.</x-ui.alert>
                @elseif (! $payable)
                    <x-ui.alert tone="warning">Esta cobrança não está mais disponível. Fale com a equipe de atendimento para receber uma nova.</x-ui.alert>
                @else
                    @php $isPix = $charge->method === PaymentCharge::METHOD_PIX; @endphp
                    <label for="code" class="block text-sm text-muted">{{ $isPix ? 'Pix copia e cola' : 'Linha digitável do boleto' }}</label>
                    <textarea id="code" rows="{{ $isPix ? 4 : 2 }}" readonly
                        class="block w-full resize-none break-all rounded-bt border border-border bg-background p-3 font-mono text-xs text-foreground">{{ $isPix ? $charge->pix_copy_paste : $charge->boleto_digitable_line }}</textarea>
                    <x-ui.button type="button" class="w-full" data-copy>{{ $isPix ? 'Copiar código Pix' : 'Copiar linha digitável' }}</x-ui.button>
                    @if (! $isPix && $charge->boleto_url)
                        <x-ui.button variant="secondary" class="w-full" :href="$charge->boleto_url" target="_blank" rel="noopener noreferrer">Abrir boleto</x-ui.button>
                    @endif
                @endif
            </div>
        </x-ui.card>

        <p class="mt-6 text-sm text-muted">O valor é creditado diretamente na conta da instituição de ensino. A confirmação pode levar alguns minutos após o pagamento.</p>
    </main>

    {{-- Plain script: this public page loads no Livewire/Alpine. --}}
    <script>
        document.querySelector('[data-copy]')?.addEventListener('click', async (e) => {
            const code = document.getElementById('code');
            try { await navigator.clipboard.writeText(code.value); } catch { code.select(); document.execCommand('copy'); }
            e.currentTarget.textContent = 'Copiado!';
        });
    </script>
</x-layouts.base>
