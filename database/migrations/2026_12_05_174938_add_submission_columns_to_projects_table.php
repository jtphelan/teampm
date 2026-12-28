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
        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('accepts_submissions')->default(false)->after('description');
            $table->string('submission_slug', 60)->nullable()->unique()->after('accepts_submissions');
            $table->foreignId('intake_task_list_id')->nullable()->after('submission_slug')
                ->constrained('task_lists')->nullOnDelete();
            $table->json('submission_domains')->nullable()->after('intake_task_list_id');
            $table->char('submission_api_key_hash', 64)->nullable()->unique()->after('submission_domains');
            $table->string('submission_api_key_hint', 8)->nullable()->after('submission_api_key_hash');
            $table->timestamp('submission_api_key_created_at')->nullable()->after('submission_api_key_hint');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('intake_task_list_id');
            $table->dropUnique(['submission_slug']);
            $table->dropUnique(['submission_api_key_hash']);
            $table->dropColumn([
                'accepts_submissions',
                'submission_slug',
                'submission_domains',
                'submission_api_key_hash',
                'submission_api_key_hint',
                'submission_api_key_created_at',
            ]);
        });
    }
};
