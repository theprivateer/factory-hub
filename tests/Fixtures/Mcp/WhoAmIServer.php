<?php

namespace Tests\Fixtures\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * A test-only MCP server, mounted behind the `token-auth` middleware group as the real one will be.
 */
#[Name('Who am I')]
#[Version('1.0.0')]
class WhoAmIServer extends Server
{
    /** @var array<int, class-string<Server\Tool>> */
    protected array $tools = [
        WhoAmITool::class,
    ];
}
