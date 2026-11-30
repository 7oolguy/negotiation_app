@php use App\Support\Money; @endphp

<div class="space-y-8">
    <p class="text-sm text-muted" data-tour="portal-home.schools">{{ auth()->user()->schools()->orderBy('name')->pluck('name')->join(' · ') }}</p>

    <div class="grid gap-4 sm:grid-cols-3" data-tour="portal-home.metrics">
        <x-ui.stat label="Em aberto" :value="Money::brl($metrics['open_cents'])" :hint="$metrics['debts_in_collection'].' dívidas em acompanhamento'" />
        <x-ui.stat label="Em acordo (a receber)" :value="Money::brl($metrics['agreement_open_cents'])" :hint="$metrics['active_agreements'].' acordos vigentes'" />
        <x-ui.stat label="Recebido (confirmado)" :value="Money::brl($metrics['recovered_cents'])" :hint="Money::brl($metrics['recovered_month_cents']).' neste mês'" tone="success" />
    </div>
    <p class="text-sm text-muted">Valores em acordo ainda não são dinheiro recebido. Só o recebido é confirmado.</p>

    <div class="flex flex-wrap gap-3" data-tour="portal-home.shortcuts">
        <x-ui.button :href="route('portal.debts.index')">Ver dívidas</x-ui.button>
        <x-ui.button variant="secondary" :href="route('portal.statement')">Prestação de contas</x-ui.button>
        <x-ui.button variant="secondary" :href="route('portal.invoices.index')">Faturas de comissão</x-ui.button>
    </div>
</div>
