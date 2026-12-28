<?php

namespace App\Actions\Import\Teamwork;

use App\Actions\Attachments\Concerns\DescribesStoredFiles;
use App\Actions\Attachments\StoreAttachment;
use App\Actions\SanitizeHtml;
use App\Enums\AttachmentAudience;
use App\Enums\Side;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Task;
use finfo;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\File;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Adds the Teamwork files that have been downloaded to the staging area, and leaves the rest for a later run. It only
 * needs the records to be imported already, so files can follow days after them.
 *
 * A file goes where Teamwork showed it: on its comment, otherwise its task, otherwise the project. Private files, and
 * files on private comments, become project files for admins only. Pasted images are attached to the text they were in,
 * and their links are pointed at the copy.
 */
class ImportTeamworkFiles
{
    use DescribesStoredFiles;

    /**
     * Images still linked to on Teamwork, by address.
     *
     * @var array<string, true>
     */
    private array $waitingImages = [];

    public function __construct(
        private ImportLedger $ledger,
        private ImportReport $report,
        private StagedSite $site,
        private TeamworkStaging $staging,
        private SanitizeHtml $sanitizeHtml,
        private Filesystems $filesystems,
    ) {}

    /**
     * Where a file's contents are staged.
     */
    public static function filePath(int $fileId): string
    {
        return "files/{$fileId}";
    }

    /**
     * Where a pasted image's contents are staged.
     */
    public static function imagePath(string $url): string
    {
        return 'images/'.sha1($url);
    }

    /**
     * @param  array<int, AttachmentAudience>  $audiences  who each imported Teamwork project is for
     */
    public function handle(array $audiences, ImportedPeople $people): void
    {
        $this->files($audiences, $people);
        $this->images($people);
    }

    /**
     * @param  array<int, AttachmentAudience>  $audiences
     */
    private function files(array $audiences, ImportedPeople $people): void
    {
        $waiting = 0;
        $categories = $this->site->all('file-categories')->pluck('name', 'id');
        $commentsByFile = $this->site->all('comments')->reject(fn (array $comment): bool => $comment['deleted'])
            ->flatMap(fn (array $comment): array => array_map(fn (int $fileId): array => ['fileId' => $fileId, 'comment' => $comment], $comment['fileIds'] ?? []))->groupBy('fileId');
        $tasksByFile = $this->site->all('tasks')
            ->flatMap(fn (array $task): array => array_map(fn (array $file): array => ['fileId' => $file['id'], 'taskId' => $task['id']], $task['attachments'] ?? []))->groupBy('fileId');

        foreach ($this->site->all('files') as $id => $row) {
            $projectId = $this->ledger->find('project', $row['projectId']);
            $audience = $audiences[$row['projectId']] ?? null;

            if ($projectId === null || $audience === null || $this->ledger->find('file', $id) !== null) {
                continue;
            }

            if (! is_file($this->staging->path(self::filePath($id)))) {
                $waiting++;

                continue;
            }

            $name = (string) ($row['originalName'] ?: $row['displayName']);
            $attributes = [
                ...$this->placement($row, array_values($commentsByFile->get($id, new Collection)->all()), array_values($tasksByFile->get($id, new Collection)->all()), $projectId, $audience),
                'uploader_id' => $people->user($row['uploadedByUserID'])->id,
                'created_at' => Carbon::parse($row['uploadedAt']),
                'updated_at' => Carbon::parse($row['uploadedAt']),
            ];

            if ($attributes['task_id'] === null) {
                $attributes['folder'] = Str::limit((string) ($categories[$row['categoryId'] ?? 0] ?? ''), 97) ?: null;
            }

            $attachment = $this->store($this->staging->path(self::filePath($id)), $name, $attributes, fn (Attachment $attachment) => $this->ledger->remember('file', $id, $attachment));
            $this->report->added($attachment->loadMissing('project')->project->name, 'files');
        }

        if ($waiting > 0) {
            $this->report->note('Files not downloaded yet; import again once they are', (string) $waiting);
        }
    }

    /**
     * Which record a file belongs to and who may see it.
     *
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $comments  the comments it is on, each under "comment"
     * @param  list<array<string, mixed>>  $tasks  the tasks it is on, each under "taskId"
     * @return array{project_id: int, task_id: int|null, comment_id: int|null, audience: AttachmentAudience}
     */
    private function placement(array $row, array $comments, array $tasks, int $projectId, AttachmentAudience $audience): array
    {
        $forAdmins = ['project_id' => $projectId, 'task_id' => null, 'comment_id' => null, 'audience' => AttachmentAudience::AdminsOnly];

        if ($row['isPrivate'] || collect($comments)->contains(fn (array $use): bool => (bool) $use['comment']['isPrivate'])) {
            return $forAdmins;
        }

        $commentId = collect($comments)->map(fn (array $use): ?int => $this->ledger->find('comment', $use['comment']['id']))->filter()->first();

        if ($commentId !== null) {
            $comment = Comment::query()->with('task')->findOrFail($commentId);

            return ['project_id' => $comment->task->project_id, 'task_id' => $comment->task_id, 'comment_id' => $comment->id, 'audience' => AttachmentAudience::forSide($comment->side)];
        }

        $taskId = collect($tasks)->map(fn (array $use): ?int => $this->ledger->find('task', $use['taskId']))->filter()->first();

        return $taskId === null
            ? [...$forAdmins, 'audience' => $audience]
            : ['project_id' => Task::query()->whereKey($taskId)->valueOrFail('project_id'), 'task_id' => $taskId, 'comment_id' => null, 'audience' => $audience];
    }

    /**
     * Attach the downloaded images that imported text still links to on Teamwork.
     */
    private function images(ImportedPeople $people): void
    {
        $this->waitingImages = [];

        foreach ([[Task::class, ['client_description', 'subcontractor_description']], [Comment::class, ['body']], [Notebook::class, ['body']]] as [$model, $columns]) {
            foreach ($columns as $column) {
                $model::query()
                    ->whereIn('id', fn ($query) => $query->select('importable_id')->from('teamwork_imports')->where('importable_type', (new $model)->getMorphClass()))
                    ->whereLike($column, '%>'.ConvertTeamworkContent::IMAGE_LABEL.'%')
                    ->lazyById(100)
                    ->each(function (Model $record) use ($column, $people): void {
                        DB::transaction(fn () => $this->imagesIn($record, $column, $people));
                    });
            }
        }

        $this->noteWaitingImages();
    }

    private function noteWaitingImages(): void
    {
        if ($this->waitingImages !== []) {
            $this->report->note('Pasted images not downloaded yet; import again once they are', (string) count($this->waitingImages));
        }
    }

    private function imagesIn(Model $record, string $column, ImportedPeople $people): void
    {
        $pattern = '~<a href="([^"]+)"([^>]*)>'.ConvertTeamworkContent::IMAGE_LABEL.'([^<]*)</a>~';

        $html = preg_replace_callback($pattern, function (array $match) use ($record, $column, $people): string {
            $url = html_entity_decode($match[1]);
            $path = $this->staging->path(self::imagePath($url));

            if (! is_file($path)) {
                if (! str_starts_with($url, url('/'))) {
                    $this->waitingImages[$url] = true;
                }

                return $match[0];
            }

            $name = html_entity_decode($match[3]);
            $extension = pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION);
            $name = pathinfo($name, PATHINFO_EXTENSION) === '' && $extension !== '' ? "{$name}.{$extension}" : $name;

            $attachment = $this->store($path, $name, [
                ...match (true) {
                    $record instanceof Task => ['project_id' => $record->project_id, 'task_id' => $record->id, 'comment_id' => null, 'uploader_id' => $record->creator_id, 'audience' => AttachmentAudience::forSide($column === Side::Client->descriptionColumn() ? Side::Client : Side::Subcontractor)],
                    $record instanceof Comment => ['project_id' => $record->loadMissing('task')->task->project_id, 'task_id' => $record->task_id, 'comment_id' => $record->id, 'uploader_id' => $record->author_id, 'audience' => AttachmentAudience::forSide($record->side)],
                    $record instanceof Notebook => ['project_id' => $record->project_id, 'task_id' => null, 'comment_id' => null, 'folder' => 'Notebook images', 'uploader_id' => $people->owner->id, 'audience' => $record->audience],
                    default => throw new RuntimeException('Images only sit in tasks, comments and notebooks.'),
                },
                'created_at' => $record->getAttribute('created_at'),
                'updated_at' => $record->getAttribute('created_at'),
            ]);
            $this->report->added($attachment->loadMissing('project')->project->name, 'images');

            return '<a href="'.e(route('attachments.show', $attachment)).'"'.$match[2].'>'.ConvertTeamworkContent::IMAGE_LABEL.$match[3].'</a>';
        }, (string) $record->getAttribute($column));

        $record->setAttribute($column, $html);

        if ($record->isDirty('body')) {
            $record->setAttribute('body_text', $this->sanitizeHtml->toPlainText((string) $html));
        }

        $record->timestamps = false;
        $record->save();
    }

    /**
     * Copy a staged file to the attachments disk and record it, or leave no trace. Files larger than the upload limit
     * are fine here; they are copied as a stream.
     *
     * @param  array<string, mixed>  $attributes
     * @param  (callable(Attachment): void)|null  $remember
     */
    private function store(string $stagedPath, string $name, array $attributes, ?callable $remember = null): Attachment
    {
        $disk = $this->filesystems->disk(StoreAttachment::DISK);
        $path = ($attributes['task_id'] === null ? "projects/{$attributes['project_id']}" : "tasks/{$attributes['task_id']}").'/'.Str::ulid();

        if ($disk->putFileAs(dirname($path), new File($stagedPath), basename($path)) === false) {
            throw new RuntimeException("Couldn't store {$name}.");
        }

        try {
            return DB::transaction(function () use ($stagedPath, $name, $path, $attributes, $remember): Attachment {
                $attachment = new Attachment;
                $attachment->timestamps = false;
                $attachment->forceFill([
                    'disk' => StoreAttachment::DISK,
                    'path' => $path,
                    'original_name' => $this->cleanName($name),
                    'mime_type' => (new finfo(FILEINFO_MIME_TYPE))->file($stagedPath) ?: 'application/octet-stream',
                    'size' => (int) filesize($stagedPath),
                    'checksum_sha256' => (string) hash_file('sha256', $stagedPath),
                    ...$attributes,
                ])->save();

                if ($remember !== null) {
                    $remember($attachment);
                    $this->ledger->flush();
                }

                return $attachment;
            });
        } catch (Throwable $exception) {
            $disk->delete($path);
            $this->ledger->reset();

            throw $exception;
        }
    }
}
