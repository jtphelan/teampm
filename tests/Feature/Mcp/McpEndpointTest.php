<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class McpEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_401_with_the_oauth_metadata_location_when_no_token_is_sent(): void
    {
        $response = $this->postMcp('tools/list');

        $response->assertUnauthorized();
        $response->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
    }

    public function test_publishes_the_oauth_metadata_claude_discovers(): void
    {
        $resource = $this->getJson('/.well-known/oauth-protected-resource/mcp');
        $server = $this->getJson('/.well-known/oauth-authorization-server');

        $resource->assertOk();
        $resource->assertJsonPath('resource', url('/mcp'));
        $resource->assertJsonPath('authorization_servers', [url('/')]);
        $server->assertOk();
        $server->assertJsonPath('authorization_endpoint', url('/oauth/authorize'));
        $server->assertJsonPath('token_endpoint', url('/oauth/token'));
        $server->assertJsonPath('registration_endpoint', url('/oauth/register'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function claudeRedirects(): array
    {
        return [
            'claude.ai' => ['https://claude.ai/api/mcp/auth_callback'],
            'Claude Code on localhost' => ['http://localhost:51234/callback'],
        ];
    }

    #[DataProvider('claudeRedirects')]
    public function test_registers_a_client_with_a_claude_redirect(string $redirectUri): void
    {
        $response = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [$redirectUri]]);

        $response->assertCreated();
        $response->assertJsonPath('redirect_uris', [$redirectUri]);
        $this->assertDatabaseHas('oauth_clients', ['name' => 'Claude']);
    }

    public function test_refuses_to_register_a_client_that_redirects_anywhere_else(): void
    {
        $response = $this->postJson('/oauth/register', ['client_name' => 'Evil', 'redirect_uris' => ['https://evil.example/callback']]);

        $response->assertBadRequest();
        $response->assertJsonPath('error', 'invalid_redirect_uri');
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    /**
     * @return array<string, array{\Closure(): User}>
     */
    public static function refusedUsers(): array
    {
        return [
            'client' => [fn (): User => User::factory()->client()->create()],
            'subcontractor' => [fn (): User => User::factory()->subcontractor()->create()],
            'deactivated admin' => [fn (): User => User::factory()->admin()->deactivated()->create()],
        ];
    }

    #[DataProvider('refusedUsers')]
    public function test_forbids_everyone_but_active_admins(\Closure $user): void
    {
        Passport::actingAs($user(), ['mcp:use'], 'api');

        $response = $this->postMcp('tools/list');

        $response->assertForbidden();
        $response->assertJsonPath('message', 'Only TeamPM admins can connect Claude.');
    }

    public function test_an_admin_initializes_the_server_and_lists_its_tools(): void
    {
        Passport::actingAs(User::factory()->admin()->create(), ['mcp:use'], 'api');

        $initialize = $this->postMcp('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '1.0'],
        ]);
        $tools = $this->postMcp('tools/list');

        $initialize->assertOk();
        $initialize->assertJsonPath('result.serverInfo.name', 'TeamPM');
        $tools->assertOk();
        $this->assertSame([
            'list-projects', 'get-project', 'search-tasks', 'get-task', 'begin-task', 'update-task', 'create-task',
            'post-comment', 'start-timer', 'stop-timer', 'log-time', 'inbox', 'project-activity', 'list-tags',
            'create-tag', 'list-notebooks', 'get-notebook', 'create-notebook', 'update-notebook',
        ], array_column($tools->json('result.tools'), 'name'));
        $tools->assertJsonMissingPath('result.nextCursor');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    private function postMcp(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], [
            'Accept' => 'application/json, text/event-stream',
        ]);
    }
}
