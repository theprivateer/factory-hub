<?php

namespace App\Contracts;

/**
 * Whoever made a change: a person (User) or a program (Program), such as the factory, the capture processor or
 * Caitlin's report sender.
 *
 * A record stores its actor as a morph pair, `actor_type` and `actor_id` (`$table->morphs('actor')`), where
 * `actor_type` is `user` or `program` (the morph map in AppServiceProvider), and reads it back with the HasActor
 * trait. Actions take the actor as an argument, `Actor $actor`, rather than reading it from auth: the HTTP API and the
 * MCP server pass `$request->user()` (a person or a program, through the `token-auth` middleware group), screens pass
 * the signed-in person, and the queue, commands and seeders say who acts.
 *
 * A program acting for a person (Caitlin sending Tamsyn's report) stays the actor: the person goes in the record's own
 * field, such as an issue's reporter, never in the actor.
 */
interface Actor
{
    /**
     * The name to show for whoever made a change.
     */
    public function actorName(): string;

    /**
     * The actor's id, stored in `actor_id`.
     *
     * @return mixed
     */
    public function getKey();

    /**
     * The actor's type, stored in `actor_type`: `user` or `program`.
     *
     * @return string
     */
    public function getMorphClass();
}
