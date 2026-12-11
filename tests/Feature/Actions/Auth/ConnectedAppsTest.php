<?php

namespace Tests\Feature\Actions\Auth;

use App\Actions\Auth\ConnectedApps;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class ConnectedAppsTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    public function test_lists_each_client_that_can_still_act_once_newest_first(): void
    {
        $this->freezeTime();
        $admin = $this->admin();
        $claudeCode = Client::factory()->asPublic()->create(['name' => 'Claude Code']);
        $claudeAi = Client::factory()->asPublic()->create(['name' => 'Claude']);
        $revoked = Client::factory()->asPublic()->create();
        $lapsed = Client::factory()->asPublic()->create();
        $this->issueToken($admin, $claudeCode, ['created_at' => now()->subDays(3)]);
        $this->issueToken($admin, $claudeCode, ['created_at' => now()->subDay()]);
        $this->issueToken($admin, $claudeAi, ['created_at' => now()->subHours(2), 'expires_at' => now()->subHour()]);
        $this->issueToken($admin, $revoked, ['revoked' => true]);
        $this->issueToken($admin, $lapsed, ['expires_at' => now()->subHour()], ['expires_at' => now()->subMinute()]);
        $this->issueToken(User::factory()->admin()->create(), Client::factory()->asPublic()->create());

        $connections = app(ConnectedApps::class)->for($admin);

        $this->assertSame([
            ['client_id' => $claudeAi->getKey(), 'name' => 'Claude', 'authorized_at' => now()->subHours(2)->toIso8601String()],
            ['client_id' => $claudeCode->getKey(), 'name' => 'Claude Code', 'authorized_at' => now()->subDay()->toIso8601String()],
        ], array_map(fn (array $connection): array => [...$connection, 'authorized_at' => $connection['authorized_at']?->toIso8601String()], $connections));
    }

    public function test_disconnect_revokes_only_that_clients_tokens_for_the_user(): void
    {
        $admin = $this->admin();
        $client = Client::factory()->asPublic()->create();
        $first = $this->issueToken($admin, $client);
        $second = $this->issueToken($admin, $client);
        $otherClient = $this->issueToken($admin, Client::factory()->asPublic()->create());
        $otherUser = $this->issueToken(User::factory()->admin()->create(), $client);

        $count = app(ConnectedApps::class)->disconnect($admin, $client->getKey());

        $this->assertSame(2, $count);
        $this->assertSame([true, true, false, false], array_map(fn (Token $token): bool => (bool) $token->fresh()?->revoked, [$first, $second, $otherClient, $otherUser]));
        $this->assertSame(
            [true, true, false, false],
            array_map(fn (Token $token): bool => (bool) RefreshToken::query()->where('access_token_id', $token->getKey())->value('revoked'), [$first, $second, $otherClient, $otherUser]),
        );
        $this->assertSame([(string) $otherClient->client_id], array_column(app(ConnectedApps::class)->for($admin), 'client_id'));
    }
}
