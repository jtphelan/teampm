<?php

namespace Tests\Feature\Import\Teamwork;

use App\Actions\Import\Teamwork\TeamworkClient;
use App\Actions\Import\Teamwork\TeamworkFetchStopped;
use Carbon\CarbonInterval;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeamworkClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.teamwork' => ['site' => 'example.teamwork.com', 'token' => 'test-token']]);
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
    }

    public function test_it_sends_authenticated_get_requests_to_the_site(): void
    {
        Http::fake(['example.teamwork.com/*' => Http::response(['projects' => []])]);

        $this->assertSame(['projects' => []], app(TeamworkClient::class)->get('projects/api/v3/projects.json', ['pageSize' => 1]));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://example.teamwork.com/projects/api/v3/projects.json?pageSize=1'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-token:x')));
    }

    public function test_it_never_exceeds_its_pace(): void
    {
        Http::fake(['*' => Http::response([])]);
        $client = app(TeamworkClient::class);
        $startedAt = now();

        for ($request = 0; $request <= TeamworkClient::REQUESTS_PER_MINUTE; $request++) {
            $client->get('time.json');
        }

        $this->assertSame(60, (int) $startedAt->diffInSeconds(now()));
        $this->assertSame(TeamworkClient::REQUESTS_PER_MINUTE + 1, $client->requestCount());
    }

    public function test_it_waits_for_the_next_window_when_only_the_reserve_is_left(): void
    {
        Http::fake(['*' => Http::response([], 200, ['X-RateLimit-Remaining' => '50', 'X-RateLimit-Reset' => '42'])]);

        app(TeamworkClient::class)->get('time.json');

        Sleep::assertSlept(fn (CarbonInterval $duration): bool => (int) $duration->totalSeconds === 42, 1);
    }

    public function test_it_waits_out_a_rate_limit_then_carries_on(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push([], 429, ['Retry-After' => '90'])
            ->push(['ok' => true])]);

        $this->assertSame(['ok' => true], app(TeamworkClient::class)->get('time.json'));

        Sleep::assertSlept(fn (CarbonInterval $duration): bool => (int) $duration->totalSeconds === 90, 1);
    }

    public function test_it_stops_when_teamwork_keeps_limiting_it(): void
    {
        Http::fake(['*' => Http::response([], 429)]);

        try {
            app(TeamworkClient::class)->get('time.json');
            $this->fail('Expected the run to stop.');
        } catch (TeamworkFetchStopped) {
            Http::assertSentCount(TeamworkClient::MAX_LIMITED_RESPONSES);
        }
    }

    public function test_it_stops_at_once_when_the_token_is_refused(): void
    {
        Http::fake(['*' => Http::response([], 401)]);

        try {
            app(TeamworkClient::class)->get('time.json');
            $this->fail('Expected the run to stop.');
        } catch (TeamworkFetchStopped) {
            Http::assertSentCount(1);
        }
    }

    public function test_it_retries_a_server_error_twice_then_gives_up(): void
    {
        Http::fake(['*' => Http::response([], 503)]);

        try {
            app(TeamworkClient::class)->get('time.json');
            $this->fail('Expected the server error to surface.');
        } catch (RequestException) {
            Http::assertSentCount(3);
        }
    }

    public function test_pages_follow_has_more(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['tasks' => [1], 'meta' => ['page' => ['hasMore' => true]]])
            ->push(['tasks' => [2], 'meta' => ['page' => ['hasMore' => false]]])]);

        $pages = iterator_to_array(app(TeamworkClient::class)->pages('tasks.json'));

        $this->assertSame([[1], [2]], array_values(array_column($pages, 'tasks')));
        Http::assertSentCount(2);
    }

    public function test_a_download_redirected_to_storage_does_not_carry_the_token(): void
    {
        Http::fake([
            'example.teamwork.com/*' => Http::response('', 302, ['Location' => 'https://storage.example.net/file?signature=abc']),
            'storage.example.net/*' => Http::response('contents'),
        ]);

        app(TeamworkClient::class)->download('https://example.teamwork.com/download', tempnam(sys_get_temp_dir(), 'tw'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://storage.example.net/')
            && ! $request->hasHeader('Authorization'));
    }

    /**
     * @return array<string, array{array{site: string|null, token: string|null}}>
     */
    public static function badSettings(): array
    {
        return [
            'no site' => [['site' => null, 'token' => 'test-token']],
            'another host' => [['site' => 'teamwork.com.example.net', 'token' => 'test-token']],
            'no token' => [['site' => 'example.teamwork.com', 'token' => null]],
        ];
    }

    /**
     * @param  array{site: string|null, token: string|null}  $settings
     */
    #[DataProvider('badSettings')]
    public function test_it_sends_nothing_without_a_teamwork_site_and_token(array $settings): void
    {
        config(['services.teamwork' => $settings]);
        Http::fake();

        try {
            app(TeamworkClient::class)->get('time.json');
            $this->fail('Expected the run to stop.');
        } catch (TeamworkFetchStopped) {
            Http::assertNothingSent();
        }
    }
}
