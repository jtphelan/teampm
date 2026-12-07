<?php

namespace App\Actions\Attachments\Concerns;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Size, type, checksum and display-name handling shared by the actions that store files. The type is detected from
 * the bytes, never taken from the client.
 */
trait DescribesStoredFiles
{
    /**
     * @return array{size: int, mime_type: string, checksum: string}
     *
     * @throws ValidationException when the upload can't be read
     */
    private function uploadDetails(UploadedFile $file): array
    {
        $realPath = $file->getRealPath();
        $size = $file->getSize();

        if (! $file->isValid() || $realPath === false || $size === false) {
            throw ValidationException::withMessages(['files' => __('The file could not be uploaded.')]);
        }

        return [
            'size' => $size,
            'mime_type' => (new finfo(FILEINFO_MIME_TYPE))->file($realPath) ?: 'application/octet-stream',
            'checksum' => (string) hash_file('sha256', $realPath),
        ];
    }

    /**
     * @return array{size: int, mime_type: string, checksum: string}
     */
    private function contentDetails(string $contents): array
    {
        return [
            'size' => strlen($contents),
            'mime_type' => (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream',
            'checksum' => hash('sha256', $contents),
        ];
    }

    /**
     * The client's file name reduced to a safe display name: no directories, control or invisible formatting
     * characters, at most 255 characters with the extension kept.
     */
    private function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', mb_scrub($name, 'UTF-8'));
        $name = trim(Str::afterLast(str_replace('\\', '/', $name), '/'));

        if ($name === '' || $name === '.' || $name === '..') {
            return 'file';
        }

        if (mb_strlen($name) <= 255) {
            return $name;
        }

        $extension = Str::contains($name, '.') ? '.'.Str::afterLast($name, '.') : '';
        $suffix = mb_strlen($extension) <= 20 ? $extension : '';

        return mb_substr($name, 0, 255 - mb_strlen($suffix)).$suffix;
    }
}
