<?php

namespace App\Actions\Import\Teamwork;

use App\Actions\SanitizeHtml;
use App\Enums\AttachmentAudience;
use App\Models\Notebook;
use App\Models\Project;
use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns a project's Teamwork notebooks, messages and links into TeamPM notebooks for the source's side. Replies and
 * comments follow the text under a Discussion heading.
 *
 * Anything Teamwork kept private becomes Admins only. That includes private comments on tasks, gathered in one notebook:
 * TeamPM has no private comments, and on the task's hidden side they would surface the day someone unhides the task.
 */
class ImportTeamworkNotebooks
{
    public function __construct(
        private ImportLedger $ledger,
        private ImportReport $report,
        private StagedSite $site,
        private ConvertTeamworkContent $convert,
        private SanitizeHtml $sanitizeHtml,
        #[Config('services.teamwork.site')] private ?string $host,
    ) {}

    /**
     * @param  list<array{teamwork_id: int, audience: AttachmentAudience}>  $sources
     */
    public function handle(Project $project, array $sources, ImportedPeople $people): void
    {
        foreach ($sources as $source) {
            $this->notebooks($project, $source, $people);
            $this->messages($project, $source, $people);
            $this->links($project, $source, $people);
        }

        foreach ($sources as $source) {
            $this->fileComments($project, $source, $people);
        }

        $this->privateComments($project, array_column($sources, 'teamwork_id'), $people);
    }

    /**
     * @param  array{teamwork_id: int, audience: AttachmentAudience}  $source
     */
    private function notebooks(Project $project, array $source, ImportedPeople $people): void
    {
        foreach ($this->site->where('notebooks', 'projectId', $source['teamwork_id']) as $row) {
            if ($row['deleted'] || $this->ledger->find('notebook', $row['id']) !== null) {
                continue;
            }

            $readers = $this->isPrivateNotebook($row) ? AttachmentAudience::AdminsOnly : $source['audience'];
            $comments = collect($this->site->commentsOn('notebook', $row['id']))->filter(fn (array $comment): bool => $readers === AttachmentAudience::AdminsOnly || ! $comment['isPrivate']);

            $this->create('notebook', $row['id'], $project, $readers, $people, [
                'title' => $row['name'],
                'body' => $this->convert->html($row['contents']).$this->discussion($comments->map(fn (array $comment): array => [
                    'personId' => $comment['postedByUserId'], 'at' => $comment['postedDateTime'], 'html' => $comment['htmlBody'] ?: $comment['body'],
                ])->all(), $people, $readers),
                'authorId' => $row['createdBy']['id'] ?? null,
                'createdAt' => $row['createdAt'] ?? $row['dateCreated'],
                'updatedAt' => $row['updatedAt'] ?? $row['dateUpdated'],
            ]);
        }
    }

    /**
     * @param  array{teamwork_id: int, audience: AttachmentAudience}  $source
     */
    private function messages(Project $project, array $source, ImportedPeople $people): void
    {
        foreach ($this->site->where('messages', 'projectId', $source['teamwork_id']) as $row) {
            if ($this->ledger->find('message', $row['id']) !== null) {
                continue;
            }

            $readers = $row['lockdown'] === null ? $source['audience'] : AttachmentAudience::AdminsOnly;
            $replies = $this->site->all('message-replies')->filter(fn (array $reply): bool => ($reply['message']['id'] ?? null) === $row['id'] && $reply['status'] === 'active')
                ->sortBy('createdAt')->values();
            $authorId = $row['author']['id'] ?? null;

            $this->create('message', $row['id'], $project, $readers, $people, [
                'title' => $row['title'],
                'body' => '<p><em>Message from '.e($people->nameFor($authorId, $readers)).', '.$this->date($row['createdAt']).'</em></p>'
                    .$this->convert->html($row['body'])
                    .$this->discussion($replies->map(fn (array $reply): array => [
                        'personId' => $reply['author']['id'] ?? null, 'at' => $reply['createdAt'], 'html' => $reply['body'],
                    ])->all(), $people, $readers),
                'authorId' => $authorId,
                'createdAt' => $row['createdAt'],
                'updatedAt' => $row['updatedAt'] ?? $row['createdAt'],
            ]);
        }
    }

    /**
     * One notebook lists a source's links, and another its private ones.
     *
     * @param  array{teamwork_id: int, audience: AttachmentAudience}  $source
     */
    private function links(Project $project, array $source, ImportedPeople $people): void
    {
        $links = $this->site->where('links', 'project-id', $source['teamwork_id'])
            ->filter(fn (array $link): bool => $this->ledger->find('link', (int) $link['id']) === null);

        foreach ($links->groupBy(fn (array $link): string => (string) $link['private'] === '0' ? 'shared' : 'private') as $kind => $group) {
            $first = $group->firstOrFail();
            $items = $group->sortBy('name')->map(function (array $link): string {
                $name = trim((string) $link['name']) ?: (string) $link['code'];
                $label = preg_match('#^https?://#i', (string) $link['code']) === 1 ? '<a href="'.e($link['code']).'">'.e($name).'</a>' : e("{$name}: {$link['code']}");

                return '<li>'.$label.(blank($link['description']) ? '' : ': '.e(strip_tags((string) $link['description']))).'</li>';
            });

            $notebook = $this->create('link', (int) $first['id'], $project, $kind === 'private' ? AttachmentAudience::AdminsOnly : $source['audience'], $people, [
                'title' => $kind === 'private' ? 'Private links' : 'Links',
                'body' => $this->convert->html('<ul>'.$items->implode('').'</ul>'),
                'authorId' => (int) $first['created-by-userId'],
                'createdAt' => $group->min('created-date'),
                'updatedAt' => $group->max('updated-date') ?: $group->max('created-date'),
            ]);

            foreach ($group->skip(1) as $link) {
                $this->ledger->remember('link', (int) $link['id'], $notebook);
            }
        }
    }

    /**
     * Gather the comments on files that sit on no task, which have nowhere else to go.
     *
     * @param  array{teamwork_id: int, audience: AttachmentAudience}  $source
     */
    private function fileComments(Project $project, array $source, ImportedPeople $people): void
    {
        $this->gather('file-comment', 'Comments on files (Teamwork)', $project, $source['audience'], $people, $this->site->where('comments', 'projectId', $source['teamwork_id'])
            ->filter(fn (array $comment): bool => $comment['objectType'] === 'file' && ! $comment['isPrivate'] && ! $comment['deleted']
                && $this->ledger->find('comment', $comment['id']) === null && $this->ledger->find('file-comment', $comment['id']) === null)->all());
    }

    /**
     * Gather the private comments of the project that no other notebook already shows to admins.
     *
     * @param  list<int>  $sourceIds
     */
    private function privateComments(Project $project, array $sourceIds, ImportedPeople $people): void
    {
        $comments = collect($sourceIds)->flatMap(fn (int $sourceId): Collection => $this->site->where('comments', 'projectId', $sourceId))
            ->filter(fn (array $comment): bool => $comment['isPrivate'] && ! $comment['deleted']
                && $this->ledger->find('private-comment', $comment['id']) === null
                && ! ($comment['objectType'] === 'notebook' && $this->isPrivateNotebook($this->site->all('notebooks')[$comment['objectId']] ?? [])));

        if ($this->gather('private-comment', 'Private comments (Teamwork)', $project, AttachmentAudience::AdminsOnly, $people, $comments->all())) {
            $this->report->note('Private comments moved to an Admins only notebook', "{$project->name}: {$comments->count()}");
        }
    }

    /**
     * Put comments that have no task to go on in a notebook of their own, each under what it was about.
     *
     * @param  array<int, array<string, mixed>>  $rows  the comments
     * @return bool whether there were any
     */
    private function gather(string $type, string $title, Project $project, AttachmentAudience $readers, ImportedPeople $people, array $rows): bool
    {
        if ($rows === []) {
            return false;
        }

        $comments = collect($rows)->sortBy('postedDateTime')->values();
        $body = $comments->map(fn (array $comment): string => '<h3>'.$this->subject($comment).'</h3>'
            .$this->entry($comment['postedByUserId'], $comment['postedDateTime'], $comment['htmlBody'] ?: $comment['body'], $people, $readers))->implode('');

        $notebook = $this->create($type, $comments->firstOrFail()['id'], $project, $readers, $people, [
            'title' => $title,
            'body' => $body,
            'authorId' => null,
            'createdAt' => $comments->min('postedDateTime'),
            'updatedAt' => $comments->max('postedDateTime'),
        ]);

        foreach ($comments->skip(1) as $comment) {
            $this->ledger->remember($type, $comment['id'], $notebook);
        }

        return true;
    }

    /**
     * What a comment was about, linked when it was a task.
     *
     * @param  array<string, mixed>  $comment
     */
    private function subject(array $comment): string
    {
        $id = $comment['objectId'];

        return match ($comment['objectType']) {
            'task' => $this->convert->html("<a href=\"https://{$this->host}/app/tasks/{$id}\">".e($this->site->all('tasks')[$id]['name'] ?? 'A deleted task').'</a>'),
            'file' => 'File: '.e($this->site->all('files')[$id]['displayName'] ?? 'deleted'),
            'notebook' => 'Notebook: '.e($this->site->all('notebooks')[$id]['name'] ?? 'deleted'),
            default => Str::headline((string) $comment['objectType']),
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function discussion(array $entries, ImportedPeople $people, AttachmentAudience $readers): string
    {
        return $entries === [] ? '' : '<h2>Discussion</h2>'
            .collect($entries)->map(fn (array $entry): string => $this->entry($entry['personId'], $entry['at'], $entry['html'], $people, $readers))->implode('');
    }

    private function entry(?int $personId, string $at, ?string $html, ImportedPeople $people, AttachmentAudience $readers): string
    {
        return '<p><strong>'.e($people->nameFor($personId, $readers)).'</strong>, '.$this->date($at).'</p>'.$this->convert->html($html);
    }

    private function date(string $at): string
    {
        return Carbon::parse($at)->format('M j, Y');
    }

    /**
     * Private to some people, or marked as holding secure content.
     *
     * @param  array<string, mixed>  $row
     */
    private function isPrivateNotebook(array $row): bool
    {
        return ($row['isPrivate'] ?? false) || ($row['secureContent'] ?? false);
    }

    /**
     * Create a notebook for those readers.
     *
     * @param  array{title: string, body: string, authorId: int|null, createdAt: string, updatedAt: string}  $data
     */
    private function create(string $type, int $sourceId, Project $project, AttachmentAudience $readers, ImportedPeople $people, array $data): Notebook
    {
        $author = $people->user($data['authorId']);
        $this->report->added($project->name, 'notebooks');

        return $this->ledger->create($type, $sourceId, new Notebook, [
            'project_id' => $project->id,
            'title' => Str::limit(Str::squish($data['title']), 250) ?: 'Untitled',
            'body' => $data['body'],
            'body_text' => $this->sanitizeHtml->toPlainText($data['body']),
            'audience' => $readers,
            // A notebook shows its author's name, so one its readers may not know is left to the owner.
            'author_id' => $people->isKnownTo($author, $readers) ? $author->id : $people->owner->id,
            'created_at' => Carbon::parse($data['createdAt']),
            'updated_at' => Carbon::parse($data['updatedAt']),
        ]);
    }
}
