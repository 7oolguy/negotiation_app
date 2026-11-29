<x-layouts.guest title="Nova senha">
    <form method="POST" action="{{ route('password.update') }}" class="space-y-4">
        @csrf
        <h1 class="text-lg font-semibold">Criar nova senha</h1>
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <x-ui.input name="email" type="email" label="E-mail" :value="$request->email" autocomplete="username" required />
        <x-ui.input name="password" type="password" label="Nova senha" autocomplete="new-password" required />
        <x-ui.input name="password_confirmation" type="password" label="Confirmar nova senha" autocomplete="new-password" required />

        <x-ui.button class="w-full">Salvar nova senha</x-ui.button>
    </form>
</x-layouts.guest>
