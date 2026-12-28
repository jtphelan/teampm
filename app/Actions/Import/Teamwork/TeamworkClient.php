<?php

namespace App\Actions\Import\Teamwork;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Reads the agency's own Teamwork site over its REST API. It only ever sends GET requests, one at a time.
 *
 * Teamwork allows 150 requests a minute (its X-RateLimit headers say so on every response), shared with whatever else
 * uses the API. This client stays well under that: it paces itself to REQUESTS_PER_MINUTE, waits for the next window
 * once only RESERVED_REQUESTS are left, and stops the whole run rather than push on when Teamwork keeps limiting it.
 *
 * A singleton, so everything in a run shares one pace.
 */
#[Singleton]
class TeamworkClient
{
    /**
     * The pace, 40% of the limit Teamwork reports.
     */
    public const int REQUESTS_PER_MINUTE = 60;

    /**
     * Requests of each window left alone for the site's other API users.
     */
    public const int RESERVED_REQUESTS = 50;

    /**
     * The most requests one run may send, so a paging bug can't loop forever.
     */
    public const int MAX_REQUESTS = 10_000;

    /**
     * Rate-limited responses in a row before the run stops.
     */
    public const int MAX_LIMITED_RESPONSES = 3;

    /**
     * Seconds to wait before each retry of a server error or dropped connection.
     *
     * @var list<int>
     */
    private const array RETRY_DELAYS = [5, 20];

    private const int WINDOW_SECONDS = 60;

    private int $requestCount = 0;

    private ?CarbonImmutable $nextRequestAt = null;

    public function __construct(
        private HttpFactory $http,
        #[Config('services.teamwork.site')] private ?string $site,
        #[Config('services.teamwork.token')] private ?string $token,
    ) {}

    /**
     * How many requests this client has sent.
     */
    public function requestCount(): int
    {
        return $this->requestCount;
    }

    /**
     * GET a JSON document.
     *
     * @param  array<string, scalar>  $query
     * @return array<array-key, mixed>
     *
     * @throws TeamworkFetchStopped when the run must not continue
     * @throws RequestException when Teamwork answers with any other error
     */
    public function get(string $path, array $query = []): array
    {
        $json = $this->request($path, $query)->json();

        return is_array($json) ? $json : [];
    }

    /**
     * GET every page of a v3 listing, following meta.page.hasMore.
     *
     * @param  array<string, scalar>  $query
     * @return Generator<int, array<array-key, mixed>>
     *
     * @throws TeamworkFetchStopped when the run must not continue
     * @throws RequestException when Teamwork answers with any other error
     */
    public function pages(string $path, array $query = [], int $pageSize = 250): Generator
    {
        $page = 1;

        do {
            $payload = $this->get($path, [...$query, 'page' => $page, 'pageSize' => $pageSize]);

            yield $page => $payload;

            $page++;
        } while (data_get($payload, 'meta.page.hasMore') === true);
    }

    /**
     * GET a path on the Teamwork site, returning the raw response.
     *
     * @param  array<string, scalar>  $query
     *
     * @throws TeamworkFetchStopped when the run must not continue
     * @throws RequestException when Teamwork answers with any other error
     */
    public function request(string $path, array $query = []): Response
    {
        $url = 'https://'.$this->site().'/'.ltrim($path, '/');
        $token = $this->token();

        return $this->send(fn (): Response => $this->pending()->withBasicAuth($token, 'x')->get($url, $query));
    }

    /**
     * Stream a file to disk. The token goes to the Teamwork site only: a redirect to file storage is followed without it.
     *
     * @throws TeamworkFetchStopped when the run must not continue, or the URL isn't https
     * @throws RequestException when the download fails
     */
    public function download(string $url, string $destination): void
    {
        for ($hop = 0; $hop < 4; $hop++) {
            if (! Str::startsWith($url, 'https://')) {
                throw new TeamworkFetchStopped('Refusing to download over anything but https.');
            }

            $response = $this->send(function () use ($url, $destination): Response {
                $request = $this->pending()->timeout(600)->withoutRedirecting()->sink($destination);

                return ($this->isOwnSite($url) ? $request->withBasicAuth($this->token(), 'x') : $request)->get($url);
            });

            if (! $response->redirect()) {
                return;
            }

            $url = $response->header('Location');
        }

        throw new TeamworkFetchStopped('A download redirected too many times.');
    }

    /**
     * Send one request at the allowed pace, waiting out rate limits and retrying what is safe to retry.
     *
     * @param  callable(): Response  $attempt
     *
     * @throws TeamworkFetchStopped when the run must not continue
     * @throws RequestException when Teamwork answers with any other error
     */
    private function send(callable $attempt): Response
    {
        $failures = 0;
        $limited = 0;

        while (true) {
            $this->waitForTurn();

            try {
                $response = $attempt();
            } catch (ConnectionException $exception) {
                $this->waitBeforeRetry($failures++, $exception);

                continue;
            }

            if ($response->tooManyRequests()) {
                if (++$limited >= self::MAX_LIMITED_RESPONSES) {
                    throw new TeamworkFetchStopped('Teamwork keeps rate limiting this token. Stopped; run the command again later to resume.');
                }

                Sleep::for($this->secondsUntilReset($response))->seconds();

                continue;
            }

            if ($response->unauthorized()) {
                throw new TeamworkFetchStopped('Teamwork refused the API token. Check TEAMWORK_API_TOKEN.');
            }

            if ($response->serverError()) {
                $this->waitBeforeRetry($failures++, $response->toException());

                continue;
            }

            $this->respectRemaining($response);

            return $response->throw();
        }
    }

    /**
     * Hold the request until its slot, and count it against the run's ceiling.
     */
    private function waitForTurn(): void
    {
        if ($this->requestCount >= self::MAX_REQUESTS) {
            throw new TeamworkFetchStopped('Reached the ceiling of '.self::MAX_REQUESTS.' requests for one run.');
        }

        $wait = $this->nextRequestAt === null ? 0 : $this->nextRequestAt->getTimestampMs() - now()->getTimestampMs();

        if ($wait > 0) {
            Sleep::for((int) $wait)->milliseconds();
        }

        $this->requestCount++;
        $this->nextRequestAt = now()->addMilliseconds(intdiv(self::WINDOW_SECONDS * 1000, self::REQUESTS_PER_MINUTE));
    }

    /**
     * Wait out the window once only the reserved requests are left in it.
     */
    private function respectRemaining(Response $response): void
    {
        $remaining = $response->header('X-RateLimit-Remaining');

        if (is_numeric($remaining) && (int) $remaining <= self::RESERVED_REQUESTS) {
            Sleep::for($this->secondsUntilReset($response))->seconds();
        }
    }

    /**
     * Seconds until the limit resets, at least one and never an unreasonable wait.
     */
    private function secondsUntilReset(Response $response): int
    {
        $seconds = $response->header('Retry-After') ?: $response->header('X-RateLimit-Reset');

        return is_numeric($seconds) ? max(1, min((int) $seconds, 15 * self::WINDOW_SECONDS)) : self::WINDOW_SECONDS;
    }

    /**
     * @throws ConnectionException|RequestException when the retries are used up
     */
    private function waitBeforeRetry(int $failures, ConnectionException|RequestException|null $exception): void
    {
        $delay = self::RETRY_DELAYS[$failures] ?? null;

        if ($delay === null) {
            throw $exception ?? new TeamworkFetchStopped('Teamwork keeps failing.');
        }

        Sleep::for($delay)->seconds();
    }

    private function pending(): PendingRequest
    {
        return $this->http->connectTimeout(10)->timeout(60);
    }

    private function isOwnSite(string $url): bool
    {
        return parse_url($url, PHP_URL_HOST) === $this->site();
    }

    /**
     * @throws TeamworkFetchStopped when the site is missing or isn't a teamwork.com host
     */
    private function site(): string
    {
        $site = Str::lower(trim((string) $this->site));

        if (preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)?\.teamwork\.com$/', $site) !== 1) {
            throw new TeamworkFetchStopped('Set TEAMWORK_SITE to the site’s host, such as example.teamwork.com.');
        }

        return $site;
    }

    /**
     * @throws TeamworkFetchStopped when there is no token
     */
    private function token(): string
    {
        if (blank($this->token)) {
            throw new TeamworkFetchStopped('Set TEAMWORK_API_TOKEN to a Teamwork API token.');
        }

        return (string) $this->token;
    }
}
