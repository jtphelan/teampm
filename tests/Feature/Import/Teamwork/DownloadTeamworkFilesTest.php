<?php

namespace Tests\Feature\Import\Teamwork;

use App\Actions\Import\Teamwork\DownloadTeamworkFiles;
use App\Actions\Import\Teamwork\ImportTeamworkFiles;
use App\Actions\Import\Teamwork\TeamworkStaging;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

class DownloadTeamworkFilesTest extends TestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private const string PASTED = 'https://s3.amazonaws.com/tw-inlineimages/1/shot.png';

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/teamwork-'.Str::random(12);
        config(['services.teamwork' => ['site' => 'example.teamwork.com', 'token' => 'test-token', 'path' => $this->path]]);
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();

        $file = fn (int $id, string $name, int $size, int $projectId = 10): array => ['id' => $id, 'projectId' => $projectId, 'originalName' => $name, 'displayName' => $name, 'size' => $size, 'downloadURL' => "https://example.teamwork.com/file/{$id}"];

        foreach ([
            'projects' => [['id' => 10, 'name' => 'Acme']],
            'files' => [$file(1, 'brief.pdf', 5), $file(2, 'photo.png', 999), $file(3, 'gone.pdf', 5), $file(4, 'refused.pdf', 500), $file(5, 'cut.zip', 500), $file(6, 'deleted-project.pdf', 5, projectId: 99)],
            'tasks' => [['id' => 1, 'description' => '![shot]('.self::PASTED.')', 'descriptionContentType' => 'TEXT']],
            'comments' => [['id' => 1, 'objectType' => 'task', 'objectId' => 1, 'htmlBody' => '<img src="'.self::PASTED.'"><img src="https://elsewhere.example.test/logo.png">', 'body' => '']],
            'notebooks' => [], 'messages' => [], 'message-replies' => [],
        ] as $resource => $rows) {
            app(TeamworkStaging::class)->put($resource, $rows);
        }

        Http::fake([
            'example.teamwork.com/file/1' => Http::response('brief'),
            'example.teamwork.com/file/2' => Http::response((string) base64_decode(self::PNG)),
            'example.teamwork.com/file/3' => Http::response('<Error><Code>NoSuchKey</Code></Error>', 404),
            'example.teamwork.com/file/4' => Http::response('<!DOCTYPE html><html><body>Not permitted</body></html>'),
            'example.teamwork.com/file/5' => Http::response('part of a file'),
            self::PASTED => Http::response((string) base64_decode(self::PNG)),
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    public function test_it_keeps_real_files_and_explains_the_rest(): void
    {
        $result = app(DownloadTeamworkFiles::class)->handle(fn () => null);

        $this->assertSame(3, $result['downloaded']);
        $this->assertSame([
            'Acme: gone.pdf: Teamwork no longer has it',
            'Acme: refused.pdf: Teamwork sent a web page instead',
            'Acme: cut.zip: it arrived incomplete (14 of 500 bytes)',
        ], $result['failed']);
        $this->assertSame('brief', File::get($this->path.'/'.ImportTeamworkFiles::filePath(1)));
        $this->assertFileExists($this->path.'/'.ImportTeamworkFiles::imagePath(self::PASTED));
        $this->assertCount(2, File::files($this->path.'/files'), 'Nothing half-finished or refused may be left behind.');
    }

    public function test_the_token_is_only_sent_to_the_teamwork_site_and_other_sites_are_left_alone(): void
    {
        app(DownloadTeamworkFiles::class)->handle(fn () => null);

        Http::assertSent(fn (Request $request): bool => $request->url() === self::PASTED && ! $request->hasHeader('Authorization'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'elsewhere.example.test') || str_ends_with($request->url(), '/file/6'));
    }

    public function test_running_again_only_retries_what_failed(): void
    {
        app(DownloadTeamworkFiles::class)->handle(fn () => null);
        $sent = count(Http::recorded());

        $result = app(DownloadTeamworkFiles::class)->handle(fn () => null);

        $this->assertSame(0, $result['downloaded']);
        $this->assertCount(3, $result['failed']);
        $this->assertCount($sent + 3, Http::recorded());
    }

    public function test_the_fetch_command_downloads_files_only_when_asked(): void
    {
        foreach (['companies', 'people', 'tags', 'tasklists', 'timelogs', 'members', 'links', 'file-categories'] as $resource) {
            app(TeamworkStaging::class)->put($resource, []);
        }

        $this->artisan('teamwork:fetch')->assertSuccessful();
        Http::assertNothingSent();

        $this->artisan('teamwork:fetch --files')->expectsOutputToContain('3 could not be downloaded')->assertSuccessful();
    }
}
