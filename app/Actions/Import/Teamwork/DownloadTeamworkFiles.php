<?php

namespace App\Actions\Import\Teamwork;

use Closure;
use finfo;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;

/**
 * Downloads the staged projects' files and the images pasted into their text, at the client's pace, skipping what is
 * already there. Teamwork can answer 200 with an error page, so each download is judged by its contents.
 */
class DownloadTeamworkFiles
{
    /**
     * Where Teamwork keeps pasted images. Images linked from anywhere else stay links.
     */
    private const string IMAGE_HOSTS = '/(^|\.)(teamwork\.com|amazonaws\.com)$/i';

    public function __construct(
        private TeamworkClient $client,
        private TeamworkStaging $staging,
        private StagedSite $site,
        private ConvertTeamworkContent $convert,
        private Filesystem $files,
    ) {}

    /**
     * @param  Closure(int $done, int $total): void  $progress
     * @return array{downloaded: int, failed: list<string>}
     *
     * @throws TeamworkFetchStopped when the run must not continue; what was downloaded is kept
     */
    public function handle(Closure $progress): array
    {
        $downloads = array_filter([...$this->fileDownloads(), ...$this->imageDownloads()], fn (array $download): bool => ! $this->files->exists($this->staging->path($download['path'])));
        $total = count($downloads);
        $done = 0;
        $failed = [];

        foreach ($downloads as $download) {
            $problem = $this->download($download);

            if ($problem !== null) {
                $failed[] = "{$download['name']}: {$problem}";
            }

            $progress(++$done, $total);
        }

        return ['downloaded' => $total - count($failed), 'failed' => $failed];
    }

    /**
     * Files in projects that still exist. Teamwork also lists those of deleted projects, but no longer hands them out.
     *
     * @return list<array{url: string, path: string, name: string, size: int|null}>
     */
    private function fileDownloads(): array
    {
        $projects = $this->site->all('projects');
        $downloads = [];

        foreach ($this->site->all('files') as $id => $file) {
            if ($projects->has($file['projectId']) && filled($file['downloadURL'])) {
                $downloads[] = [
                    'url' => (string) $file['downloadURL'],
                    'path' => ImportTeamworkFiles::filePath($id),
                    'name' => "{$projects[$file['projectId']]['name']}: ".($file['originalName'] ?: $file['displayName']),
                    'size' => (int) $file['size'],
                ];
            }
        }

        return $downloads;
    }

    /**
     * @return list<array{url: string, path: string, name: string, size: int|null}>
     */
    private function imageDownloads(): array
    {
        $texts = [
            ...$this->site->all('tasks')->map(fn (array $task): string => $task['descriptionContentType'] === 'HTML' ? $this->convertible($task['description'], $this->convert->html(...)) : $this->convertible($task['description'], $this->convert->markdown(...))),
            ...$this->site->all('comments')->map(fn (array $comment): string => $this->convertible($comment['htmlBody'] ?: $comment['body'], $this->convert->html(...))),
            ...$this->site->all('notebooks')->map(fn (array $notebook): string => $this->convertible($notebook['contents'], $this->convert->html(...))),
            ...$this->site->all('messages')->map(fn (array $message): string => $this->convertible($message['body'], $this->convert->html(...))),
            ...$this->site->all('message-replies')->map(fn (array $reply): string => $this->convertible($reply['body'], $this->convert->html(...))),
        ];
        $urls = array_unique(array_merge(...array_map(ConvertTeamworkContent::imageUrls(...), $texts)));

        return array_values(array_map(
            fn (string $url): array => ['url' => $url, 'path' => ImportTeamworkFiles::imagePath($url), 'name' => "Pasted image {$url}", 'size' => null],
            array_filter($urls, fn (string $url): bool => Str::startsWith($url, 'https://') && preg_match(self::IMAGE_HOSTS, (string) parse_url($url, PHP_URL_HOST)) === 1),
        ));
    }

    /**
     * Convert text only when it can hold an image: most of it can't, and there is a lot of it.
     *
     * @param  Closure(string|null): string  $convert
     */
    private function convertible(?string $text, Closure $convert): string
    {
        return $text !== null && (Str::contains($text, '<img', true) || Str::contains($text, '![')) ? $convert($text) : '';
    }

    /**
     * Download to a temporary name and keep it only when it is what it should be.
     *
     * @param  array{url: string, path: string, name: string, size: int|null}  $download
     * @return string|null what went wrong
     */
    private function download(array $download): ?string
    {
        $path = $this->staging->path($download['path']);
        $partial = $path.'.part';
        $this->files->ensureDirectoryExists(dirname($path), 0700);

        try {
            $this->client->download($download['url'], $partial);
            $problem = $this->problemWith($partial, $download);
        } catch (RequestException $exception) {
            $problem = $exception->response->notFound() ? 'Teamwork no longer has it' : "Teamwork answered {$exception->response->status()}";
        } catch (ConnectionException) {
            $problem = 'the connection dropped';
        }

        if ($problem !== null) {
            $this->files->delete($partial);

            return $problem;
        }

        $this->files->chmod($partial, 0600);
        $this->files->move($partial, $path);

        return null;
    }

    /**
     * Documents must have the size Teamwork lists. Images needn't, since it serves optimised copies, but must be images.
     *
     * @param  array{url: string, path: string, name: string, size: int|null}  $download
     */
    private function problemWith(string $path, array $download): ?string
    {
        $size = (int) filesize($path);

        if ($size === 0 && $download['size'] !== 0) {
            return 'it arrived empty';
        }

        if ($size === $download['size']) {
            return null;
        }

        $type = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);

        return match (true) {
            Str::startsWith($type, 'image/') => null,
            $type === 'text/html' => 'Teamwork sent a web page instead',
            default => $download['size'] === null ? "it isn't an image" : "it arrived incomplete ({$size} of {$download['size']} bytes)",
        };
    }
}
