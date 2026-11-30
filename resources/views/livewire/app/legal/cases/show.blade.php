@php
    use App\Support\Money;
    use App\Models\JudicialCase;
    use App\Models\JudicialCaseEvent;
    use App\Support\JudicialPresenter;
@endphp

<div class="space-y-8">
    <a href="{{ route('app.legal.cases.index') }}" class="text-sm text-muted hover:text-foreground">← Casos judiciais</a>

    <x-ui.card data-tour="case.summary">
        <dl class="grid gap-4 sm:grid-cols-4">
            <div><dt class="text-sm text-muted">Responsável</dt>
                <dd class="font-medium"><a class="hover:underline" href="{{ route('app.debts.show', ['debt' => $case->debt_id, 'aba' => 'judicial']) }}">{{ $case->debt?->guardian?->name ?? 'Dívida #'.$case->debt_id }}</a></dd></div>
            <div><dt class="text-sm text-muted">Escola</dt><dd class="font-medium">{{ $case->debt?->school?->name }}</dd></div>
            <div><dt class="text-sm text-muted">Etapa</dt><dd><x-ui.badge :tone="JudicialPresenter::stageTone($case->stage)">{{ JudicialCase::STAGES[$case->stage] ?? $case->stage }}</x-ui.badge></dd></div>
            <div><dt class="text-sm text-muted">Despesas</dt><dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($case->expensesCents()) }}</dd></div>
            <div class="sm:col-span-2"><dt class="text-sm text-muted">Fundamentos da análise</dt><dd class="whitespace-pre-line">{{ $case->review_notes }}</dd></div>
            <div class="sm:col-span-2"><dt class="text-sm text-muted">Decisão</dt>
                <dd class="whitespace-pre-line">{{ $case->review_decision_notes ?? '—' }}</dd>
                @if ($case->reviewer) <dd class="text-xs text-muted">{{ $case->reviewer->name }} · {{ $case->reviewed_at?->format('d/m/Y H:i') }}</dd> @endif</div>
            <div><dt class="text-sm text-muted">Processo</dt><dd>{{ $case->case_number ?? '—' }}</dd></div>
            <div><dt class="text-sm text-muted">Vara / tribunal</dt><dd>{{ $case->court ?? '—' }}</dd></div>
            <div><dt class="text-sm text-muted">Advogado</dt><dd>{{ $case->lawyer_name ?? '—' }}</dd>
                @if ($case->lawyer_oab) <dd class="text-xs text-muted">OAB {{ $case->lawyer_oab }}</dd> @endif</div>
            <div><dt class="text-sm text-muted">Ajuizado em</dt><dd>{{ $case->filed_on?->format('d/m/Y') ?? '—' }}</dd></div>
            <div><dt class="text-sm text-muted">Desfecho</dt><dd>{{ $case->outcome ?? '—' }}</dd>
                @if ($case->closed_on) <dd class="text-xs text-muted">Encerrado em {{ $case->closed_on->format('d/m/Y') }}</dd> @endif</div>
            <div class="sm:col-span-3"><dt class="text-sm text-muted">Notas de encerramento</dt><dd class="whitespace-pre-line">{{ $case->closure_notes ?? '—' }}</dd></div>
        </dl>
    </x-ui.card>

    <div class="flex flex-wrap gap-2" data-tour="case.stage-actions">
        @include('livewire.app.legal.partials.stage-buttons')
    </div>

    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($form && $form !== 'event')
        <x-ui.card class="max-w-2xl" wire:key="stage-{{ $form }}">
            @include('livewire.app.legal.partials.stage-form')
        </x-ui.card>
    @endif

    <x-ui.section title="Prazos, audiências e despesas" description="Prazos e audiências ficam pendentes até serem concluídos; despesas e movimentações são registros de fatos.">
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-full sm:w-56" data-tour="case.events-filter"><x-ui.select name="typeFilter" label="Tipo" :options="JudicialCaseEvent::TYPES" placeholder="Todos" wire:model.live="typeFilter" /></div>
            @if ($canAddEvents && $form !== 'event')
                <x-ui.button type="button" data-tour="case.add-event" wire:click="show('event')">Lançar evento</x-ui.button>
            @endif
        </div>

        @if ($form === 'event')
            <x-ui.card class="max-w-2xl">
                <form wire:submit="addEvent" class="space-y-4">
                    <h2 class="font-semibold">Lançar evento</h2>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-ui.select name="eventType" label="Tipo" :options="JudicialCaseEvent::TYPES" placeholder="Selecione" wire:model.live="eventType" />
                        <x-ui.input name="occursAt" type="datetime-local" label="Data / vencimento" wire:model="occursAt" />
                    </div>
                    <x-ui.input name="eventTitle" label="Descrição" wire:model="eventTitle" />
                    @if ($eventType === JudicialCaseEvent::TYPE_EXPENSE)
                        <x-ui.input name="amount" label="Valor (R$)" inputmode="decimal" placeholder="0,00" wire:model="amount" />
                    @endif
                    <x-ui.textarea name="eventNotes" label="Observações" rows="2" wire:model="eventNotes" />
                    <div class="flex gap-2"><x-ui.button>Lançar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif

        <x-ui.table data-tour="case.events" :empty="$events->isEmpty() ? 'Nenhum evento lançado.' : null">
            <x-slot:head><tr><x-ui.th>Data</x-ui.th><x-ui.th>Tipo</x-ui.th><x-ui.th>Descrição</x-ui.th><x-ui.th align="right">Valor</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th></x-ui.th></tr></x-slot:head>
            @foreach ($events as $event)
                @php $pending = $event->completed_at === null; @endphp
                <tr wire:key="event-{{ $event->id }}">
                    <x-ui.td @class(['whitespace-nowrap', 'font-medium text-danger' => $pending && $event->occurs_at->isPast()])>{{ $event->occurs_at->format('d/m/Y H:i') }}</x-ui.td>
                    <x-ui.td><x-ui.badge>{{ JudicialCaseEvent::TYPES[$event->type] ?? $event->type }}</x-ui.badge></x-ui.td>
                    <x-ui.td>{{ $event->title }} @if ($event->notes) <p class="text-xs text-muted">{{ $event->notes }}</p> @endif</x-ui.td>
                    <x-ui.td align="right">{{ $event->amount_cents === null ? '—' : Money::brl($event->amount_cents) }}</x-ui.td>
                    <x-ui.td><x-ui.badge :tone="$pending ? 'warning' : 'success'">{{ $pending ? 'Pendente' : 'Concluído' }}</x-ui.badge></x-ui.td>
                    <x-ui.td align="right">@if ($pending)<x-ui.button variant="ghost" type="button" wire:click="completeEvent({{ $event->id }})" wire:confirm="Concluir este evento?">Concluir</x-ui.button>@endif</x-ui.td>
                </tr>
            @endforeach
        </x-ui.table>
    </x-ui.section>
</div>
