<x-layouts.guest title="Confirmar senha">
    <form method="POST" action="{{ route('password.confirm.store') }}" class="space-y-4">
        @csrf
        <h1 class="text-lg font-semibold">Confirme sua senha</h1>
        <p class="text-sm text-muted">Esta é uma área protegida. Confirme sua senha para continuar.</p>
        <x-ui.input name="password" type="password" label="Senha" autocomplete="current-password" required autofocus />
        <x-ui.button class="w-full">Confirmar</x-ui.button>
    </form>
</x-layouts.guest>
