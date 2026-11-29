<x-layouts.guest title="Entrar">
    <form method="POST" action="{{ route('login') }}" class="space-y-4">
        @csrf
        <h1 class="text-lg font-semibold">Entrar</h1>

        @if (session('status'))
            <x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>
        @endif

        <x-ui.input name="email" type="email" label="E-mail" autocomplete="username" required autofocus />
        <x-ui.input name="password" type="password" label="Senha" autocomplete="current-password" required />

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="remember" class="size-4 rounded border-border accent-primary">
            Manter conectado
        </label>

        <x-ui.button class="w-full">Entrar</x-ui.button>

        <p class="text-center text-sm">
            <a href="{{ route('password.request') }}" class="text-muted underline hover:text-foreground">Esqueci minha senha</a>
        </p>
    </form>
</x-layouts.guest>
