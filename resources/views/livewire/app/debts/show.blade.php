@php
    use App\Support\Money;
    use App\Models\CollectionAction;
    use App\Models\CollectionTask;
    use App\Models\Debt;
    use App\Models\Payment;
    use App\Support\DebtPresenter;
@endphp

<div class="space-y-6">
    <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('app.debts.index') }}" class="text-sm text-muted hover:text-foreground">← Voltar</a>

    {{-- Where the case is: stage line, situation, money. --}}
    <x-ui.card class="space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <dl class="grid gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
                <div><dt class="inline text-muted">Aluno:</dt> <dd class="inline font-medium">{{ $debt->student?->name }}</dd></div>
                <div><dt class="inline text-muted">Escola:</dt> <dd class="inline font-medium">{{ $debt->school?->name }}</dd></div>
                <div><dt class="inline text-muted">Referência:</dt> <dd class="inline font-medium">{{ $debt->external_reference ?? '—' }}</dd></div>
                <div><dt class="inline text-muted">Responsável:</dt> <dd class="inline font-medium">{{ $debt->activeAssignment?->collector?->name ?? 'Ninguém' }}</dd></div>
            </dl>
            <div class="flex flex-wrap gap-2">
                @foreach (DebtPresenter::badges($debt) as $badge)
                    <x-ui.badge :tone="$badge['tone']">{{ $badge['label'] }}</x-ui.badge>
                @endforeach
            </div>
        </div>

        {{-- Stage line: done, current, ahead. Greyed out when the case is finished. --}}
        @php $current = Debt::stageIndex($debt->stage); @endphp
        <ol class="grid grid-cols-5 gap-2 {{ $debt->isFinished() ? 'opacity-50' : '' }}" aria-label="Etapas do caso">
            @foreach (Debt::STAGES as $key => $label)
                @php $i = $loop->index; @endphp
                <li @class([
                    'border-t-4 pt-2 text-xs sm:text-sm',
                    'border-primary font-semibold text-foreground' => $i === $current,
                    'border-primary/40 text-muted' => $i < $current,
                    'border-border text-muted' => $i > $current,
                ]) @if ($i === $current) aria-current="step" @endif>{{ $label }}</li>
            @endforeach
        </ol>

        @if ($suspension = DebtPresenter::suspensionLabel($debt))
            <x-ui.alert tone="warning">Cobrança suspensa: {{ mb_strtolower($suspension) }}.@if ($debt->situation_notes) {{ $debt->situation_notes }}@endif</x-ui.alert>
        @elseif ($debt->situation === Debt::SITUATION_CLOSED && $debt->situation_notes)
            <x-ui.alert>Encerrado: {{ $debt->situation_notes }}</x-ui.alert>
        @endif

        <dl class="grid gap-4 border-t border-border pt-4 sm:grid-cols-3">
            <div>
                <dt class="text-sm text-muted">Valor original</dt>
                <dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($debt->totalAmountCents()) }}</dd>
                <dd class="text-xs text-muted tabular-nums">Principal {{ Money::brl((int) $debt->principal_cents) }} · juros {{ Money::brl((int) $debt->interest_cents) }} · multa {{ Money::brl((int) $debt->fine_cents) }} · correção {{ Money::brl((int) $debt->correction_cents) }}</dd>
            </div>
            <div><dt class="text-sm text-muted">Recebido</dt><dd class="font-heading text-lg font-bold tabular-nums text-success">{{ Money::brl((int) $debt->paymentAllocations()->sum('amount_cents')) }}</dd></div>
            <div><dt class="text-sm text-muted">Saldo em aberto</dt><dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($debt->isFinished() ? 0 : $debt->remainingCents()) }}</dd></div>
        </dl>
    </x-ui.card>

    {{-- One next step for where the case is; everything else in the menu. --}}
    @unless ($debt->isFinished())
        <div class="flex flex-wrap items-center gap-2">
            @if ($next)
                @if ($next['panel'])
                    <x-ui.button type="button" wire:click="open('{{ $next['panel'] }}')">{{ $next['label'] }}</x-ui.button>
                @else
                    <x-ui.button type="button" wire:click="$set('tab', '{{ $next['tab'] }}')">{{ $next['label'] }}</x-ui.button>
                @endif
            @endif

            <details class="relative">
                <summary class="inline-flex cursor-pointer list-none items-center rounded-bt border border-border bg-background px-4 py-2 text-sm font-medium hover:bg-accent">Mais ações</summary>
                <div class="absolute z-10 mt-1 flex w-64 flex-col rounded-bt border border-border bg-surface p-1 shadow-lg">
                    @php
                        $menu = array_filter([
                            'log' => $debt->isOpen() && $debt->stage !== Debt::STAGE_VERIFICATION && ($next['panel'] ?? null) !== 'log' ? 'Registrar contato' : null,
                            'task' => 'Nova tarefa',
                            'report' => 'Registrar pagamento',
                            'advance' => $debt->isOpen() && $debt->stage !== Debt::STAGE_VERIFICATION && $debt->nextStage() ? 'Encaminhar para '.Debt::STAGES[$debt->nextStage()] : null,
                            'suspend' => $debt->isOpen() ? 'Suspender cobrança' : null,
                            'assign' => $canManage ? 'Definir responsável' : null,
                            'close' => $canManage ? 'Encerrar caso' : null,
                        ]);
                    @endphp
                    @foreach ($menu as $panelKey => $label)
                        <button type="button" wire:click="open('{{ $panelKey }}')" class="rounded-bt px-3 py-2 text-left text-sm hover:bg-accent" onclick="this.closest('details').open = false">{{ $label }}</button>
                    @endforeach
                </div>
            </details>
        </div>
    @endunless

    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($panel)
        <x-ui.card class="max-w-2xl" wire:key="panel-{{ $panel }}">
            @switch($panel)
                @case('log')
                    <form wire:submit="logAction" class="space-y-4">
                        <h2 class="font-semibold">Registrar contato</h2>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-ui.select name="channel" label="Canal" :options="CollectionAction::CHANNELS" wire:model="channel" />
                            <x-ui.select name="outcome" label="Resultado" :options="CollectionAction::OUTCOMES" wire:model="outcome" />
                        </div>
                        <x-ui.textarea name="notes" label="Observações" wire:model="notes" />
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="isInternal" class="size-4 accent-primary"> Nota interna (nunca exibida para a escola)</label>
                        <div class="space-y-1.5">
                            <label for="evidence" class="block text-sm font-medium">Evidência (opcional, disco privado)</label>
                            <input id="evidence" type="file" wire:model="evidence" class="block w-full text-sm text-muted file:mr-3 file:rounded-bt file:border file:border-border file:bg-background file:px-3 file:py-1.5 file:text-foreground">
                            @error('evidence') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        </div>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="followup" class="size-4 accent-primary"> Agendar retorno</label>
                        @if ($followup)
                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-ui.input name="followupTitle" label="Título da tarefa" wire:model="followupTitle" />
                                <x-ui.input name="followupDueAt" type="datetime-local" label="Prazo" wire:model="followupDueAt" />
                            </div>
                        @endif
                        <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Registrar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('verify')
                    <form wire:submit="verify" class="space-y-4">
                        <h2 class="font-semibold">Conferir dívida</h2>
                        <p class="text-sm text-muted">Confirme valores, vencimentos e documentos com a escola. Depois de conferida, a dívida entra em cobrança.</p>
                        <x-ui.textarea name="reason" label="Observações (opcional)" rows="2" wire:model="reason" />
                        <div class="flex gap-2"><x-ui.button>Conferida: liberar para cobrança</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('advance')
                    <form wire:submit="advance" class="space-y-4">
                        <h2 class="font-semibold">Encaminhar para {{ Debt::STAGES[$debt->nextStage()] ?? 'a próxima etapa' }}</h2>
                        <p class="text-sm text-muted">Use quando a etapa atual não resolveu. O caso não volta de etapa; negociação e pagamento continuam possíveis.</p>
                        <x-ui.textarea name="reason" label="Por que seguir adiante" rows="2" wire:model="reason" />
                        <div class="flex gap-2"><x-ui.button>Encaminhar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('suspend')
                    <form wire:submit="suspend" class="space-y-4">
                        <h2 class="font-semibold">Suspender cobrança</h2>
                        <p class="text-sm text-muted">Enquanto suspenso, nada de contatos, negociação ou escalonamento: o caso fica em conferência com a escola.</p>
                        <x-ui.select name="suspensionReason" label="Motivo" :options="Debt::SUSPENSION_REASONS" wire:model="suspensionReason" />
                        <x-ui.textarea name="reason" label="Detalhes" rows="2" wire:model="reason" />
                        <div class="flex gap-2"><x-ui.button>Suspender</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('resume')
                    <form wire:submit="resume" class="space-y-4">
                        <h2 class="font-semibold">Retomar cobrança</h2>
                        <p class="text-sm text-muted">Se o pagamento foi confirmado, registre-o em Pagamentos: a dívida é quitada sem precisar retomar.</p>
                        <x-ui.textarea name="reason" label="Resultado da conferência" rows="2" wire:model="reason" />
                        <div class="flex gap-2"><x-ui.button>Retomar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('close')
                    <form wire:submit="close" class="space-y-4">
                        <h2 class="font-semibold">Encerrar caso</h2>
                        <p class="text-sm text-muted">Baixa sem pagamento (ex.: escola retirou a dívida). Dívidas pagas são quitadas pela confirmação do pagamento.</p>
                        <x-ui.textarea name="reason" label="Motivo" rows="2" wire:model="reason" />
                        <div class="flex gap-2"><x-ui.button variant="danger">Encerrar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('assign')
                    <form wire:submit="assign" class="space-y-4">
                        <h2 class="font-semibold">Definir responsável</h2>
                        <x-ui.select name="collectorId" label="Cobrador" :options="$this->collectorOptions()" placeholder="Selecione" wire:model="collectorId" />
                        <x-ui.textarea name="assignNotes" label="Observações" rows="2" wire:model="assignNotes" />
                        <div class="flex gap-2"><x-ui.button>Definir</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('report')
                    <form wire:submit="reportPayment" class="space-y-4">
                        <h2 class="font-semibold">Registrar pagamento</h2>
                        <p class="text-sm text-muted">Fica aguardando conferência até o financeiro confirmar; comprovante sozinho não confirma o pagamento.</p>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-ui.input name="reportAmount" label="Valor pago (R$)" placeholder="1.250,00" inputmode="decimal" wire:model="reportAmount" />
                            <x-ui.input name="reportPaidOn" type="date" label="Data do pagamento" :max="today()->toDateString()" wire:model="reportPaidOn" />
                            <x-ui.select name="reportReceivedBy" label="Recebido por" :options="Payment::RECEIVERS" wire:model="reportReceivedBy" />
                            <x-ui.select name="reportMethod" label="Forma" :options="Payment::METHODS" placeholder="Não informar" wire:model="reportMethod" />
                        </div>
                        <div class="space-y-1.5">
                            <label for="reportEvidence" class="block text-sm font-medium">Comprovante (PDF ou imagem, até 5 MB)</label>
                            <input id="reportEvidence" type="file" wire:model="reportEvidence" accept=".pdf,.jpg,.jpeg,.png,.webp" class="block w-full text-sm text-muted file:mr-3 file:rounded-bt file:border file:border-border file:bg-background file:px-3 file:py-1.5 file:text-foreground">
                            @error('reportEvidence') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Enviar para conferência</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('task')
                    <form wire:submit="scheduleTask" class="space-y-4">
                        <h2 class="font-semibold">Nova tarefa</h2>
                        <x-ui.input name="taskTitle" label="Título" wire:model="taskTitle" />
                        <div class="grid gap-4 sm:grid-cols-3">
                            <x-ui.input name="taskDueAt" type="datetime-local" label="Prazo" wire:model="taskDueAt" />
                            <x-ui.select name="taskPriority" label="Prioridade" :options="CollectionTask::PRIORITIES" wire:model="taskPriority" />
                            <x-ui.select name="taskAssignee" label="Responsável" :options="$this->staffOptions()" wire:model="taskAssignee" />
                        </div>
                        <x-ui.textarea name="taskDescription" label="Descrição" rows="2" wire:model="taskDescription" />
                        <div class="flex gap-2"><x-ui.button>Agendar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break
            @endswitch
        </x-ui.card>
    @endif

    {{-- Tabs --}}
    <div>
        <nav class="mb-4 flex gap-1 overflow-x-auto border-b border-border" aria-label="Seções do caso">
            @foreach ($tabs as $key => $label)
                <button type="button" wire:click="$set('tab', '{{ $key }}')" @class([
                    '-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm',
                    'border-primary font-medium text-foreground' => $tab === $key,
                    'border-transparent text-muted hover:text-foreground' => $tab !== $key,
                ])>{{ $label }}</button>
            @endforeach
        </nav>

        @switch($tab)
            @case('historico')
                @if ($timeline->isEmpty())
                    <p class="text-sm text-muted">Nada registrado ainda.</p>
                @else
                    <ol class="space-y-0 border-l border-border">
                        @foreach ($timeline as $item)
                            <li class="relative pb-5 pl-5" wire:key="tl-{{ $loop->index }}">
                                <span class="absolute -left-[5px] top-1.5 size-2.5 rounded-full {{ $item['kind'] === 'stage' ? 'bg-primary' : 'bg-border' }}"></span>
                                <p class="text-xs text-muted">{{ $item['at']->format('d/m/Y H:i') }}@if ($item['by']) · {{ $item['by'] }}@endif</p>
                                <p class="text-sm font-medium">{{ $item['title'] }}
                                    @if ($item['internal']) <x-ui.badge tone="warning">Interno</x-ui.badge> @endif
                                    @if ($item['url']) <a class="ml-1 text-xs font-normal text-muted hover:text-foreground" href="{{ $item['url'] }}" target="_blank">Evidência</a> @endif
                                </p>
                                @if ($item['detail']) <p class="text-sm text-muted">{{ $item['detail'] }}</p> @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
                @break

            @case('tarefas')
                <x-ui.table :empty="$tasks->isEmpty() ? 'Nenhuma tarefa.' : null">
                    <x-slot:head><tr><x-ui.th>Prazo</x-ui.th><x-ui.th>Tarefa</x-ui.th><x-ui.th>Responsável</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th></x-ui.th></tr></x-slot:head>
                    @foreach ($tasks as $task)
                        <tr wire:key="task-{{ $task->id }}">
                            <x-ui.td class="whitespace-nowrap {{ $task->isPending() && $task->due_at->isPast() ? 'font-medium text-danger' : '' }}">{{ $task->due_at->format('d/m/Y H:i') }}</x-ui.td>
                            <x-ui.td>{{ $task->title }} <p class="text-xs text-muted">{{ $task->description }}</p></x-ui.td>
                            <x-ui.td>{{ $task->assignee?->name }}</x-ui.td>
                            <x-ui.td><x-ui.badge :tone="$task->isPending() ? 'warning' : 'success'">{{ $task->isPending() ? 'Pendente' : 'Concluída' }}</x-ui.badge></x-ui.td>
                            <x-ui.td align="right">@if ($task->isPending())<x-ui.button variant="ghost" type="button" wire:click="completeTask({{ $task->id }})">Concluir</x-ui.button>@endif</x-ui.td>
                        </tr>
                    @endforeach
                </x-ui.table>
                @break

            @case('acordos')
                <livewire:app.debts.tabs.agreements :debt="$debt" :key="'agreements-'.$debt->id" />
                @break

            {{-- Legal tabs: only in $tabs for the legal team; the components re-check it. --}}
            @case('serasa')
                <livewire:app.debts.tabs.serasa :debt="$debt" :key="'serasa-'.$debt->id" />
                @break

            @case('notificacoes')
                <livewire:app.debts.tabs.notices :debt="$debt" :key="'notices-'.$debt->id" />
                @break

            @case('judicial')
                <livewire:app.debts.tabs.judicial :debt="$debt" :key="'judicial-'.$debt->id" />
                @break

            @case('pagamentos')
                <div class="space-y-3">
                    @if ($canReviewPayments && $payments->contains('status', Payment::STATUS_REPORTED))
                        <x-ui.alert>Há pagamentos aguardando conferência. <a class="underline" href="{{ route('app.payments') }}">Conferir em Pagamentos</a></x-ui.alert>
                    @endif
                    <x-ui.table :empty="$payments->isEmpty() ? 'Nenhum pagamento registrado.' : null">
                        <x-slot:head><tr><x-ui.th>Pago em</x-ui.th><x-ui.th>Recebido por</x-ui.th><x-ui.th>Forma</x-ui.th><x-ui.th align="right">Valor</x-ui.th><x-ui.th>Situação</x-ui.th><x-ui.th>Informado por</x-ui.th><x-ui.th></x-ui.th></tr></x-slot:head>
                        @foreach ($payments as $p)
                            <tr wire:key="payment-{{ $p->id }}">
                                <x-ui.td>{{ $p->paid_on->format('d/m/Y') }}</x-ui.td>
                                <x-ui.td>{{ Payment::RECEIVERS[$p->received_by] ?? $p->received_by }}</x-ui.td>
                                <x-ui.td>{{ Payment::METHODS[$p->method] ?? '—' }}</x-ui.td>
                                <x-ui.td align="right">{{ Money::brl($p->amount_cents) }}</x-ui.td>
                                <x-ui.td><x-ui.badge :tone="$p->statusTone()">{{ Payment::STATUSES[$p->status] ?? $p->status }}</x-ui.badge></x-ui.td>
                                <x-ui.td>{{ $p->reporter?->name ?? '—' }}</x-ui.td>
                                <x-ui.td align="right">@if ($p->evidence_path && ($canReviewPayments || $p->reported_by === auth()->id()))<a class="text-muted hover:text-foreground" href="{{ route('payments.evidence', $p) }}" target="_blank">Comprovante</a>@endif</x-ui.td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </div>
                @break

            @case('responsavel')
                <div class="space-y-3">
                    @if ($debt->activeAssignment && $canManage)
                        <x-ui.button variant="secondary" type="button" wire:click="endAssignment" wire:confirm="Deixar o caso sem responsável?">Deixar sem responsável</x-ui.button>
                    @endif
                    <x-ui.table :empty="$assignments->isEmpty() ? 'Nunca teve responsável.' : null">
                        <x-slot:head><tr><x-ui.th>Responsável</x-ui.th><x-ui.th>Desde</x-ui.th><x-ui.th>Até</x-ui.th><x-ui.th>Motivo</x-ui.th><x-ui.th>Por</x-ui.th></tr></x-slot:head>
                        @foreach ($assignments as $assignment)
                            <tr wire:key="assign-{{ $assignment->id }}">
                                <x-ui.td>{{ $assignment->collector?->name }}</x-ui.td>
                                <x-ui.td>{{ $assignment->assigned_at->format('d/m/Y H:i') }}</x-ui.td>
                                <x-ui.td>@if ($assignment->ended_at) {{ $assignment->ended_at->format('d/m/Y H:i') }} @else <x-ui.badge tone="success">Ativa</x-ui.badge> @endif</x-ui.td>
                                <x-ui.td>{{ $assignment->end_reason ?? '—' }}</x-ui.td>
                                <x-ui.td>{{ $assignment->assignedBy?->name ?? '—' }}</x-ui.td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </div>
                @break
        @endswitch
    </div>
</div>
