@php
    use App\Support\Money;
    use App\Livewire\App\Debts\Show;
    use App\Models\CollectionAction;
    use App\Models\CollectionTask;
    use App\Models\Debt;
    use App\Models\Payment;
    use App\Support\DebtPresenter;

    $closed = in_array($debt->status, [Debt::STATUS_SETTLED, Debt::STATUS_WRITTEN_OFF], true);
@endphp

<div class="space-y-8">
    <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('app.debts.index') }}" class="text-sm text-muted hover:text-foreground">← Voltar</a>

    {{-- Summary --}}
    <x-ui.card>
        <dl class="grid gap-4 sm:grid-cols-4">
            <div><dt class="text-sm text-muted">Aluno</dt><dd class="font-medium">{{ $debt->student?->name }}</dd></div>
            <div><dt class="text-sm text-muted">Escola</dt><dd class="font-medium">{{ $debt->school?->name }}</dd></div>
            <div><dt class="text-sm text-muted">Referência</dt><dd class="font-medium">{{ $debt->external_reference ?? '—' }}</dd></div>
            <div><dt class="text-sm text-muted">Cobrador</dt><dd class="font-medium">{{ $debt->activeAssignment?->collector?->name ?? 'Sem atribuição' }}</dd></div>
            <div>
                <dt class="text-sm text-muted">Status</dt>
                <dd><x-ui.badge :tone="DebtPresenter::statusTone($debt->status)">{{ DebtPresenter::statusLabel($debt->status) }}</x-ui.badge></dd>
                @if ($hold = DebtPresenter::holdLabel($debt)) <dd class="mt-1 text-xs text-warning">{{ $hold }}</dd> @endif
            </div>
            <div>
                <dt class="text-sm text-muted">Valor original</dt>
                <dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($debt->totalAmountCents()) }}</dd>
                <dd class="text-xs text-muted tabular-nums">Principal {{ Money::brl((int) $debt->principal_cents) }} · juros {{ Money::brl((int) $debt->interest_cents) }} · multa {{ Money::brl((int) $debt->fine_cents) }} · correção {{ Money::brl((int) $debt->correction_cents) }}</dd>
            </div>
            <div><dt class="text-sm text-muted">Recebido</dt><dd class="font-heading text-lg font-bold tabular-nums text-success">{{ Money::brl((int) $debt->paymentAllocations()->sum('amount_cents')) }}</dd></div>
            <div><dt class="text-sm text-muted">Saldo em aberto</dt><dd class="font-heading text-lg font-bold tabular-nums">{{ Money::brl($closed ? 0 : $debt->remainingCents()) }}</dd></div>
        </dl>
    </x-ui.card>

    {{-- Case actions --}}
    <div class="flex flex-wrap gap-2">
        <x-ui.button type="button" wire:click="open('log')">Registrar ação</x-ui.button>
        @if ($nextStatuses)
            <x-ui.button variant="secondary" type="button" wire:click="open('status')">Avançar status</x-ui.button>
        @endif
        <x-ui.button variant="secondary" type="button" wire:click="open('hold')">Retenções</x-ui.button>
        @if ($canAssign)
            <x-ui.button variant="secondary" type="button" wire:click="open('assign')">Atribuir cobrador</x-ui.button>
        @endif
        <x-ui.button variant="secondary" type="button" wire:click="open('task')">Nova tarefa</x-ui.button>
        <x-ui.button variant="secondary" type="button" wire:click="open('report')">Registrar pagamento</x-ui.button>
    </div>

    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($panel)
        <x-ui.card class="max-w-2xl" wire:key="panel-{{ $panel }}">
            @switch($panel)
                @case('log')
                    <form wire:submit="logAction" class="space-y-4">
                        <h2 class="font-semibold">Registrar ação de cobrança</h2>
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

                @case('status')
                    <form wire:submit="moveStatus" class="space-y-4">
                        <h2 class="font-semibold">Avançar status</h2>
                        <x-ui.select name="targetStatus" label="Novo status" :options="$nextStatuses" placeholder="Selecione" wire:model="targetStatus" />
                        <x-ui.textarea name="statusReason" label="Justificativa" rows="2" wire:model="statusReason" />
                        <div class="flex gap-2"><x-ui.button>Salvar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('hold')
                    <form wire:submit="hold" class="space-y-4">
                        <h2 class="font-semibold">Retenções</h2>
                        <p class="text-sm text-muted">Uma retenção ativa pausa a cobrança: sem negociação nem escalonamento até ser liberada.</p>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-ui.select name="holdType" label="Retenção" :options="Show::HOLDS" placeholder="Selecione" wire:model="holdType" />
                            <x-ui.select name="holdOperation" label="Ação" :options="['place' => 'Ativar (pausar cobrança)', 'release' => 'Liberar']" wire:model="holdOperation" />
                        </div>
                        <x-ui.textarea name="holdReason" label="Motivo" rows="2" wire:model="holdReason" />
                        <div class="flex gap-2"><x-ui.button>Salvar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
                    </form>
                    @break

                @case('assign')
                    <form wire:submit="assign" class="space-y-4">
                        <h2 class="font-semibold">Atribuir cobrador</h2>
                        <x-ui.select name="collectorId" label="Cobrador" :options="$this->collectorOptions()" placeholder="Selecione" wire:model="collectorId" />
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="activateIfReady" class="size-4 accent-primary"> Iniciar cobrança ativa se estiver "Pronta para Cobrança"</label>
                        <x-ui.textarea name="assignNotes" label="Observações" rows="2" wire:model="assignNotes" />
                        <div class="flex gap-2"><x-ui.button>Atribuir</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('panel', null)">Cancelar</x-ui.button></div>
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
                <x-ui.table :empty="$actions->isEmpty() ? 'Nenhuma ação registrada.' : null">
                    <x-slot:head><tr><x-ui.th>Data</x-ui.th><x-ui.th>Canal</x-ui.th><x-ui.th>Resultado</x-ui.th><x-ui.th>Observação</x-ui.th><x-ui.th>Por</x-ui.th><x-ui.th></x-ui.th></tr></x-slot:head>
                    @foreach ($actions as $action)
                        <tr wire:key="action-{{ $action->id }}">
                            <x-ui.td class="whitespace-nowrap">{{ $action->acted_at->format('d/m/Y H:i') }}</x-ui.td>
                            <x-ui.td>{{ CollectionAction::CHANNELS[$action->channel] ?? $action->channel }}
                                @if ($action->is_internal) <x-ui.badge tone="warning">Interna</x-ui.badge> @endif</x-ui.td>
                            <x-ui.td>{{ CollectionAction::OUTCOMES[$action->outcome] ?? $action->outcome }}</x-ui.td>
                            <x-ui.td>{{ $action->notes ?? '—' }}</x-ui.td>
                            <x-ui.td>{{ $action->user?->name ?? 'Sistema' }}</x-ui.td>
                            <x-ui.td align="right">@if ($action->evidence_path)<a class="text-muted hover:text-foreground" href="{{ route('collection-actions.evidence', $action) }}" target="_blank">Evidência</a>@endif</x-ui.td>
                        </tr>
                    @endforeach
                </x-ui.table>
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

            @case('atribuicoes')
                <div class="space-y-3">
                    @if ($debt->activeAssignment && $canAssign)
                        <x-ui.button variant="secondary" type="button" wire:click="endAssignment" wire:confirm="Encerrar a atribuição atual?">Encerrar atribuição atual</x-ui.button>
                    @endif
                    <x-ui.table :empty="$assignments->isEmpty() ? 'Nunca atribuída.' : null">
                        <x-slot:head><tr><x-ui.th>Cobrador</x-ui.th><x-ui.th>Desde</x-ui.th><x-ui.th>Até</x-ui.th><x-ui.th>Motivo</x-ui.th><x-ui.th>Por</x-ui.th></tr></x-slot:head>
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
