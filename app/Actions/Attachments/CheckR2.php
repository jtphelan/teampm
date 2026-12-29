<?php

namespace App\Actions\Attachments;

use Aws\Exception\AwsException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * Proves the R2 bucket can hold attachments: a test file goes in, is copied, opens through a signed link, doesn't open
 * without one, and is deleted again. It can't tell whether the bucket also has a public r2.dev or custom domain; only
 * the Cloudflare dashboard shows that.
 */
class CheckR2
{
    /**
     * The R2 bucket, whichever disk is in use.
     */
    public const string DISK = 'attachments_r2';

    /**
     * Each setting the disk needs, and the variable that sets it.
     *
     * @var array<string, string>
     */
    private const array SETTINGS = [
        'key' => 'R2_ACCESS_KEY_ID',
        'secret' => 'R2_SECRET_ACCESS_KEY',
        'bucket' => 'R2_BUCKET',
        'endpoint' => 'R2_ENDPOINT',
    ];

    /**
     * An account's S3 endpoint, optionally in a jurisdiction. The dashboard also shows it with the bucket on the end.
     */
    private const string ENDPOINT = '~^https://[a-z0-9]+(\.[a-z]+)?\.r2\.cloudflarestorage\.com/?$~i';

    /**
     * @return string|null what is wrong, or null when R2 is ready
     */
    public function handle(): ?string
    {
        $missing = array_filter(self::SETTINGS, fn (string $setting): bool => blank(config('filesystems.disks.'.self::DISK.'.'.$setting)), ARRAY_FILTER_USE_KEY);

        if ($missing !== []) {
            return 'Set '.implode(', ', $missing).' in .env first.';
        }

        if (preg_match(self::ENDPOINT, (string) config('filesystems.disks.'.self::DISK.'.endpoint')) !== 1) {
            return 'R2_ENDPOINT must look like https://<account id>.r2.cloudflarestorage.com, without the bucket name.';
        }

        $path = 'checks/'.Str::ulid();

        try {
            return $this->tryOut($path);
        } catch (ConnectionException) {
            return "Couldn't reach R2. Check R2_ENDPOINT and the network.";
        } catch (FilesystemException $exception) {
            return $this->explain($exception);
        } finally {
            rescue(fn () => Storage::disk(self::DISK)->delete([$path, "{$path}-copy"]), report: false);
        }
    }

    /**
     * @throws ConnectionException|FilesystemException when R2 refuses a step or can't be reached
     */
    private function tryOut(string $path): ?string
    {
        $disk = Storage::disk(self::DISK);
        $contents = Str::random(64);

        $disk->put($path, $contents);
        $disk->copy($path, "{$path}-copy");

        $link = $disk->temporaryUrl("{$path}-copy", now()->addMinute());
        $signed = Http::timeout(30)->get($link);

        if (! $signed->successful() || $signed->body() !== $contents) {
            return "A signed link didn't open the test file (R2 answered {$signed->status()}).";
        }

        if (Http::timeout(30)->get(Str::before($link, '?'))->successful()) {
            return 'The test file opened without a signed link, so files in this bucket are not private.';
        }

        $disk->delete([$path, "{$path}-copy"]);

        return null;
    }

    /**
     * The usual setup mistakes in plain words, never the raw error: it can quote the access key.
     */
    private function explain(Throwable $exception): string
    {
        while ($exception !== null && ! $exception instanceof AwsException) {
            $exception = $exception->getPrevious();
        }

        $code = $exception?->getAwsErrorCode();

        return match ($code) {
            'InvalidAccessKeyId', 'SignatureDoesNotMatch', 'Unauthorized', 'InvalidArgument' => 'R2 refused the key. Check R2_ACCESS_KEY_ID and R2_SECRET_ACCESS_KEY.',
            'AccessDenied' => 'The key may not use this bucket. Give its token Object Read & Write on the bucket in R2_BUCKET.',
            'NoSuchBucket' => "There is no such bucket. Check R2_BUCKET, and R2_ENDPOINT's account.",
            null => "Couldn't reach R2. Check R2_ENDPOINT and the network.",
            default => "R2 refused the test file ({$code}).",
        };
    }
}
