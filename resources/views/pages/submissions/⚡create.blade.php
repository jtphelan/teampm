<?php

use App\Actions\Attachments\StoreAttachment;
use App\Actions\Submissions\SubmitTask;
use App\Enums\SubmissionOutcome;
use App\Enums\SubmissionSource;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/*
 * Guest page: a project's public request form. It is served only while the project takes submissions, and a disabled
 * form gives the same 404 as an unknown slug. The only project detail shown is its name. SubmitTask decides whether
 * the address may submit and whether it must be confirmed by email first.
 */
new #[Layout('layouts::auth'), Title('Send a request')] class extends Component
{
    use WithFileUploads;

    /**
     * Submissions sent faster than this after the form was shown are treated as bots and silently dropped.
     */
    private const int MIN_SECONDS_TO_SUBMIT = 3;

    #[Locked]
    public int $projectId;

    #[Locked]
    public int $startedAt;

    public string $email = '';

    public string $name = '';

    public string $title = '';

    public string $description = '';

    /**
     * @var array<int, TemporaryUploadedFile>
     */
    public array $attachments = [];

    /**
     * A field people never see; bots that fill it in are silently dropped.
     */
    public string $website = '';

    #[Locked]
    public ?string $outcome = null;

    #[Locked]
    public string $sentTo = '';

    public function mount(string $slug): void
    {
        $project = Project::query()->with('intakeList')->where('submission_slug', $slug)->first();

        abort_unless($project instanceof Project && $project->acceptsSubmissions(), 404);

        $this->projectId = $project->id;
        $this->startedAt = now()->getTimestamp();

        $user = Auth::user();

        if ($user instanceof User) {
            $this->email = $user->email;
            $this->name = $user->name;
        }
    }

    #[Computed]
    public function project(): Project
    {
        $project = Project::query()->with('intakeList')->find($this->projectId);

        abort_unless($project instanceof Project && $project->acceptsSubmissions(), 404);

        return $project;
    }

    public function updatedAttachments(): void
    {
        $this->validate([
            'attachments' => ['array', 'max:'.SubmitTask::MAX_FILES],
            'attachments.*' => ['file', 'max:'.intdiv(StoreAttachment::MAX_BYTES, 1024)],
        ], [
            'attachments.max' => __('Attach at most :max files.'),
            'attachments.*.max' => __('Each file must be 25 MB or smaller.'),
        ]);
    }

    public function removeAttachment(int $index): void
    {
        $file = $this->attachments[$index] ?? null;

        if ($file instanceof TemporaryUploadedFile) {
            $file->delete();
        }

        unset($this->attachments[$index]);
        $this->attachments = array_values($this->attachments);
        $this->resetValidation(['attachments', 'attachments.*']);
    }

    public function submit(SubmitTask $submitTask): void
    {
        if ($this->website !== '' || now()->getTimestamp() - $this->startedAt < self::MIN_SECONDS_TO_SUBMIT) {
            $this->finish(SubmissionOutcome::ConfirmationSent);

            return;
        }

        $outcome = $submitTask->handle(
            $this->project,
            SubmissionSource::Form,
            [
                'email' => $this->email,
                'name' => $this->name,
                'title' => $this->title,
                'description' => $this->description,
            ],
            array_values($this->attachments),
            request()->ip(),
        );

        $this->finish($outcome);
    }

    /**
     * Clear the request for another one, keeping the sender's email and name.
     */
    public function startOver(): void
    {
        $this->reset('title', 'description', 'attachments', 'outcome', 'sentTo');
        $this->resetValidation();
        $this->startedAt = now()->getTimestamp();
    }

    private function finish(SubmissionOutcome $outcome): void
    {
        $this->outcome = $outcome->value;
        $this->sentTo = trim($this->email);
        $this->reset('title', 'description', 'attachments', 'website');
    }
};
?>

<div class="flex flex-col gap-6">
    <x-auth-header :title="__('Send a request')" :description="$this->project->name" />

    @if ($outcome === \App\Enums\SubmissionOutcome::Submitted->value)
        <flux:callout variant="success" icon="check-circle" data-test="submission-submitted">
            <flux:callout.heading>{{ __('Thanks, we’ve got your request.') }}</flux:callout.heading>
            <flux:callout.text>{{ __('We’ve emailed a copy to :email. We’ll reply there, and you can answer by replying to the email.', ['email' => $sentTo]) }}</flux:callout.text>
        </flux:callout>

        <flux:button wire:click="startOver" class="w-full">{{ __('Send another request') }}</flux:button>
    @elseif ($outcome === \App\Enums\SubmissionOutcome::ConfirmationSent->value)
        <flux:callout variant="secondary" icon="envelope" data-test="submission-confirmation-sent">
            <flux:callout.heading>{{ __('Check your inbox') }}</flux:callout.heading>
            <flux:callout.text>{{ __('We’ve emailed a link to :email. Your request is sent once you open it and confirm. You only need to do this the first time.', ['email' => $sentTo]) }}</flux:callout.text>
        </flux:callout>

        <flux:button wire:click="startOver" class="w-full">{{ __('Send another request') }}</flux:button>
    @else
        <form wire:submit="submit" class="flex flex-col gap-6">
            <flux:input
                wire:model="email"
                :label="__('Your work email')"
                type="email"
                required
                autofocus
                autocomplete="email"
                placeholder="you@company.com"
            />

            <flux:input wire:model="name" :label="__('Your name')" type="text" required autocomplete="name" />

            <flux:input wire:model="title" :label="__('What do you need?')" type="text" required maxlength="255" :placeholder="__('A short title for your request')" />

            <flux:textarea wire:model="description" :label="__('Details')" rows="6" maxlength="10000" :placeholder="__('Anything that will help us get it right')" />

            <div class="flex flex-col gap-3">
                <flux:file-upload wire:model="attachments" multiple :label="__('Files')">
                    <flux:file-upload.dropzone
                        :heading="__('Drop files here or click to browse')"
                        :text="__('Up to :count files, 25 MB each', ['count' => \App\Actions\Submissions\SubmitTask::MAX_FILES])"
                        with-progress
                        inline
                    />
                </flux:file-upload>

                @if ($attachments !== [])
                    <div class="flex flex-col gap-2" data-test="submission-files">
                        @foreach ($attachments as $index => $file)
                            <flux:file-item
                                :heading="$file->getClientOriginalName()"
                                :size="$file->getSize()"
                                wire:key="submission-file-{{ $index }}-{{ $file->getFilename() }}"
                            >
                                <x-slot name="actions">
                                    <flux:file-item.remove wire:click="removeAttachment({{ $index }})" :aria-label="__('Remove file: :name', ['name' => $file->getClientOriginalName()])" />
                                </x-slot>
                            </flux:file-item>
                        @endforeach
                    </div>
                @endif

                <flux:error name="attachments" />
                <flux:error name="attachments.*" />
            </div>

            <div class="hidden" aria-hidden="true">
                <label>
                    {{ __('Leave this field empty') }}
                    <input type="text" wire:model="website" tabindex="-1" autocomplete="off" />
                </label>
            </div>

            <flux:button type="submit" variant="primary" class="w-full" data-test="submit-request">
                {{ __('Send request') }}
            </flux:button>

            <flux:text class="text-center text-xs">
                {{ __('The first time you send a request we’ll email you a link to confirm your address.') }}
            </flux:text>
        </form>
    @endif
</div>
