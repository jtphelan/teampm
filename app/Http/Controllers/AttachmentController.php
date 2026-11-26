<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    /**
     * Content types a browser could render or run; these files are always served as opaque bytes.
     *
     * @var list<string>
     */
    private const array RISKY_TYPES = [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'text/xml',
        'application/xml',
        'text/javascript',
        'application/javascript',
        'application/x-javascript',
        'application/ecmascript',
        'text/ecmascript',
    ];

    /**
     * Download an attachment the user may view. Files on the other side, or on hidden tasks, do not exist (404).
     *
     * On R2 (an s3 disk) this redirects to a 5-minute temporary URL whose response is forced to download; otherwise the
     * file is streamed as a download. Either way the content type is one a browser won't render as a page or script.
     */
    public function show(Attachment $attachment): RedirectResponse|StreamedResponse
    {
        Gate::authorize('view', $attachment);

        $disk = Storage::disk($attachment->disk);
        $contentType = $this->safeContentType($attachment->mime_type);

        if (config("filesystems.disks.{$attachment->disk}.driver") === 's3') {
            return redirect()->away($disk->temporaryUrl($attachment->path, now()->addMinutes(5), [
                'ResponseContentDisposition' => HeaderUtils::makeDisposition(
                    HeaderUtils::DISPOSITION_ATTACHMENT,
                    $attachment->original_name,
                    $this->asciiFallbackName($attachment->original_name),
                ),
                'ResponseContentType' => $contentType,
            ]));
        }

        return $disk->download($attachment->path, $attachment->original_name, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The stored type, unless a browser could render or run it (HTML, SVG, XML or script).
     */
    private function safeContentType(string $mimeType): string
    {
        $type = strtolower(trim(Str::before($mimeType, ';')));

        if ($type === '' || in_array($type, self::RISKY_TYPES, true) || str_ends_with($type, '+xml')) {
            return 'application/octet-stream';
        }

        return $type;
    }

    /**
     * An ASCII-only version of the file name for clients that ignore the UTF-8 filename* parameter.
     */
    private function asciiFallbackName(string $name): string
    {
        $fallback = (string) preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '', Str::ascii($name));

        return trim($fallback) === '' ? 'download' : $fallback;
    }
}
