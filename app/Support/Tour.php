<?php

namespace App\Support;

/**
 * Guided tour of the current page (config/tours.php, keyed by route name).
 * The browser drops steps whose data-tour element is missing, so role
 * filtering comes from the views themselves.
 */
class Tour
{
    /** Closing step of every tour: where to reopen it. */
    public const BUTTON_STEP = ['el' => 'layout.tour', 'title' => 'Rever este tour', 'text' => 'Clique aqui quando quiser ver este tour de novo. Cada tela tem o seu.'];

    /** @return list<array{el: string|null, title: string, text: string}>|null */
    public static function steps(?string $page): ?array
    {
        // Route names contain dots, so read the array directly (config() would treat them as nesting).
        $steps = $page ? (config('tours')[$page] ?? null) : null;

        return $steps ? [...$steps, self::BUTTON_STEP] : null;
    }

    public static function exists(string $page): bool
    {
        return is_array(config('tours')[$page] ?? null);
    }
}
