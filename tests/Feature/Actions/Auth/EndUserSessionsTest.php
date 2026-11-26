<?php

namespace Tests\Feature\Actions\Auth;

use App\Actions\Auth\EndUserSessions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EndUserSessionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_deletes_every_session_of_the_user_and_rotates_the_remember_token(): void
    {
        $user = User::factory()->create(['remember_token' => 'old-remember-token']);
        $bystander = User::factory()->create();
        $this->storeSession('laptop', $user);
        $this->storeSession('phone', $user);
        $this->storeSession('bystander', $bystander);

        app(EndUserSessions::class)->handle($user);

        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'bystander']);
        $this->assertNotSame('old-remember-token', $user->refresh()->remember_token);
    }

    public function test_keeps_the_excepted_session(): void
    {
        $user = User::factory()->create();
        $this->storeSession('this-device', $user);
        $this->storeSession('other-device', $user);

        app(EndUserSessions::class)->handle($user, exceptSessionId: 'this-device');

        $this->assertDatabaseHas('sessions', ['id' => 'this-device']);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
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
