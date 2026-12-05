<?php

use App\Actions\Submissions\AddSubmissionDomain;
use App\Actions\Submissions\GenerateSubmissionApiKey;
use App\Actions\Submissions\RemoveSubmissionDomain;
use App\Actions\Submissions\RevokeSubmissionApiKey;
use App\Actions\Submissions\UpdateSubmissionSettings;
use App\Actions\TaskLists\CreateTaskList;
use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;

/*
 * Admin-only "Public requests" section of the project settings: the public form switch, its address and intake list,
 * the approved email domains and the API key. Every action re-queries the project and goes through the submission
 * actions, which authorize. A new API key is held in state only while its modal is open.
 */
new class extends Component
{
    public Project $project;

    public bool $acceptsSubmissions = false;

    public string $slug = '';

    public string $intakeListId = '';

    public string $newDomain = '';

    public ?string $newApiKey = null;

    public function mount(Project $project): void
    {
        Gate::authorize('update', $project);

        $this->project = $project;
        $this->fillSettings($project);
    }

    /**
     * The project's lists that clients can see, which are the ones that can take requests.
     *
     * @return Collection<int, TaskList>
     */
    #[Computed]
    public function lists(): Collection
    {
        return $this->project->taskLists()->where('hidden_from_clients', false)->get();
    }

    public function save(UpdateSubmissionSettings $updateSettings): void
    {
        $this->project = $updateSettings->handle($this->visibleProject(), [
            'accepts_submissions' => $this->acceptsSubmissions,
            'submission_slug' => $this->slug,
            'intake_task_list_id' => $this->intakeListId,
        ], $this->viewer());

        $this->fillSettings($this->project);

        Flux::toast(variant: 'success', text: __('Public request settings saved.'));
    }

    public function createIntakeList(CreateTaskList $createTaskList): void
    {
        $list = $createTaskList->handle($this->viewer(), $this->visibleProject(), ['name' => __('Requests')]);

        $this->intakeListId = (string) $list->id;
        unset($this->lists);
    }

    public function addDomain(AddSubmissionDomain $addDomain): void
    {
        $this->project = $addDomain->handle($this->visibleProject(), $this->newDomain, $this->viewer());

        $this->reset('newDomain');
    }

    public function removeDomain(string $domain, RemoveSubmissionDomain $removeDomain): void
    {
        $this->project = $removeDomain->handle($this->visibleProject(), $domain, $this->viewer());
    }

    public function generateApiKey(GenerateSubmissionApiKey $generateKey): void
    {
        $project = $this->visibleProject();

        $this->newApiKey = $generateKey->handle($project, $this->viewer());
        $this->project = $project;

        Flux::modal('submission-api-key')->show();
    }

    public function revokeApiKey(RevokeSubmissionApiKey $revokeKey): void
    {
        $this->project = $revokeKey->handle($this->visibleProject(), $this->viewer());

        Flux::toast(text: __('API key revoked.'));
    }

    /**
     * Forget the new key once its modal closes, so it isn't sent back with later updates.
     */
    public function forgetApiKey(): void
    {
        $this->newApiKey = null;
    }

    private function fillSettings(Project $project): void
    {
        $this->acceptsSubmissions = $project->accepts_submissions;
        $this->slug = $project->submission_slug ?? app(UpdateSubmissionSettings::class)->suggestedSlug($project);
        $this->intakeListId = $project->intake_task_list_id === null ? '' : (string) $project->intake_task_list_id;
    }

    private function visibleProject(): Project
    {
        return Project::query()->visibleTo($this->viewer())->findOrFail($this->project->id);
    }

    private function viewer(): User
    {
        $user = Auth::user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

<section class="space-y-6" data-test="submission-settings">
    <div>
        <flux:heading size="lg" level="2">{{ __('Public requests') }}</flux:heading>
        <flux:text class="mt-1">{{ __('Let clients send tasks without signing in, through a form you share with them or from their own app. Only the project’s client members and people with an email address on an approved domain can send requests. A new address confirms by email the first time.') }}</flux:text>
    </div>

    @if ($project->accepts_submissions && ! $project->acceptsSubmissions())
        <flux:callout variant="warning" icon="exclamation-triangle" data-test="submissions-not-taking">
            <flux:callout.text>{{ __('Public requests are switched on, but the project isn’t taking any: it is archived, or its intake list is missing or hidden from clients.') }}</flux:callout.text>
        </flux:callout>
    @endif

    @if ($project->owner_id === null)
        <flux:callout variant="secondary" icon="information-circle" data-test="submissions-no-owner">
            <flux:callout.text>{{ __('This project has no owner, so nobody is emailed about new requests. Choose an owner under Details.') }}</flux:callout.text>
        </flux:callout>
    @endif

    <form wire:submit="save" class="space-y-6">
        <flux:switch wire:model="acceptsSubmissions" :label="__('Take requests through the public form and API')" align="left" data-test="accepts-submissions" />
        <flux:error name="accepts_submissions" />

        <div class="grid gap-6 sm:grid-cols-2">
            <flux:field>
                <flux:label>{{ __('Form address') }}</flux:label>
                <flux:input.group>
                    <flux:input.group.prefix>/submit/</flux:input.group.prefix>
                    <flux:input wire:model="slug" maxlength="60" data-test="submission-slug" />
                </flux:input.group>
                <flux:error name="submission_slug" />
            </flux:field>

            <flux:field>
                <flux:label>{{ __('Add requests to') }}</flux:label>
                @if ($this->lists->isEmpty())
                    <flux:button type="button" icon="plus" wire:click="createIntakeList" data-test="create-intake-list">{{ __('Create a “Requests” list') }}</flux:button>
                @else
                    <flux:select wire:model="intakeListId" :placeholder="__('Choose a list…')" data-test="intake-list">
                        @foreach ($this->lists as $list)
                            <flux:select.option :value="$list->id" wire:key="intake-list-{{ $list->id }}">{{ $list->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
                <flux:error name="intake_task_list_id" />
            </flux:field>
        </div>

        <div class="flex justify-end">
            <flux:button type="submit" variant="primary" data-test="save-submission-settings">{{ __('Save') }}</flux:button>
        </div>
    </form>

    @if ($project->submissionUrl() !== null)
        <flux:input
            :value="$project->submissionUrl()"
            :label="__('Form link')"
            :description:trailing="__('Share this link with the client. It isn’t listed anywhere and search engines are told not to index it.')"
            readonly
            copyable
            data-test="submission-url"
        />
    @endif

    <div class="space-y-3" data-test="submission-domains">
        <div>
            <flux:heading level="3">{{ __('Approved email domains') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Anyone with an address on these domains can send requests. They get a client account in :company and join this project when they confirm.', ['company' => $project->company->name]) }}</flux:text>
        </div>

        <form wire:submit="addDomain" class="flex flex-wrap items-start gap-2">
            <flux:field class="min-w-0 flex-1">
                <flux:input wire:model="newDomain" placeholder="examplecompany.com" :aria-label="__('Domain to approve')" data-test="new-domain" />
                <flux:error name="domain" />
            </flux:field>

            <flux:button type="submit" icon="plus" data-test="add-domain">{{ __('Approve domain') }}</flux:button>
        </form>

        @if ($project->submissionDomains() === [])
            <flux:text data-test="domains-empty">{{ __('No domains approved. Only the project’s existing client members can send requests.') }}</flux:text>
        @else
            <ul class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                @foreach ($project->submissionDomains() as $domain)
                    <li wire:key="domain-{{ $domain }}" class="flex items-center justify-between gap-4 px-4 py-2" data-domain="{{ $domain }}">
                        <flux:text variant="strong">{{ '@'.$domain }}</flux:text>

                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="x-mark"
                            wire:click="removeDomain(@js($domain))"
                            wire:confirm="{{ __('Stop approving :domain? Existing members keep their access.', ['domain' => '@'.$domain]) }}"
                            :aria-label="__('Remove :domain', ['domain' => $domain])"
                        />
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="space-y-3" data-test="submission-api">
        <div>
            <flux:heading level="3">{{ __('API') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Let the client’s own app send requests for its users. Keep the key on their server: anyone who has it can send requests as any of the project’s verified client members.') }}</flux:text>
        </div>

        @if ($project->submission_api_key_hash !== null)
            <div class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-zinc-200 px-4 py-3 dark:border-zinc-700">
                <div>
                    <flux:text variant="strong" data-test="api-key-hint">{{ \App\Actions\Submissions\GenerateSubmissionApiKey::PREFIX }}…{{ $project->submission_api_key_hint }}</flux:text>
                    <flux:text class="text-xs">{{ __('Created :date', ['date' => $project->submission_api_key_created_at?->format('M j, Y')]) }}</flux:text>
                </div>

                <div class="flex gap-2">
                    <flux:button size="sm" wire:click="generateApiKey" wire:confirm="{{ __('Replace the API key? The current key stops working at once.') }}" data-test="regenerate-api-key">{{ __('Replace key') }}</flux:button>
                    <flux:button size="sm" variant="danger" wire:click="revokeApiKey" wire:confirm="{{ __('Revoke the API key? Requests made with it will be refused.') }}" data-test="revoke-api-key">{{ __('Revoke') }}</flux:button>
                </div>
            </div>
        @else
            <flux:button icon="key" wire:click="generateApiKey" data-test="generate-api-key">{{ __('Create API key') }}</flux:button>
        @endif

        <details class="text-sm">
            <summary class="cursor-pointer text-zinc-600 dark:text-zinc-400">{{ __('Example request') }}</summary>
            <pre class="mt-2 overflow-x-auto rounded-lg bg-zinc-100 p-3 text-xs dark:bg-zinc-800"><code>curl {{ url('/api/v1/submissions') }} \
  -H "Authorization: Bearer {{ \App\Actions\Submissions\GenerateSubmissionApiKey::PREFIX }}…" \
  -H "Accept: application/json" \
  -F "email=jane@examplecompany.com" \
  -F "name=Jane Doe" \
  -F "title=Update the pricing page" \
  -F "description=Plain text details" \
  -F "attachments[]=@screenshot.png"</code></pre>
            <flux:text class="mt-2 text-xs">{{ __('Responses: 201 when the task is created, 202 when a new address must confirm by email first, 422 when the address can’t send requests or the input is invalid.') }}</flux:text>
        </details>
    </div>

    <flux:modal name="submission-api-key" class="md:w-[32rem]" @close="forgetApiKey">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Your new API key') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Copy it now. It won’t be shown again.') }}</flux:text>
            </div>

            @if ($newApiKey !== null)
                <flux:input :value="$newApiKey" readonly copyable icon="key" data-test="new-api-key" />
            @endif

            <div class="flex justify-end">
                <flux:modal.close>
                    <flux:button variant="primary">{{ __('Done') }}</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>
</section>
