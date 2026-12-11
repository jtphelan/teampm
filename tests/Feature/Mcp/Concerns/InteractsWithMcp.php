<?php

namespace Tests\Feature\Mcp\Concerns;

use App\Mcp\Servers\TeamPmServer;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

trait InteractsWithMcp
{
    protected function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * Call a TeamPM MCP tool as the user.
     *
     * @param  class-string<Tool>  $tool
     * @param  array<string, mixed>  $arguments
     */
    protected function callTool(User $user, string $tool, array $arguments = []): TestResponse
    {
        return TeamPmServer::actingAs($user)->tool($tool, $arguments);
    }

    /**
     * Issue an OAuth access token, and optionally its refresh token, as Passport does when the user approves a client.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|null  $refreshToken  the refresh token's attributes, or null for none
     */
    protected function issueToken(User $user, Client $client, array $attributes = [], ?array $refreshToken = []): Token
    {
        $token = Token::query()->forceCreate([
            'id' => Str::random(80),
            'user_id' => $user->id,
            'client_id' => $client->getKey(),
            'scopes' => ['mcp:use'],
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addDay(),
            ...$attributes,
        ]);

        if ($refreshToken !== null) {
            RefreshToken::query()->forceCreate([
                'id' => Str::random(80),
                'access_token_id' => $token->getKey(),
                'revoked' => false,
                'expires_at' => now()->addDays(30),
                ...$refreshToken,
            ]);
        }

        return $token;
    }
}
