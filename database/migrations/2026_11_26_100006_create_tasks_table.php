<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->foreignId('task_list_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->text('client_description')->nullable();
            $table->text('subcontractor_description')->nullable();
            $table->string('status')->default('not_started');
            $table->unsignedTinyInteger('priority')->default(2);
            $table->date('due_on')->nullable();
            $table->unsignedInteger('estimated_minutes')->nullable();
            $table->boolean('hidden_from_clients')->default(false);
            $table->boolean('hidden_from_subcontractors')->default(false);
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['task_list_id', 'position']);
            $table->index(['project_id', 'status']);
            $table->index(['project_id', 'due_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};
