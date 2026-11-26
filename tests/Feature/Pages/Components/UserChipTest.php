<?php

namespace Tests\Feature\Pages\Components;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserChipTest extends TestCase
{
    use RefreshDatabase;

    public function test_subcontractors_see_client_people_masked_as_client(): void
    {
        $client = User::factory()->client()->create(['name' => 'Zelda Quokka', 'email' => 'zelda@example.test']);
        $sub = User::factory()->subcontractor()->create();

        $this->blade('<x-user-chip :user="$user" :viewer="$viewer" />', ['user' => $client, 'viewer' => $sub])
            ->assertSee('Client')
            ->assertDontSee('Zelda')
            ->assertDontSee('Quokka')
            ->assertDontSee('zelda@example.test')
            ->assertDontSee('ZQ');
    }

    public function test_clients_see_subcontractors_masked_as_team(): void
    {
        $sub = User::factory()->subcontractor()->create(['name' => 'Yusuf Wombat', 'email' => 'yusuf@example.test']);
        $client = User::factory()->client()->create();

        $this->blade('<x-user-chip :user="$user" :viewer="$viewer" />', ['user' => $sub, 'viewer' => $client])
            ->assertSee('Team')
            ->assertDontSee('Yusuf')
            ->assertDontSee('Wombat')
            ->assertDontSee('yusuf@example.test')
            ->assertDontSee('YW');
    }

    public function test_a_missing_viewer_masks_the_person(): void
    {
        $sub = User::factory()->subcontractor()->create(['name' => 'Yusuf Wombat']);

        $this->blade('<x-user-chip :user="$user" :viewer="null" />', ['user' => $sub])
            ->assertSee('Team')
            ->assertDontSee('Yusuf');
    }

    public function test_viewers_see_the_names_of_people_they_may_see(): void
    {
        $client = User::factory()->client()->create(['name' => 'Zelda Quokka']);
        $admin = User::factory()->admin()->create(['name' => 'Avery Admin']);

        $this->blade('<x-user-chip :user="$user" :viewer="$viewer" />', ['user' => $client, 'viewer' => $admin])
            ->assertSee('Zelda Quokka');

        $this->blade('<x-user-chip :user="$user" :viewer="$viewer" />', ['user' => $admin, 'viewer' => $client])
            ->assertSee('Avery Admin');
    }

    public function test_names_are_escaped(): void
    {
        $client = User::factory()->client()->create(['name' => '<script>alert(1)</script> Quokka']);

        $this->blade('<x-user-chip :user="$user" :viewer="$user" />', ['user' => $client])
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }
}
