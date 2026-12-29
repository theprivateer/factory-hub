<?php

namespace App\Mcp\Tools;

use App\Mcp\Concerns\ActsAsCaller;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('whoami')]
#[Description('Says who you act as in Hub: the person who connected, with their email address, or the program.')]
#[IsReadOnly]
class WhoAmI extends Tool
{
    use ActsAsCaller;

    public function handle(Request $request): ResponseFactory
    {
        $actor = $this->actor($request);
        $name = $actor->actorName();

        if ($actor instanceof User) {
            return Response::make(Response::text("You act as {$name} ({$actor->email}), a person."))
                ->withStructuredContent(['type' => 'person', 'name' => $name, 'email' => $actor->email]);
        }

        return Response::make(Response::text("You act as {$name}, a program."))
            ->withStructuredContent(['type' => 'program', 'name' => $name]);
    }
}
