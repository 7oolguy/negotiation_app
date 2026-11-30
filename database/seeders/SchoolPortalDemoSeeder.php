<?php

namespace Database\Seeders;

use App\Models\School;
use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

/**
 * Local demo login for the school portal (/portal). WebAppDemoSeeder also
 * creates this user together with data for every area. Not part of
 * DatabaseSeeder; run explicitly: php artisan db:seed --class=SchoolPortalDemoSeeder
 * Credentials (local only): escola@bomtrato.test / password
 */
class SchoolPortalDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $school = School::orderBy('id')->firstOrFail();

        $user = User::firstOrCreate(
            ['email' => 'escola@bomtrato.test'],
            ['name' => 'Escola Demo', 'password' => 'password', 'email_verified_at' => now()],
        );

        $user->assignRole(Role::firstOrCreate(['name' => 'school_viewer']));
        $user->schools()->syncWithoutDetaching([$school->id]);
    }
}
