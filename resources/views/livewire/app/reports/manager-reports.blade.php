@php
    use App\Support\Money;

    // One decimal (Money::bps uses two).
    $pct = fn (?int $bps): string => $bps === null ? '—' : number_format($bps / 100, 1, ',', '.').'%';
    $share = fn (int $part, int $total): ?int => $total > 0 ? intdiv($part * 10000, $total) : null;
@endphp

<div class="space-y-10">
    <div class="flex flex-wrap items-end gap-3" data-tour="reports.filters">
        <div class="w-full sm:w-44"><x-ui.input name="from" type="date" label="De" wire:model.live="from" /></div>
        <div class="w-full sm:w-44"><x-ui.input name="to" type="date" label="Até" wire:model.live="to" /></div>
        <div class="w-full sm:w-64"><x-ui.select name="schoolId" label="Escola" :options="$schools" placeholder="Todas" wire:model.live="schoolId" /></div>
    </div>

    @if (! $r)
        <x-ui.alert tone="danger">Período inválido: informe datas válidas, com o início antes do fim.</x-ui.alert>
    @else
        @php $aging = $r['aging']; @endphp

        <x-ui.section data-tour="reports.channels" title="Ações de cobrança por canal" description="Ações registradas no período. 'Contatos' são ações em que o responsável foi alcançado.">
            <x-ui.table :empty="empty($r['channels']) ? 'Nenhuma ação registrada no período.' : null">
                <x-slot:head><tr><x-ui.th>Canal</x-ui.th><x-ui.th align="right">Ações</x-ui.th><x-ui.th align="right">Casos</x-ui.th><x-ui.th align="right">Contatos</x-ui.th><x-ui.th align="right">Taxa de contato</x-ui.th><x-ui.th align="right">Promessas</x-ui.th></tr></x-slot:head>
                @foreach ($r['channels'] as $c)
                    <tr wire:key="channel-{{ $c['channel'] }}">
                        <x-ui.td>{{ $c['label'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['actions'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['debts'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['contacted'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $pct($share($c['contacted'], $c['actions'])) }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['promises'] }}</x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.section>

        <x-ui.section data-tour="reports.schools" title="Recuperação por escola" description="Recuperado = dinheiro confirmado, líquido de estornos, independente da decisão de atribuição. A taxa usa o total histórico sobre o valor de face da carteira.">
            <x-ui.table :empty="empty($r['schools']) ? 'Nenhuma dívida cadastrada.' : null">
                <x-slot:head><tr><x-ui.th>Escola</x-ui.th><x-ui.th align="right">Dívidas</x-ui.th><x-ui.th align="right">Carteira</x-ui.th><x-ui.th align="right">Recuperado no período</x-ui.th><x-ui.th align="right">Recuperado total</x-ui.th><x-ui.th align="right">Taxa de recuperação</x-ui.th></tr></x-slot:head>
                @foreach ($r['schools'] as $s)
                    <tr wire:key="school-{{ $s['school_id'] }}">
                        <x-ui.td>{{ $s['school'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $s['debts'] }}</x-ui.td>
                        <x-ui.td align="right">{{ Money::brl($s['portfolio_cents']) }}</x-ui.td>
                        <x-ui.td align="right">{{ Money::brl($s['recovered_period_cents']) }}</x-ui.td>
                        <x-ui.td align="right">{{ Money::brl($s['recovered_total_cents']) }}</x-ui.td>
                        <x-ui.td align="right">{{ $pct($s['rate_bps']) }}</x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.section>

        <x-ui.section data-tour="reports.collectors" title="Produtividade por cobrador" description="Valores recuperados contam para o cobrador com atribuição ativa no momento do lançamento (visão operacional, não comissão).">
            <x-ui.table :empty="empty($r['collectors']) ? 'Nenhuma atividade de cobradores no período.' : null">
                <x-slot:head><tr><x-ui.th>Cobrador</x-ui.th><x-ui.th align="right">Casos ativos</x-ui.th><x-ui.th align="right">Ações</x-ui.th><x-ui.th align="right">Casos trabalhados</x-ui.th><x-ui.th align="right">Promessas</x-ui.th><x-ui.th align="right">Recuperado no período</x-ui.th></tr></x-slot:head>
                @foreach ($r['collectors'] as $c)
                    <tr wire:key="collector-{{ $c['user_id'] }}">
                        <x-ui.td>{{ $c['name'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['active_cases'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['actions'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['debts_touched'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $c['promises'] }}</x-ui.td>
                        <x-ui.td align="right">{{ Money::brl($c['recovered_period_cents']) }}</x-ui.td>
                    </tr>
                @endforeach
            </x-ui.table>
        </x-ui.section>

        <x-ui.section data-tour="reports.aging" title="Aging do saldo em aberto" description="Saldo das parcelas originais em aberto, por dias de atraso na data de hoje. Dívidas quitadas ou baixadas não entram.">
            <x-ui.table>
                <x-slot:head><tr><x-ui.th>Faixa</x-ui.th><x-ui.th align="right">Parcelas</x-ui.th><x-ui.th align="right">Saldo</x-ui.th><x-ui.th align="right">% do total</x-ui.th></tr></x-slot:head>
                @foreach ($aging['buckets'] as $b)
                    <tr wire:key="aging-{{ $b['key'] }}">
                        <x-ui.td>{{ $b['label'] }}</x-ui.td>
                        <x-ui.td align="right">{{ $b['installments'] }}</x-ui.td>
                        <x-ui.td align="right">{{ Money::brl($b['open_cents']) }}</x-ui.td>
                        <x-ui.td align="right">{{ $pct($share($b['open_cents'], $aging['total_cents'])) }}</x-ui.td>
                    </tr>
                @endforeach
                <tr>
                    <x-ui.td>Sem parcelas (sem vencimento)</x-ui.td>
                    <x-ui.td align="right">{{ $aging['no_due_date']['debts'] }} dívida(s)</x-ui.td>
                    <x-ui.td align="right">{{ Money::brl($aging['no_due_date']['open_cents']) }}</x-ui.td>
                    <x-ui.td align="right">{{ $pct($share($aging['no_due_date']['open_cents'], $aging['total_cents'])) }}</x-ui.td>
                </tr>
                <tr class="font-semibold">
                    <x-ui.td>Total</x-ui.td><x-ui.td></x-ui.td>
                    <x-ui.td align="right">{{ Money::brl($aging['total_cents']) }}</x-ui.td><x-ui.td></x-ui.td>
                </tr>
            </x-ui.table>
        </x-ui.section>
    @endif
</div>
