<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Let attachments belong to a project directly (project files) as well as to a task. Every attachment records its
     * project, backfilled from its task; project files have no task and may sit in a folder.
     */
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('id')->constrained()->restrictOnDelete();
            $table->string('folder', 100)->nullable()->after('comment_id');
        });

        DB::table('attachments')->update([
            'project_id' => DB::raw('(select tasks.project_id from tasks where tasks.id = attachments.task_id)'),
        ]);

        Schema::table('attachments', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable(false)->change();
            $table->foreignId('task_id')->nullable()->change();

            $table->index(['project_id', 'task_id']);
        });
    }

    /**
     * Reverse the migrations. Project files (attachments without a task) can't survive the rollback.
     */
    public function down(): void
    {
        if (DB::table('attachments')->whereNull('task_id')->exists()) {
            throw new RuntimeException('Delete the project files (attachments without a task) before rolling back.');
        }

        Schema::table('attachments', function (Blueprint $table) {
            $table->dropIndex(['project_id', 'task_id']);
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn('folder');
            $table->foreignId('task_id')->nullable(false)->change();
        });
    }
};
