<?php

namespace Tests\Feature\Models;

use App\Jobs\ProcessInboundEmail;
use App\Models\InboundEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InboundEmailPruningTest extends TestCase
{
    use RefreshDatabase;

    public function test_pruning_deletes_old_records_and_their_payload_files(): void
    {
        Storage::fake(ProcessInboundEmail::PAYLOAD_DISK);
        $this->freezeTime();
        $old = InboundEmail::factory()->create(['created_at' => now()->subDays(91)]);
        $recent = InboundEmail::factory()->create(['created_at' => now()->subDays(10)]);
        Storage::disk(ProcessInboundEmail::PAYLOAD_DISK)->put($old->payload_path, '{}');
        Storage::disk(ProcessInboundEmail::PAYLOAD_DISK)->put($recent->payload_path, '{}');

        $this->artisan('model:prune', ['--model' => [InboundEmail::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        Storage::disk(ProcessInboundEmail::PAYLOAD_DISK)->assertMissing($old->payload_path);
        Storage::disk(ProcessInboundEmail::PAYLOAD_DISK)->assertExists($recent->payload_path);
    }
}
