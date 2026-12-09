<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Activities are an append-only log of what happened in a project. Each one points at the records it is about;
     * Activity::visibleTo() hides it unless the viewer may see every one of them. Tasks, comments and notebooks are
     * only ever soft-deleted, so their keys restrict deletes. Lists, files and time entries can be deleted for good,
     * and their activities go with them: they are derived log rows, not data anyone else depends on.
     */
    public function up(): void
    {
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 60);
            $table->string('audience', 20);
            $table->foreignId('task_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('comment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('notebook_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('task_list_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('attachment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('time_entry_id')->nullable()->constrained()->cascadeOnDelete();
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['project_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('activities');
    }
};
