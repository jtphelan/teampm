<?php

namespace App\Actions\Import\Teamwork;

use App\Actions\SanitizeHtml;
use App\Models\Comment;
use App\Models\Notebook;
use App\Models\Task;
use Illuminate\Container\Attributes\Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Points links to Teamwork tasks at the TeamPM tasks they became. Links to anything that wasn't imported are left alone.
 */
class RewriteTeamworkLinks
{
    public function __construct(
        private ImportLedger $ledger,
        private SanitizeHtml $sanitizeHtml,
        #[Config('services.teamwork.site')] private ?string $host,
    ) {}

    /**
     * @return int how many links now lead to TeamPM
     */
    public function handle(): int
    {
        $projectIds = Task::query()->withTrashed()->whereKey(array_values($this->ledger->all('task')))->pluck('project_id', 'id');
        $pattern = '~https?://'.preg_quote((string) $this->host, '~').'/(?:index\.cfm)?(?:app/|#/?)?tasks/(\d+)[^\s"<]*~i';
        $links = 0;
        $rewrite = function (string $html) use ($pattern, $projectIds, &$links): string {
            return (string) preg_replace_callback($pattern, function (array $match) use ($projectIds, &$links): string {
                $taskId = $this->ledger->find('task', (int) $match[1]);

                if ($taskId === null || ! $projectIds->has($taskId)) {
                    return $match[0];
                }

                $links++;

                return route('projects.tasks.show', [$projectIds[$taskId], $taskId]);
            }, $html);
        };

        foreach ([[Task::class, ['client_description', 'subcontractor_description']], [Comment::class, ['body']], [Notebook::class, ['body']]] as [$model, $columns]) {
            $model::query()
                ->whereIn('id', fn ($query) => $query->select('importable_id')->from('teamwork_imports')->where('importable_type', (new $model)->getMorphClass()))
                ->where(function (Builder $query) use ($columns): void {
                    foreach ($columns as $column) {
                        $query->orWhereLike($column, "%{$this->host}%");
                    }
                })
                ->lazyById(200)
                ->each(function (Model $record) use ($columns, $rewrite): void {
                    foreach ($columns as $column) {
                        $html = $record->getAttribute($column);

                        if (is_string($html)) {
                            $record->setAttribute($column, $rewrite($html));
                        }
                    }

                    if ($record->isDirty('body')) {
                        $record->setAttribute('body_text', $this->sanitizeHtml->toPlainText((string) $record->getAttribute('body')));
                    }

                    $record->timestamps = false;
                    $record->save();
                });
        }

        return $links;
    }
}
