<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\WhoAmI;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Laravel\Mcp\Server\Tool;

/**
 * Hub for models, at /mcp (routes/ai.php). Its tools act as whoever connected (ActsAsCaller), through the same actions
 * as the screens. The instructions explain Hub's words, and name no tool that isn't in the list.
 */
#[Name('Hub')]
#[Version('1.0.0')]
class HubServer extends Server
{
    protected string $instructions = <<<'MARKDOWN'
        Hub keeps the issues for a set of projects. Its words:
        - **Project:** has a name and a short key, such as `HUB`. Its issues are numbered with the key.
        - **Issue:** one piece of work, known by its id, such as `HUB-12`. Never call it a ticket. Its status is Triage, Backlog, Todo, In Progress, In Review, Done, Canceled or Duplicate. Triage is for new issues nobody has looked at yet.
        - **Initiative:** a group of one project's issues, with a summary, a status and a description.
        - **Reporter:** the person an issue came from. Issues have no assignee.
        - **Program:** something that connects by itself, with a name of its own, rather than as a person.

        You act as whoever connected, and Hub records what you change under their name. `whoami` says who that is. A program working for someone is still the one that made the change: that person is the issue's reporter.

        Use the tools listed. If none does what's asked, say so.
        MARKDOWN;

    /** @var array<int, class-string<Tool>> */
    protected array $tools = [
        WhoAmI::class,
    ];

    /**
     * All of them on one page, as some clients only read the first.
     */
    public int $defaultPaginationLength = 50;
}
