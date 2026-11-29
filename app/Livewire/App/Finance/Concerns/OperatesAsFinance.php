<?php

namespace App\Livewire\App\Finance\Concerns;

use App\Models\User;
use DomainException;

/**
 * Plumbing shared by the finance queues: one inline form open at a time and
 * service refusals (DomainException) shown on the page. Access is checked in
 * each component's boot(), which runs on every request (Livewire state is
 * client-controlled); the services re-check the finance role themselves.
 */
trait OperatesAsFinance
{
    /** @var array{tone: string, message: string}|null */
    public ?array $flash = null;

    /** Open form: "{action}" or "{action}:{id}" for a row action; null when closed. */
    public ?string $form = null;

    public function show(string $form): void
    {
        $this->form = $form;
        $this->flash = null;
        $this->resetValidation();
        $this->prefill();
    }

    /** Per-page defaults when a form opens (e.g. amounts prefilled from the record). */
    protected function prefill(): void {}

    /** Id of the row whose form is open ("attribute:12" => 12). */
    protected function formId(): int
    {
        return (int) explode(':', $this->form.':')[1];
    }

    protected function user(): User
    {
        return auth()->user();
    }

    /** Run a domain call; on success close the form and flash $success. */
    protected function attempt(callable $call, string $success): bool
    {
        try {
            $call();
        } catch (DomainException $e) {
            $this->flash = ['tone' => 'danger', 'message' => $e->getMessage()];

            return false;
        }

        $this->form = null;
        $this->flash = ['tone' => 'success', 'message' => $success];

        return true;
    }

    /** Cents as typed money ("1.234,56") to prefill reais inputs; users never type cents. */
    protected static function reais(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.');
    }
}
