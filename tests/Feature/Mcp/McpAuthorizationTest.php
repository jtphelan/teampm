<?php

namespace Tests\Feature\Mcp;

use App\Enums\UserType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

/**
 * The OAuth consent screen (resources/views/mcp/authorize.blade.php) Passport shows when Claude connects.
 */
class McpAuthorizationTest extends TestCase
{
    use InteractsWithMcp, RefreshDatabase;

    private const string REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $privateKey);
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);

        config(['passport.private_key' => $privateKey, 'passport.public_key' => $details['key']]);
    }

    public function test_admin_approves_and_is_sent_back_to_claude_with_a_code(): void
    {
        $clientId = $this->registerClaude();
        $this->actingAs($this->admin());

        $consent = $this->get($this->authorizeUrl($clientId));

        $consent->assertOk();
        $consent->assertSee('Connect Claude');
        $consent->assertSee('data-test="mcp-authorize-access"', false);
        $consent->assertSee('data-test="mcp-approve"', false);

        $approved = $this->post(route('passport.authorizations.approve'), [
            'state' => '',
            'client_id' => $clientId,
            'auth_token' => $this->authToken($consent),
        ]);

        $location = (string) $approved->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT_URI.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['code'] ?? null);
        $this->assertSame('xyz', $query['state'] ?? null);
    }

    public function test_admin_cancels_and_claude_is_told_access_was_denied(): void
    {
        $clientId = $this->registerClaude();
        $this->actingAs($this->admin());
        $consent = $this->get($this->authorizeUrl($clientId));

        $denied = $this->delete(route('passport.authorizations.deny'), [
            'state' => '',
            'client_id' => $clientId,
            'auth_token' => $this->authToken($consent),
        ]);

        $location = (string) $denied->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT_URI.'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('access_denied', $query['error'] ?? null);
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
    public function test_non_admin_is_told_only_admins_can_connect_and_offered_no_approve(UserType $type): void
    {
        $clientId = $this->registerClaude();

        $consent = $this->actingAs(User::factory()->create(['type' => $type]))->get($this->authorizeUrl($clientId));

        $consent->assertOk();
        $consent->assertSee('data-test="mcp-authorize-admins-only"', false);
        $consent->assertDontSee('data-test="mcp-approve"', false);
        $consent->assertSee('data-test="mcp-deny"', false);
    }

    /**
     * Register Claude as a public OAuth client, as it does itself before the first connection.
     */
    private function registerClaude(): string
    {
        $response = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT_URI]]);
        $response->assertCreated();

        return (string) $response->json('client_id');
    }

    private function authorizeUrl(string $clientId): string
    {
        $verifier = Str::random(64);

        return '/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'xyz',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * The auth_token hidden field of the consent screen's forms.
     *
     * @param  TestResponse<Response>  $consent
     */
    private function authToken(TestResponse $consent): string
    {
        $this->assertSame(1, preg_match('/name="auth_token" value="([^"]+)"/', (string) $consent->getContent(), $matches));

        return $matches[1];
    }
}
