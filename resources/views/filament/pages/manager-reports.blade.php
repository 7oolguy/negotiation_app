{{-- Inline styles: the panel CSS only ships Filament's own classes, not arbitrary Tailwind utilities. --}}
@php
    $brl = fn (int $cents): string => 'R$ '.number_format($cents / 100, 2, ',', '.');
    $pct = fn (?int $bps): string => $bps === null ? '—' : number_format($bps / 100, 1, ',', '.').'%';
    $r = $this->report();
    $th = 'padding:6px 8px';
    $thR = 'padding:6px 8px; text-align:right';
    $td = 'padding:6px 8px';
    $tdR = 'padding:6px 8px; text-align:right';
    $row = 'border-top:1px solid rgba(127,127,127,.2)';
    $muted = 'font-size:.875rem; color:var(--gray-500)';
@endphp

<x-filament-panels::page>
    <div style="display:flex; gap:12px; flex-wrap:wrap">
        <label style="display:flex; align-items:center; gap:8px">
            <span style="{{ $muted }}">De</span>
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live="from" />
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex; align-items:center; gap:8px">
            <span style="{{ $muted }}">Até</span>
            <x-filament::input.wrapper>
                <x-filament::input type="date" wire:model.live="to" />
            </x-filament::input.wrapper>
        </label>
        <label style="display:flex; align-items:center; gap:8px">
            <span style="{{ $muted }}">Escola</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="schoolId">
                    <option value="">Todas</option>
                    @foreach ($this->schoolOptions() as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    </div>

    @if (! $r)
        <p style="{{ $muted }}">Período inválido: informe datas válidas, com o início antes do fim.</p>
    @else
        <x-filament::section heading="Ações de cobrança por canal" description="Ações registradas no período. 'Contatos' são ações em que o responsável foi alcançado.">
            @if (empty($r['channels']))
                <p style="{{ $muted }}">Nenhuma ação registrada no período.</p>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%; font-size:.875rem; white-space:nowrap">
                        <thead><tr style="text-align:left; color:var(--gray-500)">
                            <th style="{{ $th }}">Canal</th><th style="{{ $thR }}">Ações</th><th style="{{ $thR }}">Casos</th>
                            <th style="{{ $thR }}">Contatos</th><th style="{{ $thR }}">Taxa de contato</th><th style="{{ $thR }}">Promessas</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($r['channels'] as $c)
                                <tr style="{{ $row }}">
                                    <td style="{{ $td }}">{{ $c['label'] }}</td>
                                    <td style="{{ $tdR }}">{{ $c['actions'] }}</td>
                                    <td style="{{ $tdR }}">{{ $c['debts'] }}</td>
                                    <td style="{{ $tdR }}">{{ $c['contacted'] }}</td>
                                    <td style="{{ $tdR }}">{{ $pct($c['actions'] > 0 ? intdiv($c['contacted'] * 10000, $c['actions']) : null) }}</td>
                                    <td style="{{ $tdR }}">{{ $c['promises'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        <x-filament::section heading="Recuperação por escola" description="Recuperado = dinheiro confirmado, líquido de estornos, independente da decisão de atribuição. A taxa usa o total histórico sobre o valor de face da carteira.">
            @if (empty($r['schools']))
                <p style="{{ $muted }}">Nenhuma dívida cadastrada.</p>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%; font-size:.875rem; white-space:nowrap">
                        <thead><tr style="text-align:left; color:var(--gray-500)">
                            <th style="{{ $th }}">Escola</th><th style="{{ $thR }}">Dívidas</th><th style="{{ $thR }}">Carteira</th>
                            <th style="{{ $thR }}">Recuperado no período</th><th style="{{ $thR }}">Recuperado total</th><th style="{{ $thR }}">Taxa de recuperação</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($r['schools'] as $s)
                                <tr style="{{ $row }}">
                                    <td style="{{ $td }}">{{ $s['school'] }}</td>
                                    <td style="{{ $tdR }}">{{ $s['debts'] }}</td>
                                    <td style="{{ $tdR }}">{{ $brl($s['portfolio_cents']) }}</td>
                                    <td style="{{ $tdR }}">{{ $brl($s['recovered_period_cents']) }}</td>
                                    <td style="{{ $tdR }}">{{ $brl($s['recovered_total_cents']) }}</td>
                                    <td style="{{ $tdR }}">{{ $pct($s['rate_bps']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        <x-filament::section heading="Produtividade por cobrador" description="Valores recuperados contam para o cobrador com atribuição ativa no momento do lançamento (visão operacional, não comissão).">
            @if (empty($r['collectors']))
                <p style="{{ $muted }}">Nenhuma atividade de cobradores no período.</p>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%; font-size:.875rem; white-space:nowrap">
                        <thead><tr style="text-align:left; color:var(--gray-500)">
                            <th style="{{ $th }}">Cobrador</th><th style="{{ $thR }}">Casos ativos</th><th style="{{ $thR }}">Ações</th>
                            <th style="{{ $thR }}">Casos trabalhados</th><th style="{{ $thR }}">Promessas</th><th style="{{ $thR }}">Recuperado no período</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($r['collectors'] as $c)
                                <tr style="{{ $row }}">
                                    <td style="{{ $td }}">{{ $c['name'] }}</td>
                                    <td style="{{ $tdR }}">{{ $c['active_cases'] }}</td>
                                    <td style="{{ $tdR }}">{{ $c['actions'] }}</td>
                                    <td style="{{ $tdR }}">{{ $c['debts_touched'] }}</td>
                                    <td style="{{ $tdR }}">{{ $c['promises'] }}</td>
                                    <td style="{{ $tdR }}">{{ $brl($c['recovered_period_cents']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        <x-filament::section heading="Aging do saldo em aberto" description="Saldo das parcelas originais em aberto, por dias de atraso na data de hoje. Dívidas quitadas ou baixadas não entram.">
            <div style="overflow-x:auto">
                <table style="width:100%; font-size:.875rem; white-space:nowrap">
                    <thead><tr style="text-align:left; color:var(--gray-500)">
                        <th style="{{ $th }}">Faixa</th><th style="{{ $thR }}">Parcelas</th><th style="{{ $thR }}">Saldo</th><th style="{{ $thR }}">% do total</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($r['aging']['buckets'] as $b)
                            <tr style="{{ $row }}">
                                <td style="{{ $td }}">{{ $b['label'] }}</td>
                                <td style="{{ $tdR }}">{{ $b['installments'] }}</td>
                                <td style="{{ $tdR }}">{{ $brl($b['open_cents']) }}</td>
                                <td style="{{ $tdR }}">{{ $pct($r['aging']['total_cents'] > 0 ? intdiv($b['open_cents'] * 10000, $r['aging']['total_cents']) : null) }}</td>
                            </tr>
                        @endforeach
                        <tr style="{{ $row }}">
                            <td style="{{ $td }}">Sem parcelas (sem vencimento)</td>
                            <td style="{{ $tdR }}">{{ $r['aging']['no_due_date']['debts'] }} dívida(s)</td>
                            <td style="{{ $tdR }}">{{ $brl($r['aging']['no_due_date']['open_cents']) }}</td>
                            <td style="{{ $tdR }}">{{ $pct($r['aging']['total_cents'] > 0 ? intdiv($r['aging']['no_due_date']['open_cents'] * 10000, $r['aging']['total_cents']) : null) }}</td>
                        </tr>
                        <tr style="{{ $row }}; font-weight:600">
                            <td style="{{ $td }}">Total</td><td></td>
                            <td style="{{ $tdR }}">{{ $brl($r['aging']['total_cents']) }}</td><td></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
