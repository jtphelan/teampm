<?php

namespace App\Models;

use App\Enums\SubmissionSource;
use Database\Factories\TaskSubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A task sent in through a project's public form or API. A submission from an address that hasn't been verified waits
 * here, with its files held on the local disk, until the emailed link is confirmed; every other submission is recorded
 * already confirmed, as an audit trail of where public tasks came from.
 *
 * @property int $id
 * @property int $project_id
 * @property SubmissionSource $source
 * @property string $email
 * @property string $name
 * @property string $title
 * @property string|null $description
 * @property list<array{path: string, name: string, size: int}>|null $files
 * @property string|null $token_hash
 * @property Carbon|null $expires_at
 * @property Carbon|null $confirmed_at
 * @property int|null $task_id
 * @property string|null $ip_address
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Task|null $task
 */
#[Fillable(['source', 'email', 'name', 'title', 'description', 'ip_address'])]
#[Hidden(['token_hash'])]
class TaskSubmission extends Model
{
    /** @use HasFactory<TaskSubmissionFactory> */
    use HasFactory, Prunable;

    /**
     * The disk that holds the files of submissions waiting for confirmation.
     */
    public const string FILES_DISK = 'local';

    /**
     * The folder on the files disk under which each pending submission gets its own folder.
     */
    public const string FILES_DIRECTORY = 'task-submissions';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => SubmissionSource::class,
            'files' => 'array',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Delete the held files, if any, from the local disk.
     */
    public function deleteHeldFiles(): void
    {
        static::deleteHeldPaths(array_column($this->files ?? [], 'path'));
    }

    /**
     * Delete held files together with the submission folders that hold them, so no empty folders are left behind.
     *
     * @param  array<int, string>  $paths
     */
    public static function deleteHeldPaths(array $paths): void
    {
        $disk = Storage::disk(self::FILES_DISK);

        foreach (array_unique(array_map(dirname(...), $paths)) as $directory) {
            if (str_starts_with($directory, self::FILES_DIRECTORY.'/')) {
                $disk->deleteDirectory($directory);
            }
        }
    }

    /**
     * Confirmed submissions are kept for 90 days; ones never confirmed for a week after their link expires.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('created_at', '<=', now()->subDays(90))
            ->orWhere(fn (Builder $query) => $query
                ->whereNull('confirmed_at')
                ->where('expires_at', '<=', now()->subDays(7)));
    }

    /**
     * Delete any held files along with the record.
     */
    protected function pruning(): void
    {
        $this->deleteHeldFiles();
    }
}
