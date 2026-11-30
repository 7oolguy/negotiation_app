{{-- Open stage form for $case, when $form targets it (RunsJudicialStages). --}}
@if ($form && str_ends_with($form, ':'.$case->id))
    @php [$action] = explode(':', $form); @endphp
    @switch($action)
        @case('approve-filing')
        @case('not-file')
            <form wire:submit="decideReview({{ $case->id }}, {{ $action === 'approve-filing' ? 'true' : 'false' }})" class="max-w-xl space-y-3">
                <h3 class="font-semibold">{{ $action === 'approve-filing' ? 'Aprovar ajuizamento' : 'Não ajuizar' }}</h3>
                <x-ui.textarea name="stageNotes" label="Fundamentação" wire:model="stageNotes" />
                <div class="flex gap-2"><x-ui.button>Registrar decisão</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
            @break
        @case('filing')
            <form wire:submit="registerFiling({{ $case->id }})" class="max-w-xl space-y-3">
                <h3 class="font-semibold">Registrar ajuizamento</h3>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.input name="lawyerName" label="Advogado" wire:model="lawyerName" />
                    <x-ui.input name="lawyerOab" label="OAB" wire:model="lawyerOab" />
                    <x-ui.input name="court" label="Vara / tribunal" wire:model="court" />
                    <x-ui.input name="caseNumber" label="Número do processo" wire:model="caseNumber" />
                    <x-ui.input name="stageDate" type="date" label="Data do ajuizamento" :max="today()->toDateString()" wire:model="stageDate" />
                </div>
                <div class="flex gap-2"><x-ui.button variant="danger">Registrar ajuizamento</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
            @break
        @case('close')
            <form wire:submit="closeCase({{ $case->id }})" class="max-w-xl space-y-3">
                <h3 class="font-semibold">Encerrar caso</h3>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.input name="outcome" label="Desfecho" placeholder="Ex.: sentença, acordo judicial, desistência" wire:model="outcome" />
                    <x-ui.input name="stageDate" type="date" label="Data de encerramento" :max="today()->toDateString()" wire:model="stageDate" />
                </div>
                <x-ui.textarea name="stageNotes" label="Notas" rows="2" wire:model="stageNotes" />
                <div class="flex gap-2"><x-ui.button>Encerrar</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
            @break
    @endswitch
@endif
