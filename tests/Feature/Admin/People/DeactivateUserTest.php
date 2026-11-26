<?php

namespace Tests\Feature\Admin\People;

use App\Actions\Admin\People\DeactivateUser;
use App\Models\Timer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\TestCase;

class DeactivateUserTest extends TestCase
{
    use InteractsWithActions, RefreshDatabase;

    public function test_deactivation_ends_sessions_invalidates_reply_addresses_and_records_the_running_timer(): void
    {
        $this->freezeTime();
        $subcontractor = User::factory()->subcontractor()->create(['reply_token_version' => 3]);
        $bystander = User::factory()->subcontractor()->create();
        $this->storeSession('sub-session', $subcontractor);
        $this->storeSession('bystander-session', $bystander);
        $timer = Timer::factory()->for($subcontractor)->create(['started_at' => now()->subMinutes(45)]);

        app(DeactivateUser::class)->handle(User::factory()->admin()->create(), $subcontractor);

        $this->assertDatabaseHas('users', ['id' => $subcontractor->id, 'deactivated_at' => now(), 'reply_token_version' => 4]);
        $this->assertDatabaseMissing('sessions', ['id' => 'sub-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'bystander-session']);
        $this->assertModelMissing($timer);
        $this->assertDatabaseHas('time_entries', ['user_id' => $subcontractor->id, 'task_id' => $timer->task_id, 'minutes' => 45]);
    }

    public function test_a_deactivated_user_can_no_longer_log_in(): void
    {
        $client = User::factory()->client()->create();

        app(DeactivateUser::class)->handle(User::factory()->admin()->create(), $client);

        $this->post(route('login.store'), ['email' => $client->email, 'password' => 'password']);

        $this->assertGuest();
    }

    public function test_forbids_an_admin_from_deactivating_themselves(): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertDeniedAsForbidden(fn () => app(DeactivateUser::class)->handle($admin, $admin));
        $this->assertTrue($admin->fresh()?->isActive());
    }

    public function test_deactivating_a_deactivated_user_changes_nothing(): void
    {
        $client = User::factory()->client()->deactivated()->create(['reply_token_version' => 2]);

        app(DeactivateUser::class)->handle(User::factory()->admin()->create(), $client);

        $this->assertSame(2, $client->fresh()?->reply_token_version);
    }

    private function storeSession(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);
    }
}
