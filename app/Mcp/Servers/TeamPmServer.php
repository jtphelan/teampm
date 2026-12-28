<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\BeginTaskTool;
use App\Mcp\Tools\CreateNotebookTool;
use App\Mcp\Tools\CreateTagTool;
use App\Mcp\Tools\CreateTaskTool;
use App\Mcp\Tools\GetNotebookTool;
use App\Mcp\Tools\GetProjectTool;
use App\Mcp\Tools\GetTaskTool;
use App\Mcp\Tools\InboxTool;
use App\Mcp\Tools\ListNotebooksTool;
use App\Mcp\Tools\ListProjectsTool;
use App\Mcp\Tools\ListTagsTool;
use App\Mcp\Tools\LogTimeTool;
use App\Mcp\Tools\PostCommentTool;
use App\Mcp\Tools\ProjectActivityTool;
use App\Mcp\Tools\SearchTasksTool;
use App\Mcp\Tools\StartTimerTool;
use App\Mcp\Tools\StopTimerTool;
use App\Mcp\Tools\UpdateNotebookTool;
use App\Mcp\Tools\UpdateTaskTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * TeamPM for Claude: admins look up, change and create tasks, comment on either side, track time, and manage tags and
 * notebooks. Served at /mcp behind Passport OAuth (routes/ai.php); every tool wraps the same actions as the UI.
 */
#[Name('TeamPM')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
    TeamPM is the agency's project manager. Projects belong to client companies, and the agency brings in subcontractors to do the work.

    Every task has two sides, each with its own description and comment thread:
    - The Client side is what the client sees.
    - The Subcontractor side is what the subcontractor sees.
    Clients never see the Subcontractor side and subcontractors never see the Client side, so write each side for its reader.

    Comments are emailed to the people notified on that side. Draft a comment and confirm its wording and side with the user before posting, unless they told you to go ahead. Notebooks with the audience client, subcontractor or both can be read by those people, so confirm the audience first too.

    Find ids with list-projects, get-project (lists, people, tags), search-tasks and list-tags. A task written #123 has id 123. "My active tasks" is search-tasks with no arguments. Tags are shared by every project: check list-tags before creating one.

    Descriptions, comments and notebook bodies are Markdown. Statuses are not_started, in_progress, qa and completed. Priorities are low, medium and high. Dates are YYYY-MM-DD.
    MARKDOWN)]
class TeamPmServer extends Server
{
    /**
     * List every tool on one page; the package's default of 15 would leave some for clients to fetch with a cursor.
     */
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        ListProjectsTool::class,
        GetProjectTool::class,
        SearchTasksTool::class,
        GetTaskTool::class,
        BeginTaskTool::class,
        UpdateTaskTool::class,
        CreateTaskTool::class,
        PostCommentTool::class,
        StartTimerTool::class,
        StopTimerTool::class,
        LogTimeTool::class,
        InboxTool::class,
        ProjectActivityTool::class,
        ListTagsTool::class,
        CreateTagTool::class,
        ListNotebooksTool::class,
        GetNotebookTool::class,
        CreateNotebookTool::class,
        UpdateNotebookTool::class,
    ];

    protected array $resources = [];

    protected array $prompts = [];
}
