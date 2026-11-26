<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\AttachmentAudience;
use App\Enums\UserType;
use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Policies\Concerns\InteractsWithPolicies;
use Tests\TestCase;

class AttachmentControllerTest extends TestCase
{
    use InteractsWithPolicies, RefreshDatabase;

    private function attachmentInProject(Project $project, AttachmentAudience $audience): Attachment
    {
        $task = Task::factory()->for(TaskList::factory()->for($project))->create();

        return Attachment::factory()->for($task)->forAudience($audience)->create();
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $attachment = Attachment::factory()->create();

        $this->get(route('attachments.show', $attachment))->assertRedirect(route('login'));
    }

    public function test_a_file_on_the_viewers_side_passes_authorization(): void
    {
        $project = Project::factory()->create();
        $attachment = $this->attachmentInProject($project, AttachmentAudience::Client);

        $this->actingAs($this->userOfType(UserType::Client, $project))
            ->get(route('attachments.show', $attachment))
            ->assertStatus(501);
    }

    public function test_a_file_on_the_other_side_gets_404(): void
    {
        $project = Project::factory()->create();
        $attachment = $this->attachmentInProject($project, AttachmentAudience::Subcontractor);

        $this->actingAs($this->userOfType(UserType::Client, $project))
            ->get(route('attachments.show', $attachment))
            ->assertNotFound();
    }
}
