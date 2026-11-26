<?php

namespace Tests\Feature\Security;

use App\Enums\Side;
use App\Models\Attachment;
use App\Models\Comment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Notifications\Concerns\InspectsTaskMail;
use Tests\Feature\Security\Concerns\InteractsWithLeakCanaries;
use Tests\TestCase;

/**
 * Release gate: when an admin transfers a client comment to the subcontractors with edited text and some of its files,
 * the subcontractors get exactly what was posted, and nothing of the original: not its wording, its author or the
 * files left unticked.
 */
class LeakCanaryTransferTest extends TestCase
{
    use InspectsTaskMail, InteractsWithLeakCanaries, RefreshDatabase;

    /**
     * What the original client comment carries that the transfer leaves behind.
     *
     * @var array<string, string>
     */
    private const array ORIGINAL_ONLY = [
        'original wording the admin changed' => 'CLIENTSECRET-ORIGINAL-WORDING',
        'original author name' => 'Quinn CLIENTSECRET-NAME',
        'unticked file' => 'CLIENTSECRET-UNTICKED-invoice.pdf',
        'transfer source link' => 'Transferred from',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureReplyAddresses();
    }

    public function test_the_subcontractor_sees_only_the_edited_text_and_the_ticked_file(): void
    {
        $fixture = $this->seedLeakCanaryProject();
        [$source, $ticked] = $this->clientCommentWithTwoFiles($fixture);

        Livewire::actingAs($fixture->admin)->test('comments.thread', ['task' => $fixture->sharedTask])
            ->call('startTransfer', $source->id)
            ->set('body', '<p>TRANSFER-EDITED-TEXT: please swap the hero photo.</p>')
            ->set('copyAttachmentIds', [(string) $ticked->id])
            ->call('post')
            ->assertHasNoErrors();

        $canaries = [...$fixture->canariesHiddenFrom($fixture->subcontractor), ...self::ORIGINAL_ONLY];
        $thread = Livewire::actingAs($fixture->subcontractor)->test('comments.thread', ['task' => $fixture->sharedTask]);
        $thread->assertSee(['TRANSFER-EDITED-TEXT: please swap the hero photo.', 'TRANSFER-TICKED-brief.pdf']);
        $this->assertComponentHasNoCanaries($thread, $canaries, 'subcontractor: comment thread after the transfer');

        $page = $this->actingAs($fixture->subcontractor)->get(route('projects.tasks.show', [$fixture->project, $fixture->sharedTask]));
        $page->assertOk()->assertSee('TRANSFER-EDITED-TEXT');
        $this->assertNoCanaries((string) $page->getContent(), $canaries, 'subcontractor: task page after the transfer');

        $email = $this->sentEmailTo($fixture->subcontractor->email);
        $mail = implode("\n", [(string) $email->getSubject(), $email->getHeaders()->toString(), (string) $email->getHtmlBody(), (string) $email->getTextBody()]);
        $this->assertStringContainsString('TRANSFER-EDITED-TEXT', $mail);
        $this->assertStringContainsString('TRANSFER-TICKED-brief.pdf', $mail);
        $this->assertNoCanaries($mail, $canaries, 'subcontractor: email about the transferred comment');
    }

    public function test_the_subcontractor_can_download_only_the_copy_of_the_ticked_file(): void
    {
        $fixture = $this->seedLeakCanaryProject();
        [$source, $ticked, $unticked] = $this->clientCommentWithTwoFiles($fixture);

        Livewire::actingAs($fixture->admin)->test('comments.thread', ['task' => $fixture->sharedTask])
            ->call('startTransfer', $source->id)
            ->set('body', '<p>TRANSFER-EDITED-TEXT</p>')
            ->set('copyAttachmentIds', [(string) $ticked->id])
            ->call('post');

        $copy = Comment::query()->where('transferred_from_id', $source->id)->sole()->attachments()->sole();
        $this->actingAs($fixture->subcontractor)->get(route('attachments.show', $copy))->assertOk()->assertDownload('TRANSFER-TICKED-brief.pdf');
        $this->actingAs($fixture->subcontractor)->get(route('attachments.show', $ticked))->assertNotFound();
        $this->actingAs($fixture->subcontractor)->get(route('attachments.show', $unticked))->assertNotFound();
    }

    /**
     * A client comment with the wording the admin will change and two files, only the first of which gets ticked.
     *
     * @return array{Comment, Attachment, Attachment}
     */
    private function clientCommentWithTwoFiles(LeakCanaryProject $fixture): array
    {
        $source = Comment::factory()->for($fixture->sharedTask)->for($fixture->client, 'author')->create([
            'side' => Side::Client,
            'body' => '<p>CLIENTSECRET-ORIGINAL-WORDING: please swap the hero photo.</p>',
            'body_text' => 'CLIENTSECRET-ORIGINAL-WORDING: please swap the hero photo.',
        ]);

        return [$source, $this->fileOn($source, 'TRANSFER-TICKED-brief.pdf'), $this->fileOn($source, 'CLIENTSECRET-UNTICKED-invoice.pdf')];
    }

    private function fileOn(Comment $comment, string $name): Attachment
    {
        $path = 'tasks/'.$comment->task_id.'/'.Str::ulid();
        Storage::disk('attachments')->put($path, 'contents of '.$name);

        return Attachment::factory()->forComment($comment)->for($comment->author, 'uploader')->create(['original_name' => $name, 'path' => $path]);
    }
}
