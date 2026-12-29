<?php

namespace Tests\Feature\Console;

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\S3\Exception\S3Exception;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AttachmentsCopyToR2CommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.attachments_r2' => [
            ...config('filesystems.disks.attachments_r2'),
            'key' => 'test-key',
            'secret' => 'test-secret',
            'bucket' => 'teampm-test',
            'endpoint' => 'https://abc123.r2.cloudflarestorage.com',
        ]]);
        Http::preventStrayRequests();
    }

    public function test_copies_every_file_to_the_same_path_and_keeps_the_local_ones(): void
    {
        $this->fakeDisks(['tasks/7/01A' => 'a file', 'projects/3/01B' => 'another', 'avatars/9/01C.jpg' => 'a photo', '.DS_Store' => 'junk']);
        $this->fakeBucketLinks();

        $this->artisan('attachments:copy-to-r2')
            ->expectsOutputToContain('Set ATTACHMENTS_DISK=r2 to start using it.')
            ->assertSuccessful();

        $r2 = Storage::disk('attachments_r2');
        $this->assertEqualsCanonicalizing(['tasks/7/01A', 'projects/3/01B', 'avatars/9/01C.jpg'], $r2->allFiles());
        $this->assertSame('a file', $r2->get('tasks/7/01A'));
        $this->assertSame('a file', Storage::disk('attachments_local')->get('tasks/7/01A'));
    }

    public function test_running_it_again_copies_only_what_is_missing_or_incomplete(): void
    {
        $this->fakeDisks(['tasks/1/done' => 'same size', 'tasks/1/cut-off' => 'the whole file', 'tasks/1/new' => 'new']);
        $this->fakeBucketLinks();
        Storage::disk('attachments_r2')->put('tasks/1/done', 'SAME SIZE');
        Storage::disk('attachments_r2')->put('tasks/1/cut-off', 'the wh');

        $this->artisan('attachments:copy-to-r2')->assertSuccessful();

        $this->assertSame('SAME SIZE', Storage::disk('attachments_r2')->get('tasks/1/done'));
        $this->assertSame('the whole file', Storage::disk('attachments_r2')->get('tasks/1/cut-off'));
        $this->assertSame('new', Storage::disk('attachments_r2')->get('tasks/1/new'));
    }

    public function test_check_copies_nothing_and_leaves_nothing_behind(): void
    {
        $this->fakeDisks(['tasks/7/01A' => 'a file']);
        $this->fakeBucketLinks();

        $this->artisan('attachments:copy-to-r2', ['--check' => true])->expectsOutputToContain('R2 works')->assertSuccessful();

        $this->assertSame([], Storage::disk('attachments_r2')->allFiles());
    }

    public function test_stops_before_copying_when_files_open_without_a_signed_link(): void
    {
        $this->fakeDisks(['tasks/7/01A' => 'a file']);
        $this->fakeBucketLinks(unsignedStatus: 200);

        $this->artisan('attachments:copy-to-r2')->expectsOutputToContain('not private')->assertFailed();

        $this->assertSame([], Storage::disk('attachments_r2')->allFiles());
    }

    public function test_stops_before_copying_when_a_signed_link_does_not_open(): void
    {
        $this->fakeDisks(['tasks/7/01A' => 'a file']);
        $this->fakeBucketLinks(signedStatus: 403);

        $this->artisan('attachments:copy-to-r2')->expectsOutputToContain('R2 answered 403')->assertFailed();

        $this->assertSame([], Storage::disk('attachments_r2')->allFiles());
    }

    public function test_names_the_settings_that_are_missing(): void
    {
        config(['filesystems.disks.attachments_r2.secret' => '', 'filesystems.disks.attachments_r2.bucket' => null]);

        $this->artisan('attachments:copy-to-r2')
            ->expectsOutputToContain('Set R2_SECRET_ACCESS_KEY, R2_BUCKET in .env first.')
            ->assertFailed();
    }

    #[DataProvider('wrongEndpoints')]
    public function test_refuses_an_endpoint_that_is_not_the_accounts(string $endpoint): void
    {
        config(['filesystems.disks.attachments_r2.endpoint' => $endpoint]);

        $this->artisan('attachments:copy-to-r2')->expectsOutputToContain('without the bucket name')->assertFailed();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function wrongEndpoints(): array
    {
        return [
            'the placeholder from .env.example' => ['https://<account-id>.r2.cloudflarestorage.com'],
            'with the bucket, as the dashboard shows it' => ['https://abc123.r2.cloudflarestorage.com/teampm-test'],
            'not https' => ['http://abc123.r2.cloudflarestorage.com'],
            'a public r2.dev address' => ['https://pub-abc123.r2.dev'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_explains_why_r2_refused_without_quoting_the_key(string $code, string $explanation): void
    {
        $refuse = fn (CommandInterface $command): S3Exception => new S3Exception('Refused for test-key', $command, ['code' => $code]);
        config(['filesystems.disks.attachments_r2.handler' => new MockHandler(array_fill(0, 5, $refuse))]);
        Storage::forgetDisk('attachments_r2');

        $this->artisan('attachments:copy-to-r2')
            ->expectsOutputToContain($explanation)
            ->doesntExpectOutputToContain('test-key')
            ->assertFailed();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusals(): array
    {
        return [
            'wrong secret' => ['SignatureDoesNotMatch', 'Check R2_ACCESS_KEY_ID and R2_SECRET_ACCESS_KEY.'],
            'token for another bucket' => ['AccessDenied', 'Object Read & Write'],
            'no such bucket' => ['NoSuchBucket', 'Check R2_BUCKET'],
            'anything else' => ['SlowDown', 'R2 refused the test file (SlowDown).'],
        ];
    }

    /**
     * @param  array<string, string>  $files  the local files' contents by path
     */
    private function fakeDisks(array $files): void
    {
        Storage::fake('attachments_local');
        Storage::fake('attachments_r2');

        foreach ($files as $path => $contents) {
            Storage::disk('attachments_local')->put($path, $contents);
        }
    }

    /**
     * Answer links to the bucket's test file: signed ones (the fake disk adds a query string) and plain ones.
     */
    private function fakeBucketLinks(int $signedStatus = 200, int $unsignedStatus = 400): void
    {
        Http::fake([url('checks/*') => fn (Request $request) => Http::response(
            Storage::disk('attachments_r2')->get(ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/')),
            Str::contains($request->url(), '?') ? $signedStatus : $unsignedStatus,
        )]);
    }
}
