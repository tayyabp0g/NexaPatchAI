<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_seeding_requires_a_configured_password(): void
    {
        config([
            'nexapatch.seed_demo_users' => true,
            'nexapatch.seed_demo_password' => '',
        ]);

        $this->expectException(RuntimeException::class);
        $this->seed(DatabaseSeeder::class);
    }

    public function test_demo_seeding_uses_the_configured_password(): void
    {
        config([
            'nexapatch.seed_demo_users' => true,
            'nexapatch.seed_demo_password' => 'LocalDemoPassword!123',
        ]);

        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@nexapatch.test')->firstOrFail();
        $this->assertTrue(Hash::check('LocalDemoPassword!123', $admin->password));
    }
}
