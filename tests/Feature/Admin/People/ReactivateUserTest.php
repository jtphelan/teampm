<?php

namespace Tests\Feature\Admin\People;

use App\Actions\Admin\People\ReactivateUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReactivateUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_reactivated_user_can_log_in_again(): void
    {
        $client = User::factory()->client()->deactivated()->create();

        app(ReactivateUser::class)->handle(User::factory()->admin()->create(), $client);

        $this->post(route('login.store'), ['email' => $client->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($client);
    }
}
