@php use App\Support\Money; @endphp

<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div class="flex flex-wrap gap-3" data-tour="stmt.filters">
            @if (count($this->schoolOptions()) > 1)
                <div class="w-full sm:w-64">
                    <x-ui.select name="schoolId" label="Escola" :options="$this->schoolOptions()" wire:model.live="schoolId" />
                </div>
            @endif
            <div class="w-40">
                <x-ui.select name="month" label="Competência" :options="$this->monthOptions()" wire:model.live="month" />
            </div>
        </div>
        @if ($statement)
            <div class="flex gap-2" data-tour="stmt.exports">
                <x-ui.button variant="secondary" :href="route('school-statements.csv', ['school' => $schoolId, 'month' => $exportMonth])">Exportar CSV</x-ui.button>
                <x-ui.button variant="secondary" :href="route('school-statements.pdf', ['school' => $schoolId, 'month' => $exportMonth])">Exportar PDF</x-ui.button>
            </div>
        @endif
    </div>

    @if (! $statement)
        <x-ui.alert tone="warning">Selecione uma escola e uma competência válidas.</x-ui.alert>
    @else
        <x-ui.section data-tour="stmt.summary" title="Resumo do mês" description="Cobrado e negociado não são dinheiro recebido; só o recebido é confirmado.">
            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.stat label="Cobrado (Pix/boleto emitidos)" :value="Money::brl($statement['charged_cents'])" />
                <x-ui.stat label="Negociado (acordos do mês)" :value="Money::brl($statement['negotiated_cents'])" />
                <x-ui.stat label="Total recebido" :value="Money::brl($statement['received_cents'])" tone="success"
                    :hint="config('app.name').' '.Money::brl($statement['received_platform_cents']).' · direto à escola '.Money::brl($statement['received_direct_cents'])" />
                <x-ui.stat label="Comissão faturada" :value="$statement['commission_invoice'] ? Money::brl($statement['commission_invoice']->total_cents) : 'Mês não fechado'" />
            </div>
            <p class="text-sm text-muted">Todo valor recebido é creditado em contas da própria escola: na conta recebedora vinculada à plataforma ou diretamente.</p>
        </x-ui.section>

        <x-ui.section data-tour="stmt.receipts" title="Recebimentos confirmados">
            <x-ui.table :empty="$statement['receipts']->isEmpty() ? 'Nenhum recebimento confirmado neste mês.' : null">
                <x-slot:head>
                    <tr><x-ui.th>Data</x-ui.th><x-ui.th>Aluno</x-ui.th><x-ui.th>Referência</x-ui.th><x-ui.th>Recebido por</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th align="right">Valor</x-ui.th></tr>
                </x-slot:head>
                @foreach ($statement['receipts'] as $r)
                    <tr>
                        <x-ui.td>{{ \Carbon\Carbon::parse($r->paid_at)->format('d/m/Y') }}</x-ui.td>
                        <x-ui.td>{{ $r->student_name }}</x-ui.td>
                        <x-ui.td>{{ $r->external_reference ?? '—' }}</x-ui.td>
                        <x-ui.td>{{ $r->source === 'external' ? 'Direto à escola' : config('app.name') }}</x-ui.td>
                        <x-ui.td>{{ $r->type === 'refund' ? 'Estorno' : 'Pagamento' }}</x-ui.td>
                        <x-ui.td align="right">{{ Money::brl((int) $r->amount_cents) }}</x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.section>
    @endif
</div>
