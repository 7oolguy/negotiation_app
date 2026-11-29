<?php

namespace App\Support;

use App\Models\User;

/**
 * Sidebar of the staff area. Each desk is added here as it moves out of
 * Filament (one place to see what exists and who sees it).
 */
class StaffNavigation
{
    /** @return list<array{label: string, url: string, active: bool}> */
    public static function for(User $user): array
    {
        $items = [
            ['label' => 'Início', 'route' => 'app.dashboard', 'visible' => true],
        ];

        return collect($items)
            ->filter(fn (array $item): bool => $item['visible'])
            ->map(fn (array $item): array => [
                'label' => $item['label'],
                'url' => route($item['route']),
                'active' => request()->routeIs($item['route']),
            ])
            ->values()
            ->all();
    }
}
