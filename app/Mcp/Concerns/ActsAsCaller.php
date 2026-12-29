<?php

namespace App\Mcp\Concerns;

use App\Contracts\Actor;
use Illuminate\Auth\AuthenticationException;
use Laravel\Mcp\Request;

/**
 * For every tool: who connected, to pass to the same actions as the screens use.
 */
trait ActsAsCaller
{
    /**
     * @throws AuthenticationException
     */
    protected function actor(Request $request): Actor
    {
        $actor = $request->user();

        return $actor instanceof Actor ? $actor : throw new AuthenticationException;
    }
}
