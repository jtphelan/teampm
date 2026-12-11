<?php

namespace Tests\Feature\Mcp\Tools;

use App\Mcp\Servers\TeamPmServer;
use App\Mcp\Tools\GetTaskTool;
use App\Models\Project;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Tool;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\Feature\Actions\Concerns\InteractsWithActions;
use Tests\Feature\Mcp\Concerns\InteractsWithMcp;
use Tests\TestCase;

class TeamPmToolTest extends TestCase
{
    use InteractsWithActions, InteractsWithMcp, RefreshDatabase;

    /**
     * Every tool on the server, for each kind of user who may not use it.
     *
     * @return array<string, array{class-string<Tool>, Closure(): User}>
     */
    public static function toolsForRefusedUsers(): array
    {
        /** @var list<class-string<Tool>> $tools */
        $tools = (new ReflectionProperty(TeamPmServer::class, 'tools'))->getDefaultValue();

        $users = [
            'client' => fn (): User => User::factory()->client()->create(),
            'subcontractor' => fn (): User => User::factory()->subcontractor()->create(),
            'deactivated admin' => fn (): User => User::factory()->admin()->deactivated()->create(),
        ];

        $cases = [];

        foreach ($tools as $tool) {
            foreach ($users as $label => $user) {
                $cases[class_basename($tool).' for a '.$label] = [$tool, $user];
            }
        }

        return $cases;
    }

    /**
     * @param  class-string<Tool>  $tool
     * @param  Closure(): User  $user
     */
    #[DataProvider('toolsForRefusedUsers')]
    public function test_only_active_admins_see_the_tools(string $tool, Closure $user): void
    {
        $response = $this->callTool($user(), $tool);

        $response->assertNotRegistered();
    }

    public function test_reports_a_task_the_admin_cannot_find_as_a_validation_error(): void
    {
        $task = $this->taskIn(Project::factory()->create());
        $task->delete();

        $response = $this->callTool($this->admin(), GetTaskTool::class, ['task_id' => $task->id]);

        $response->assertHasErrors(["There is no task with id {$task->id} that you can see."]);
    }
}
