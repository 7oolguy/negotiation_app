<?php

namespace App\Livewire\App\Debts\Concerns;

use App\Models\Debt;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Livewire\Attributes\On;

/**
 * Shared by the case page and its tabs: access re-checked on every request
 * (Livewire state is client-controlled), service calls with rule violations
 * shown as a message, and a "debt-updated" event so siblings refresh.
 */
trait OperatesOnDebt
{
    public Debt $debt;

    /** @var array{tone: string, message: string}|null */
    public ?array $flash = null;

    public function mountOperatesOnDebt(Debt $debt): void
    {
        $this->debt = $debt;
        $this->authorizeDebt();
    }

    public function hydrateOperatesOnDebt(): void
    {
        $this->authorizeDebt();
    }

    #[On('debt-updated')]
    public function refreshDebt(): void
    {
        $this->debt->refresh();
    }

    protected function authorizeDebt(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && ! $user->isSchoolScoped(), 403);
        Gate::authorize('view', $this->debt);
    }

    protected function user(): User
    {
        return auth()->user();
    }

    /** Run a domain call; on success flash $success, reset $resetFields and notify the page. */
    protected function attempt(callable $call, string $success, array $resetFields = []): bool
    {
        try {
            $call();
        } catch (DomainException|InvalidArgumentException $e) {
            $this->flash = ['tone' => 'danger', 'message' => $e->getMessage()];

            return false;
        }

        $resetFields && $this->reset($resetFields);
        $this->flash = ['tone' => 'success', 'message' => $success];
        $this->debt->refresh();
        $this->dispatch('debt-updated');

        return true;
    }
}
