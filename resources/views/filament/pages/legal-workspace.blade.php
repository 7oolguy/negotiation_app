{{-- Inline styles: the panel CSS only ships Filament's own classes, not arbitrary Tailwind utilities. --}}
@php
    use App\Filament\Resources\Debts\DebtResource;
    use App\Filament\Resources\JudicialCases\JudicialCaseResource;
    use App\Models\JudicialCaseEvent;

    $d = $this->data();
    $today = now()->startOfDay();
    $debtUrl = fn ($debt): string => DebtResource::getUrl('view', ['record' => $debt]);
    $who = fn ($debt): string => ($debt->guardian?->name ?? 'Dívida #'.$debt->id).' · '.($debt->school?->name ?? '');
    $th = 'padding:6px 8px';
    $td = 'padding:6px 8px';
    $row = 'border-top:1px solid rgba(127,127,127,.2)';
    $muted = 'font-size:.875rem; color:var(--gray-500)';
    $late = 'color:var(--danger-600); font-weight:600';
    $link = 'text-decoration:underline';
    $window = (int) config('legal.deadline_window_days');
@endphp

<x-filament-panels::page>
    <x-filament::section heading="Prazos a vencer" description="Prazos e audiências pendentes e respostas de notificações que vencem nos próximos {{ $window }} dias. Vencidos aparecem em vermelho.">
        @if ($d['case_deadlines']->isEmpty() && $d['notice_deadlines']->isEmpty())
            <p style="{{ $muted }}">Nenhum prazo nos próximos {{ $window }} dias.</p>
        @else
            <div style="overflow-x:auto">
                <table style="width:100%; font-size:.875rem">
                    <thead><tr style="text-align:left; color:var(--gray-500)">
                        <th style="{{ $th }}">Vencimento</th><th style="{{ $th }}">Tipo</th><th style="{{ $th }}">Descrição</th><th style="{{ $th }}">Caso</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['case_deadlines'] as $e)
                            <tr style="{{ $row }}">
                                <td style="{{ $td }}; {{ $e->occurs_at->lt(now()) ? $late : '' }}">{{ $e->occurs_at->format('d/m/Y H:i') }}</td>
                                <td style="{{ $td }}">{{ JudicialCaseEvent::TYPES[$e->type] ?? $e->type }}</td>
                                <td style="{{ $td }}">{{ $e->title }}</td>
                                <td style="{{ $td }}"><a style="{{ $link }}" href="{{ JudicialCaseResource::getUrl('view', ['record' => $e->judicialCase]) }}">{{ $e->judicialCase->case_number ?: $who($e->judicialCase->debt) }}</a></td>
                            </tr>
                        @endforeach
                        @foreach ($d['notice_deadlines'] as $n)
                            <tr style="{{ $row }}">
                                <td style="{{ $td }}; {{ $n->response_deadline->lt($today) ? $late : '' }}">{{ $n->response_deadline->format('d/m/Y') }}</td>
                                <td style="{{ $td }}">Resposta à notificação</td>
                                <td style="{{ $td }}">Enviada em {{ $n->sent_on?->format('d/m/Y') }}</td>
                                <td style="{{ $td }}"><a style="{{ $link }}" href="{{ $debtUrl($n->debt) }}">{{ $who($n->debt) }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Aguardando decisão" description="Pedidos de negativação e análises judiciais pendentes de aprovação por um gestor (diferente de quem solicitou).">
        @if ($d['serasa_reviews']->isEmpty() && $d['judicial_reviews']->isEmpty())
            <p style="{{ $muted }}">Nada aguardando decisão.</p>
        @else
            <div style="overflow-x:auto">
                <table style="width:100%; font-size:.875rem">
                    <thead><tr style="text-align:left; color:var(--gray-500)">
                        <th style="{{ $th }}">Desde</th><th style="{{ $th }}">Tipo</th><th style="{{ $th }}">Caso</th><th style="{{ $th }}">Solicitante</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['serasa_reviews'] as $s)
                            <tr style="{{ $row }}">
                                <td style="{{ $td }}">{{ $s->created_at->format('d/m/Y') }}</td><td style="{{ $td }}">Negativação Serasa</td>
                                <td style="{{ $td }}"><a style="{{ $link }}" href="{{ $debtUrl($s->debt) }}">{{ $who($s->debt) }}</a></td>
                                <td style="{{ $td }}">{{ $s->requester?->name ?? '-' }}</td>
                            </tr>
                        @endforeach
                        @foreach ($d['judicial_reviews'] as $c)
                            <tr style="{{ $row }}">
                                <td style="{{ $td }}">{{ $c->created_at->format('d/m/Y') }}</td><td style="{{ $td }}">Análise judicial</td>
                                <td style="{{ $td }}"><a style="{{ $link }}" href="{{ JudicialCaseResource::getUrl('view', ['record' => $c]) }}">{{ $who($c->debt) }}</a></td>
                                <td style="{{ $td }}">{{ $c->requester?->name ?? '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Aprovados, aguardando execução" description="Negativações aprovadas ainda não incluídas e ajuizamentos aprovados ainda não protocolados.">
        @if ($d['approved_serasa']->isEmpty() && $d['approved_filings']->isEmpty())
            <p style="{{ $muted }}">Nada pendente de execução.</p>
        @else
            <div style="overflow-x:auto">
                <table style="width:100%; font-size:.875rem">
                    <thead><tr style="text-align:left; color:var(--gray-500)">
                        <th style="{{ $th }}">Aprovado em</th><th style="{{ $th }}">Próximo passo</th><th style="{{ $th }}">Caso</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($d['approved_serasa'] as $s)
                            <tr style="{{ $row }}">
                                <td style="{{ $td }}">{{ $s->decided_at?->format('d/m/Y') }}</td><td style="{{ $td }}">Registrar inclusão no Serasa</td>
                                <td style="{{ $td }}"><a style="{{ $link }}" href="{{ $debtUrl($s->debt) }}">{{ $who($s->debt) }}</a></td>
                            </tr>
                        @endforeach
                        @foreach ($d['approved_filings'] as $c)
                            <tr style="{{ $row }}">
                                <td style="{{ $td }}">{{ $c->reviewed_at?->format('d/m/Y') }}</td><td style="{{ $td }}">Registrar ajuizamento</td>
                                <td style="{{ $td }}"><a style="{{ $link }}" href="{{ JudicialCaseResource::getUrl('view', ['record' => $c]) }}">{{ $who($c->debt) }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
