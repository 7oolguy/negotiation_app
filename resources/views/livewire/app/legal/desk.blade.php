@php
    use App\Models\JudicialCaseEvent;

    $today = today();
    $who = fn ($debt): string => ($debt->guardian?->name ?? 'Dívida #'.$debt->id).' · '.($debt->school?->name ?? '');
    $debtUrl = fn ($debt, string $tab): string => route('app.debts.show', ['debt' => $debt, 'aba' => $tab]);
@endphp

<div class="space-y-10">
    <x-ui.section data-tour="legal.deadlines" title="Prazos a vencer" description="Prazos e audiências pendentes e respostas de notificações que vencem nos próximos {{ $window }} dias. Vencidos aparecem em vermelho.">
        <x-ui.table :empty="$d['case_deadlines']->isEmpty() && $d['notice_deadlines']->isEmpty() ? 'Nenhum prazo nos próximos '.$window.' dias.' : null">
            <x-slot:head><tr><x-ui.th>Vencimento</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th>Descrição</x-ui.th><x-ui.th>Caso</x-ui.th></tr></x-slot:head>
            @foreach ($d['case_deadlines'] as $e)
                <tr wire:key="event-{{ $e->id }}">
                    <x-ui.td @class(['whitespace-nowrap', 'font-medium text-danger' => $e->occurs_at->isPast()])>{{ $e->occurs_at->format('d/m/Y H:i') }}</x-ui.td>
                    <x-ui.td>{{ JudicialCaseEvent::TYPES[$e->type] ?? $e->type }}</x-ui.td>
                    <x-ui.td>{{ $e->title }}</x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ route('app.legal.cases.show', $e->judicialCase) }}">{{ $e->judicialCase->case_number ?: $who($e->judicialCase->debt) }}</a></x-ui.td>
                </tr>
            @endforeach
            @foreach ($d['notice_deadlines'] as $n)
                <tr wire:key="notice-{{ $n->id }}">
                    <x-ui.td @class(['whitespace-nowrap', 'font-medium text-danger' => $n->response_deadline->lt($today)])>{{ $n->response_deadline->format('d/m/Y') }}</x-ui.td>
                    <x-ui.td>Resposta à notificação</x-ui.td>
                    <x-ui.td>Enviada em {{ $n->sent_on?->format('d/m/Y') }}</x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ $debtUrl($n->debt, 'notificacoes') }}">{{ $who($n->debt) }}</a></x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>

    <x-ui.section data-tour="legal.reviews" title="Aguardando decisão" description="Pedidos de negativação e análises judiciais pendentes de aprovação por um gestor (diferente de quem solicitou).">
        <x-ui.table :empty="$d['serasa_reviews']->isEmpty() && $d['judicial_reviews']->isEmpty() ? 'Nada aguardando decisão.' : null">
            <x-slot:head><tr><x-ui.th>Desde</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th>Caso</x-ui.th><x-ui.th>Solicitante</x-ui.th></tr></x-slot:head>
            @foreach ($d['serasa_reviews'] as $s)
                <tr wire:key="serasa-review-{{ $s->id }}">
                    <x-ui.td>{{ $s->created_at->format('d/m/Y') }}</x-ui.td><x-ui.td>Negativação Serasa</x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ $debtUrl($s->debt, 'serasa') }}">{{ $who($s->debt) }}</a></x-ui.td>
                    <x-ui.td>{{ $s->requester?->name ?? '—' }}</x-ui.td>
                </tr>
            @endforeach
            @foreach ($d['judicial_reviews'] as $c)
                <tr wire:key="judicial-review-{{ $c->id }}">
                    <x-ui.td>{{ $c->created_at->format('d/m/Y') }}</x-ui.td><x-ui.td>Análise judicial</x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ route('app.legal.cases.show', $c) }}">{{ $who($c->debt) }}</a></x-ui.td>
                    <x-ui.td>{{ $c->requester?->name ?? '—' }}</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>

    <x-ui.section data-tour="legal.approved" title="Aprovados, aguardando execução" description="Negativações aprovadas ainda não incluídas e ajuizamentos aprovados ainda não protocolados.">
        <x-ui.table :empty="$d['approved_serasa']->isEmpty() && $d['approved_filings']->isEmpty() ? 'Nada pendente de execução.' : null">
            <x-slot:head><tr><x-ui.th>Aprovado em</x-ui.th><x-ui.th>Próximo passo</x-ui.th><x-ui.th>Caso</x-ui.th></tr></x-slot:head>
            @foreach ($d['approved_serasa'] as $s)
                <tr wire:key="serasa-approved-{{ $s->id }}">
                    <x-ui.td>{{ $s->decided_at?->format('d/m/Y') }}</x-ui.td><x-ui.td>Registrar inclusão no Serasa</x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ $debtUrl($s->debt, 'serasa') }}">{{ $who($s->debt) }}</a></x-ui.td>
                </tr>
            @endforeach
            @foreach ($d['approved_filings'] as $c)
                <tr wire:key="filing-approved-{{ $c->id }}">
                    <x-ui.td>{{ $c->reviewed_at?->format('d/m/Y') }}</x-ui.td><x-ui.td>Registrar ajuizamento</x-ui.td>
                    <x-ui.td><a class="hover:underline" href="{{ route('app.legal.cases.show', $c) }}">{{ $who($c->debt) }}</a></x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>
</div>
