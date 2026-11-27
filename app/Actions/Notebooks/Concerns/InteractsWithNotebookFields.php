<?php

namespace App\Actions\Notebooks\Concerns;

use App\Actions\SanitizeHtml;
use App\Enums\AttachmentAudience;
use Illuminate\Validation\Rule;

/**
 * Validation and normalization shared by the actions that write notebooks.
 *
 * @property-read SanitizeHtml $sanitizeHtml
 */
trait InteractsWithNotebookFields
{
    /**
     * The fields a notebook action accepts.
     *
     * @var list<string>
     */
    private const array NOTEBOOK_FIELDS = ['title', 'body', 'audience'];

    /**
     * @return array<string, list<mixed>>
     */
    private function notebookRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string'],
            'audience' => ['required', Rule::enum(AttachmentAudience::class)],
        ];
    }

    /**
     * The validated fields as model attributes: a trimmed title, sanitized HTML with its plain text, and the audience.
     *
     * @param  array{title: string, body?: string|null, audience: string|AttachmentAudience}  $validated
     * @return array{title: string, body: string, body_text: string, audience: AttachmentAudience}
     */
    private function notebookAttributes(array $validated): array
    {
        $body = $this->sanitizeHtml->handle((string) ($validated['body'] ?? ''));

        return [
            'title' => trim($validated['title']),
            'body' => $body,
            'body_text' => $this->sanitizeHtml->toPlainText($body),
            'audience' => $validated['audience'] instanceof AttachmentAudience
                ? $validated['audience']
                : AttachmentAudience::from($validated['audience']),
        ];
    }
}
