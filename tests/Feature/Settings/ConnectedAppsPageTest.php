<?php

namespace Tests\Feature\Settings;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Client;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class ConnectedAppsPageTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_shows_the_mcp_url_and_the_admins_connected_apps(): void
    {
        $admin = $this->admin();
        $this->issueToken($admin, Client::factory()->asPublic()->create(['name' => 'Claude Code']));
        $this->issueToken(User::factory()->admin()->create(), Client::factory()->asPublic()->create(['name' => 'Someone else’s app']));

        $response = $this->actingAs($admin)->get(route('connected-apps.edit'));

        $response->assertOk();
        $response->assertSee(route('mcp'));
        $response->assertSee('claude mcp add --transport http teampm '.route('mcp'));
        $response->assertSee('Claude Code');
        $response->assertDontSee('Someone else’s app');
    }

    public function test_disconnect_revokes_the_apps_tokens(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->asPublic()->create(['name' => 'Claude Code']);
        $token = $this->issueToken($admin, $client);

        $component = Livewire::actingAs($admin)->test('pages::settings.connected-apps');
        $component->call('disconnect', $client->getKey());

        $component->assertSee('Nothing connected yet');
        $this->assertTrue($token->fresh()?->revoked);
    }

    /**
     * @return array<string, array{UserType}>
     */
    public static function nonAdminTypes(): array
    {
        return [
            'client' => [UserType::Client],
            'subcontractor' => [UserType::Subcontractor],
        ];
    }

    #[DataProvider('nonAdminTypes')]
    public function test_returns_404_to_non_admins(UserType $type): void
    {
        $user = User::factory()->create(['type' => $type]);

        $response = $this->actingAs($user)->get(route('connected-apps.edit'));

        $response->assertNotFound();
    }
}
