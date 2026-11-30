<x-layouts.guest title="Recuperar senha">
    <form method="POST" action="{{ route('password.email') }}" class="space-y-4">
        @csrf
        <h1 class="text-lg font-semibold">Recuperar senha</h1>
        <p class="text-sm text-muted">Informe seu e-mail e enviaremos um link para criar uma nova senha.</p>

        @if (session('status'))
            <x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>
        @endif

        <x-ui.input name="email" type="email" label="E-mail" autocomplete="username" required autofocus />
        <x-ui.button class="w-full">Enviar link</x-ui.button>

        <p class="text-center text-sm">
            <a href="{{ route('login') }}" class="text-muted underline hover:text-foreground">Voltar para o login</a>
        </p>
    </form>
</x-layouts.guest>
