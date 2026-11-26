<?php

namespace Tests\Feature\Database;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_refuses_to_seed_the_demo_accounts_in_production(): void
    {
        $this->app['env'] = 'production';

        try {
            $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();

            $this->fail('The demo seeder ran in production.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('never runs in production', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('companies', 0);
    }

    public function test_seeds_the_demo_accounts_outside_production(): void
    {
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();

        $this->assertDatabaseHas('users', ['email' => 'admin@teampm.test']);
        $this->assertDatabaseHas('users', ['email' => 'client@teampm.test']);
        $this->assertDatabaseHas('users', ['email' => 'sub@teampm.test']);
    }
}
