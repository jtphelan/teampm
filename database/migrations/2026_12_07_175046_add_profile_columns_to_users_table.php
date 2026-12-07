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
            $table->string('work_phone', 20)->nullable()->after('timezone');
            $table->string('mobile_phone', 20)->nullable()->after('work_phone');
            $table->string('avatar_path')->nullable()->after('mobile_phone');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['work_phone', 'mobile_phone', 'avatar_path']);
        });
    }
};
