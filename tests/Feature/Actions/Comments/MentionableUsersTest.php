<?php

namespace Tests\Feature\Actions\Comments;

use App\Actions\Comments\MentionableUsers;
use App\Enums\Side;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskList;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MentionableUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_client_may_mention_admins_and_fellow_clients_but_not_subcontractors_or_themselves(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create(['name' => 'Alex Admin']);
        $task = $this->taskBy($admin, $project);
        $author = $this->memberOf($project, User::factory()->client($project->company), 'Bo Author');
        $colleague = $this->memberOf($project, User::factory()->client($project->company), 'Casey Client');
        $this->memberOf($project, User::factory()->client($project->company)->deactivated(), 'Dee Deactivated');
        $this->memberOf($project, User::factory()->subcontractor(), 'Sam Sub');

        $people = app(MentionableUsers::class)->for($task, Side::Client, $author);

        $this->assertSame([$admin->id, $colleague->id], $people->modelKeys());
    }

    public function test_a_subcontractor_may_mention_admins_and_fellow_subcontractors_but_not_clients_or_themselves(): void
    {
        $project = Project::factory()->create();
        $admin = User::factory()->admin()->create(['name' => 'Alex Admin']);
        $task = $this->taskBy($admin, $project);
        $author = $this->memberOf($project, User::factory()->subcontractor(), 'Bo Author');
        $colleague = $this->memberOf($project, User::factory()->subcontractor(), 'Riley Sub');
        $this->memberOf($project, User::factory()->client($project->company), 'Casey Client');

        $people = app(MentionableUsers::class)->for($task, Side::Subcontractor, $author);

        $this->assertSame([$admin->id, $colleague->id], $people->modelKeys());
    }

    public function test_an_admin_may_mention_everyone_who_can_see_the_side_but_themselves(): void
    {
        $project = Project::factory()->create();
        $author = User::factory()->admin()->create(['name' => 'Alex Admin']);
        $otherAdmin = User::factory()->admin()->create(['name' => 'Avery Admin']);
        $task = $this->taskBy($author, $project);
        $client = $this->memberOf($project, User::factory()->client($project->company), 'Casey Client');
        $subcontractor = $this->memberOf($project, User::factory()->subcontractor(), 'Sam Sub');

        $mentionable = app(MentionableUsers::class);

        $this->assertSame([$otherAdmin->id, $client->id], $mentionable->for($task, Side::Client, $author)->modelKeys());
        $this->assertSame([$otherAdmin->id, $subcontractor->id], $mentionable->for($task, Side::Subcontractor, $author)->modelKeys());
    }

    public function test_finds_full_name_mentions_in_any_case_or_spacing_preferring_the_longest_name(): void
    {
        $people = $this->people(['Jo', 'Jo Smith', 'Sam Lee', 'Pat Kim']);

        $mentioned = app(MentionableUsers::class)->mentionedIn("Thanks @jo  SMITH, and @Sam\nLee: over to you.", $people);

        $this->assertSame(['Jo Smith', 'Sam Lee'], $mentioned->pluck('name')->all());
    }

    public function test_ignores_names_without_an_at_sign_inside_an_address_or_running_into_another_word(): void
    {
        $people = $this->people(['Jo Smith', 'Sam Lee']);

        $mentioned = app(MentionableUsers::class)->mentionedIn('Ask Jo Smith, write to team@Sam Lee.example or ping @Sam Leeds.', $people);

        $this->assertSame([], $mentioned->all());
    }

    private function taskBy(User $creator, Project $project): Task
    {
        return Task::factory()->for(TaskList::factory()->for($project))->for($creator, 'creator')->create();
    }

    private function memberOf(Project $project, UserFactory $factory, string $name): User
    {
        $user = $factory->create(['name' => $name]);
        $project->members()->attach($user);

        return $user;
    }

    /**
     * @param  list<string>  $names
     * @return Collection<int, User>
     */
    private function people(array $names): Collection
    {
        return new Collection(array_map(fn (string $name): User => User::factory()->make(['name' => $name]), $names));
    }
}
