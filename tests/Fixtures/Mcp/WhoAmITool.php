<?php

namespace Tests\Fixtures\Mcp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

/**
 * A test-only tool that says who's calling: the person or program the token signed in as.
 */
#[Name('whoami')]
#[Description('Who the token signed in as.')]
class WhoAmITool extends Tool
{
    public function handle(Request $request): ResponseFactory
    {
        $actor = $request->user();

        if (! $actor instanceof Model) {
            return Response::make(Response::error('Nobody is signed in.'));
        }

        return Response::structured([
            'type' => $actor->getMorphClass(),
            'id' => $actor->getKey(),
            'name' => $actor->getAttribute('name'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
