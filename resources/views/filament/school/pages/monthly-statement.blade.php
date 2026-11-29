{{-- Inline styles: the panel CSS only ships Filament's own classes, not arbitrary Tailwind utilities. --}}
@php
    $brl = fn (int $cents): string => 'R$ '.number_format($cents / 100, 2, ',', '.');
    $s = $this->statement();
@endphp

<x-filament-panels::page>
    <div style="display:flex; gap:12px; flex-wrap:wrap">
        @if (count($this->schoolOptions()) > 1)
            <label style="display:flex; align-items:center; gap:8px">
                <span style="font-size:.875rem; color:var(--gray-500)">Escola</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="schoolId">
                        @foreach ($this->schoolOptions() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        @endif

        <label style="display:flex; align-items:center; gap:8px">
            <span style="font-size:.875rem; color:var(--gray-500)">Competência</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="month">
                    @foreach ($this->monthOptions() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    </div>

    @if ($s)
        <x-filament::section heading="Resumo do mês" description="Cobrado e negociado não são dinheiro recebido; só o recebido é confirmado.">
            <dl style="display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:16px">
                <div><dt style="font-size:.875rem; color:var(--gray-500)">Cobrado (Pix/boleto emitidos)</dt><dd style="font-size:1.25rem; font-weight:600; margin-top:2px">{{ $brl($s['charged_cents']) }}</dd></div>
                <div><dt style="font-size:.875rem; color:var(--gray-500)">Negociado (acordos do mês)</dt><dd style="font-size:1.25rem; font-weight:600; margin-top:2px">{{ $brl($s['negotiated_cents']) }}</dd></div>
                <div><dt style="font-size:.875rem; color:var(--gray-500)">Recebido via BomTrato</dt><dd style="font-size:1.25rem; font-weight:600; margin-top:2px">{{ $brl($s['received_platform_cents']) }}</dd></div>
                <div><dt style="font-size:.875rem; color:var(--gray-500)">Pago direto à escola</dt><dd style="font-size:1.25rem; font-weight:600; margin-top:2px">{{ $brl($s['received_direct_cents']) }}</dd></div>
                <div><dt style="font-size:.875rem; color:var(--gray-500)">Total recebido</dt><dd style="font-size:1.25rem; font-weight:600; margin-top:2px">{{ $brl($s['received_cents']) }}</dd></div>
                <div>
                    <dt style="font-size:.875rem; color:var(--gray-500)">Comissão faturada</dt>
                    <dd style="font-size:1.25rem; font-weight:600; margin-top:2px">{{ $s['commission_invoice'] ? $brl($s['commission_invoice']->total_cents) : 'Mês não fechado' }}</dd>
                </div>
            </dl>
            <p style="font-size:.875rem; color:var(--gray-500)" style="margin-top:12px">Todo valor recebido é creditado em contas da própria escola: na conta recebedora vinculada ao BomTrato ou diretamente.</p>
        </x-filament::section>

        <x-filament::section heading="Recebimentos confirmados">
            @if ($s['receipts']->isEmpty())
                <p style="font-size:.875rem; color:var(--gray-500)">Nenhum recebimento confirmado neste mês.</p>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%; font-size:.875rem; white-space:nowrap">
                        <thead>
                            <tr style="text-align:left; color:var(--gray-500)">
                                <th style="padding:6px 8px">Data</th><th style="padding:6px 8px">Aluno</th><th style="padding:6px 8px">Referência</th>
                                <th style="padding:6px 8px">Recebido por</th><th style="padding:6px 8px">Tipo</th><th style="padding:6px 8px; text-align:right">Valor</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($s['receipts'] as $r)
                                <tr style="border-top:1px solid rgba(127,127,127,.2)">
                                    <td style="padding:6px 8px">{{ \Carbon\Carbon::parse($r->paid_at)->format('d/m/Y') }}</td>
                                    <td style="padding:6px 8px">{{ $r->student_name }}</td>
                                    <td style="padding:6px 8px">{{ $r->external_reference ?? '—' }}</td>
                                    <td style="padding:6px 8px">{{ $r->source === 'external' ? 'Direto à escola' : 'BomTrato' }}</td>
                                    <td style="padding:6px 8px">{{ $r->type === 'refund' ? 'Estorno' : 'Pagamento' }}</td>
                                    <td style="padding:6px 8px; text-align:right">{{ $brl((int) $r->amount_cents) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
