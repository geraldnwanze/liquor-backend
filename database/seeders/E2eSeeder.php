<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The data the storefront's browser tests expect. They run it against a throwaway database they create themselves;
 * the sign-in below is public, so it refuses to run in production.
 */
class E2eSeeder extends Seeder
{
    public const STAFF_EMAIL = 'e2e-staff@example.test';

    public const STAFF_PASSWORD = 'e2e-Staff-Password-1';

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('E2eSeeder creates a super administrator with a known password. Never run it in production.');
        }

        $this->call([RolesAndPermissionsSeeder::class, DemoCatalogSeeder::class, DemoDeliverySeeder::class]);

        $staff = User::create(['name' => 'Browser Test Staff', 'email' => self::STAFF_EMAIL, 'password' => self::STAFF_PASSWORD]);
        $staff->forceFill(['is_active' => true])->save();
        $staff->roles()->attach(Role::where('slug', 'super-admin')->firstOrFail());
    }
}
