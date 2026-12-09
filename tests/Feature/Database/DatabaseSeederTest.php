<?php

namespace Tests\Feature\Database;

use App\Enums\ActivityType;
use App\Models\Activity;
use App\Models\User;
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

    public function test_seeds_a_history_for_the_activity_feed_with_changes_from_each_side(): void
    {
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();

        $client = User::query()->where('email', 'client@teampm.test')->sole();
        $sub = User::query()->where('email', 'sub@teampm.test')->sole();

        foreach ([ActivityType::TaskListCreated, ActivityType::TaskCreated, ActivityType::CommentPosted, ActivityType::TimeLogged] as $type) {
            $this->assertTrue(Activity::query()->where('type', $type)->exists(), "No {$type->value} activity was seeded.");
        }

        $this->assertTrue(Activity::query()->where('actor_id', $sub->id)->where('type', ActivityType::TaskStatusChanged)->exists());
        $this->assertTrue(Activity::query()->where('actor_id', $client->id)->where('type', ActivityType::TaskPriorityChanged)->exists());
        $this->assertTrue(Activity::query()->visibleTo($client)->where('actor_id', $sub->id)->exists());
    }
}
