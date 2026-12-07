<?php

namespace Tests\Feature\Database;

use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProjectFilesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const string MIGRATION = 'database/migrations/2026_11_27_020556_add_project_files_to_attachments_table.php';

    public function test_existing_task_files_get_their_tasks_project(): void
    {
        $task = Task::factory()->for(TaskList::factory())->create();
        $uploader = User::factory()->admin()->create();
        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]);

        DB::table('attachments')->insert([
            'task_id' => $task->id,
            'audience' => 'client',
            'disk' => 'attachments',
            'path' => 'tasks/'.$task->id.'/legacy',
            'original_name' => 'legacy.pdf',
            'mime_type' => 'application/pdf',
            'size' => 10,
            'uploader_id' => $uploader->id,
        ]);

        Artisan::call('migrate', ['--path' => self::MIGRATION, '--force' => true]);

        $this->assertSame($task->project_id, (int) DB::table('attachments')->value('project_id'));
        $this->assertNull(DB::table('attachments')->value('folder'));
    }
}
