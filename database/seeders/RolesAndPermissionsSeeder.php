<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Baseline Shield permissions per role, so a fresh deploy works without
 * clicking through the Shield UI. Based on the roles in
 * BOMTRATO_AGENT_CONTEXT.md §4.
 *
 * Only Shield-only checks are listed here. Collection actions, tasks,
 * debt assignments, finance and legal screens authorize by role in their
 * policies/services and need no entry.
 *
 * Additive and idempotent: re-running grants missing permissions but never
 * revokes ones an admin added later through the Shield UI.
 * super_admin gets everything in DatabaseSeeder (after shield:generate).
 */
class RolesAndPermissionsSeeder extends Seeder
{
    private const READ = ['ViewAny', 'View'];

    private const MANAGE = ['ViewAny', 'View', 'Create', 'Update', 'Delete'];

    /** @var array<string, array<string, list<string>>> role => model => actions */
    public const MATRIX = [
        // Oversees schools, portfolios, team and approvals; manages users (not roles) and receivables.
        'manager' => [
            'LegalEntity' => self::MANAGE, 'School' => self::MANAGE, 'Student' => self::MANAGE,
            'Guardian' => self::MANAGE, 'Debt' => self::MANAGE, 'User' => self::MANAGE,
            'CommercialContract' => self::READ, // contract versions are a superadmin task
        ],
        // Works assigned cases: needs the debt and who to contact.
        'collector' => [
            'Debt' => self::READ, 'Student' => self::READ, 'Guardian' => self::READ,
        ],
        // Escalates cases from the debt view.
        'legal' => [
            'Debt' => self::READ, 'Student' => self::READ, 'Guardian' => self::READ,
        ],
        // Reconciliation, commission and invoices per school and contract.
        'finance' => [
            'Debt' => self::READ, 'Student' => self::READ, 'Guardian' => self::READ,
            'School' => self::READ, 'LegalEntity' => self::READ, 'CommercialContract' => self::READ,
        ],
        // Read-only portal; policies scope every record to the user's schools.
        'school_viewer' => [
            'Debt' => self::READ, 'School' => self::READ,
        ],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::MATRIX as $roleName => $models) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);

            $names = collect($models)
                ->flatMap(fn (array $actions, string $model) => array_map(fn (string $action): string => "{$action}:{$model}", $actions))
                ->each(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']))
                ->all();

            $role->givePermissionTo($names);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
