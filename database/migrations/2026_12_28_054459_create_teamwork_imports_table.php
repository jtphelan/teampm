<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which TeamPM record each Teamwork record became, so an import can be repeated without duplicating anything and
     * old Teamwork links can be pointed at their new home.
     */
    public function up(): void
    {
        Schema::create('teamwork_imports', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->string('importable_type');
            $table->unsignedBigInteger('importable_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['source_type', 'source_id']);
            $table->index(['importable_type', 'importable_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('teamwork_imports');
    }
};
