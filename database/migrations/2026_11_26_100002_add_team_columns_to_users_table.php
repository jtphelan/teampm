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
        Schema::table('users', function (Blueprint $table) {
            $table->string('type')->default('client')->after('email')->index();
            $table->foreignId('company_id')->nullable()->after('type')->constrained()->restrictOnDelete();
            $table->string('timezone')->default('America/Chicago')->after('company_id');
            $table->timestamp('deactivated_at')->nullable()->after('timezone');
            $table->unsignedSmallInteger('reply_token_version')->default(1)->after('deactivated_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropIndex(['type']);
            $table->dropColumn(['type', 'timezone', 'deactivated_at', 'reply_token_version']);
        });
    }
};
