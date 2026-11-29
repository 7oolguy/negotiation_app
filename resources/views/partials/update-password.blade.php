{{-- Password change form (Fortify updatePasswords), shared by /app and /portal account pages. --}}
<x-ui.card title="Alterar senha" class="max-w-lg">
    @if (session('status') === 'password-updated')
        <x-ui.alert tone="success" class="mb-4">Senha alterada.</x-ui.alert>
    @endif

    <form method="POST" action="{{ route('user-password.update') }}" class="space-y-4">
        @csrf
        @method('PUT')
        <x-ui.input name="current_password" type="password" label="Senha atual" bag="updatePassword" autocomplete="current-password" required />
        <x-ui.input name="password" type="password" label="Nova senha" bag="updatePassword" autocomplete="new-password" required />
        <x-ui.input name="password_confirmation" type="password" label="Confirmar nova senha" bag="updatePassword" autocomplete="new-password" required />
        <x-ui.button>Salvar</x-ui.button>
    </form>
</x-ui.card>
