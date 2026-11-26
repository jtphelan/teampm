<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: a file of the other side, of a task hidden from the viewer, of the trash or of another project does
 * not exist for the viewer (404), while every file they can see downloads.
 */
class LeakCanaryDownloadsTest extends TestCase
{
    use InteractsWithLeakCanaries, RefreshDatabase;

    #[DataProvider('viewers')]
    public function test_every_file_hidden_from_the_viewer_returns_404_without_canaries(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        foreach ($fixture->attachmentsHiddenFrom($viewer) as $name => $attachment) {
            $response = $this->actingAs($viewer)->get(route('attachments.show', $attachment));

            $response->assertNotFound();
            $this->assertNoCanaries((string) $response->getContent(), $fixture->canariesHiddenFrom($viewer), "{$role}: download of {$name}");
        }
    }

    #[DataProvider('viewers')]
    public function test_every_file_the_viewer_can_see_downloads(string $role): void
    {
        $fixture = $this->seedLeakCanaryProject();
        $viewer = $fixture->viewer($role);

        foreach ($fixture->attachmentsVisibleTo($viewer) as $name => $attachment) {
            $response = $this->actingAs($viewer)->get(route('attachments.show', $attachment));

            $response->assertOk()->assertDownload($name);
        }
    }
}
