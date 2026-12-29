<?php

namespace App\Actions\Attachments;

use Closure;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;

/**
 * Copies everything on the local attachments disk (task and project files, and profile photos) to the same path in the
 * R2 bucket. It skips what is already there, so it can be run again at any time, and never changes the local files.
 */
class CopyAttachmentsToR2
{
    /**
     * The files on this server, whichever disk is in use.
     */
    public const string SOURCE = 'attachments_local';

    /**
     * @param  Closure(int $done, int $total): void  $progress
     * @return array{copied: int, skipped: int, failed: list<string>} failed holds the paths that aren't in R2 in full
     *
     * @throws FilesystemException when either disk can't be listed
     */
    public function handle(Closure $progress): array
    {
        $files = $this->sizes(self::SOURCE);
        $waiting = array_diff_assoc($files, $this->sizes(CheckR2::DISK));
        $total = count($waiting);
        $done = 0;

        foreach (array_keys($waiting) as $path) {
            $this->copy($path);
            $progress(++$done, $total);
        }

        $failed = $total === 0 ? [] : array_diff_assoc($waiting, $this->sizes(CheckR2::DISK));

        return ['copied' => $total - count($failed), 'skipped' => count($files) - $total, 'failed' => array_keys($failed)];
    }

    /**
     * Stream one file across. A failure is left for the final comparison to report, so one bad file can't stop the rest.
     */
    private function copy(string $path): void
    {
        $stream = null;

        try {
            $stream = Storage::disk(self::SOURCE)->readStream($path);

            if (is_resource($stream)) {
                Storage::disk(CheckR2::DISK)->writeStream($path, $stream);
            }
        } catch (FilesystemException) {
            return;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Every file's size by path, without the likes of .DS_Store.
     *
     * @return array<string, int>
     */
    private function sizes(string $disk): array
    {
        $sizes = [];

        foreach (Storage::disk($disk)->listContents('', true) as $item) {
            if ($item instanceof FileAttributes && ! str_starts_with(basename($item->path()), '.')) {
                $sizes[$item->path()] = (int) $item->fileSize();
            }
        }

        return $sizes;
    }
}
