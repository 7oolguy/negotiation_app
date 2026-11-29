@php
    use App\Models\ExtrajudicialNotice;

    $methods = config('legal.delivery_methods');
    $fileInput = 'block w-full text-sm text-muted file:mr-3 file:rounded-bt file:border file:border-border file:bg-background file:px-3 file:py-1.5 file:text-foreground';
@endphp

<div class="space-y-4">
    @if ($flash)
        <x-ui.alert :tone="$flash['tone']">{{ $flash['message'] }}</x-ui.alert>
    @endif

    @if ($form === 'draft')
        <x-ui.card class="max-w-2xl">
            <form wire:submit="draft" class="space-y-4">
                <h2 class="font-semibold">Nova notificação</h2>
                @include('livewire.app.debts.tabs.partials.notice-checklist')
                <x-ui.textarea name="notes" label="Observações" rows="2" wire:model="notes" />
                <div class="flex gap-2"><x-ui.button>Criar rascunho</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
            </form>
        </x-ui.card>
    @else
        <x-ui.button type="button" wire:click="show('draft')">Nova notificação</x-ui.button>
    @endif

    <x-ui.table :empty="$notices->isEmpty() ? 'Sem notificações.' : null">
        <x-slot:head>
            <tr><x-ui.th>Criada</x-ui.th><x-ui.th>Status</x-ui.th><x-ui.th>Documentos</x-ui.th><x-ui.th>Envio</x-ui.th><x-ui.th>Enviada</x-ui.th><x-ui.th>Prazo resposta</x-ui.th><x-ui.th>Resposta / notas</x-ui.th><x-ui.th></x-ui.th></tr>
        </x-slot:head>
        @foreach ($notices as $n)
            @php
                $missing = $n->missingDocuments();
                $awaiting = in_array($n->status, ExtrajudicialNotice::AWAITING_RESPONSE, true);
                $missingList = implode('; ', $missing);
            @endphp
            <tr wire:key="notice-{{ $n->id }}">
                <x-ui.td class="whitespace-nowrap">{{ $n->created_at->format('d/m/Y') }}</x-ui.td>
                <x-ui.td>
                    <x-ui.badge :tone="match ($n->status) { ExtrajudicialNotice::STATUS_SENT, ExtrajudicialNotice::STATUS_DELIVERED => 'warning', ExtrajudicialNotice::STATUS_RESPONDED => 'success', ExtrajudicialNotice::STATUS_RETURNED => 'danger', default => 'neutral' }">
                        {{ ExtrajudicialNotice::STATUSES[$n->status] ?? $n->status }}
                    </x-ui.badge>
                </x-ui.td>
                <x-ui.td :title="$missingList">{{ $missing ? count($missing).' pendente(s)' : 'Completo' }}</x-ui.td>
                <x-ui.td>{{ $methods[$n->delivery_method] ?? '—' }} @if ($n->tracking_code) <p class="text-xs text-muted">{{ $n->tracking_code }}</p> @endif</x-ui.td>
                <x-ui.td class="whitespace-nowrap">{{ $n->sent_on?->format('d/m/Y') ?? '—' }}</x-ui.td>
                <x-ui.td @class(['whitespace-nowrap', 'font-medium text-danger' => $awaiting && $n->response_deadline?->isPast()])>{{ $n->response_deadline?->format('d/m/Y') ?? '—' }}</x-ui.td>
                <x-ui.td class="whitespace-pre-line">{{ $n->response_notes ?? $n->notes ?? '—' }}</x-ui.td>
                <x-ui.td align="right" class="space-x-1 whitespace-nowrap">
                    @if ($n->notice_path)
                        <a class="text-sm text-muted hover:text-foreground" href="{{ route('legal.notice-document', $n) }}" target="_blank">Notificação</a>
                    @endif
                    @if ($n->status === ExtrajudicialNotice::STATUS_DRAFT)
                        <x-ui.button variant="ghost" type="button" wire:click="show('checklist:{{ $n->id }}')">Checklist</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('send:{{ $n->id }}')">Registrar envio</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('cancel:{{ $n->id }}')">Cancelar</x-ui.button>
                    @endif
                    @if ($n->status === ExtrajudicialNotice::STATUS_SENT)
                        <x-ui.button variant="ghost" type="button" wire:click="show('delivered:{{ $n->id }}')">Entregue</x-ui.button>
                        <x-ui.button variant="ghost" type="button" wire:click="show('returned:{{ $n->id }}')">Devolvida</x-ui.button>
                    @endif
                    @if ($awaiting)
                        <x-ui.button variant="ghost" type="button" wire:click="show('response:{{ $n->id }}')">Registrar resposta</x-ui.button>
                    @endif
                </x-ui.td>
            </tr>
            @if ($form && str_ends_with($form, ':'.$n->id))
                @php [$action] = explode(':', $form); @endphp
                <tr wire:key="notice-form-{{ $n->id }}"><td colspan="8" class="bg-surface px-4 py-4">
                    @switch($action)
                        @case('checklist')
                            <form wire:submit="saveChecklist({{ $n->id }})" class="max-w-xl space-y-3">
                                @include('livewire.app.debts.tabs.partials.notice-checklist')
                                <div class="flex gap-2"><x-ui.button>Salvar checklist</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                        @case('send')
                            <form wire:submit="send({{ $n->id }})" class="max-w-xl space-y-3">
                                <p class="text-sm text-muted">O texto da notificação é de responsabilidade do jurídico: anexe o documento efetivamente enviado.</p>
                                <div class="space-y-1.5">
                                    <label for="document" class="block text-sm font-medium">Notificação enviada (obrigatória, disco privado)</label>
                                    <input id="document" type="file" wire:model="document" class="{{ $fileInput }}">
                                    @error('document') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                                </div>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <x-ui.select name="deliveryMethod" label="Meio de envio" :options="$methods" placeholder="Selecione" wire:model="deliveryMethod" />
                                    <x-ui.input name="trackingCode" label="Código de rastreio / protocolo" wire:model="trackingCode" />
                                    <x-ui.input name="date" type="date" label="Data do envio" :max="today()->toDateString()" wire:model="date" />
                                    <x-ui.input name="responseDeadline" type="date" label="Prazo para resposta" wire:model="responseDeadline" />
                                </div>
                                <div class="flex gap-2"><x-ui.button wire:loading.attr="disabled">Registrar envio</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                        @case('delivered')
                            <form wire:submit="markDelivered({{ $n->id }})" class="max-w-xl space-y-3">
                                <x-ui.input name="date" type="date" label="Data da entrega" :max="today()->toDateString()" wire:model="date" />
                                <div class="flex gap-2"><x-ui.button>Registrar entrega</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                        @case('returned')
                            <form wire:submit="markReturned({{ $n->id }})" class="max-w-xl space-y-3">
                                <x-ui.textarea name="notes" label="Motivo da devolução" rows="2" wire:model="notes" />
                                <div class="flex gap-2"><x-ui.button variant="danger">Registrar devolução</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                        @case('response')
                            <form wire:submit="registerResponse({{ $n->id }})" class="max-w-xl space-y-3">
                                <x-ui.input name="date" type="date" label="Data da resposta" :max="today()->toDateString()" wire:model="date" />
                                <x-ui.textarea name="notes" label="Resposta" wire:model="notes" />
                                <div class="flex gap-2"><x-ui.button>Registrar resposta</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Cancelar</x-ui.button></div>
                            </form>
                            @break
                        @case('cancel')
                            <form wire:submit="cancel({{ $n->id }})" class="max-w-xl space-y-3">
                                <x-ui.textarea name="notes" label="Motivo do cancelamento" rows="2" wire:model="notes" />
                                <div class="flex gap-2"><x-ui.button variant="danger">Cancelar rascunho</x-ui.button><x-ui.button variant="ghost" type="button" wire:click="$set('form', null)">Voltar</x-ui.button></div>
                            </form>
                            @break
                    @endswitch
                </td></tr>
            @endif
        @endforeach
    </x-ui.table>
</div>
