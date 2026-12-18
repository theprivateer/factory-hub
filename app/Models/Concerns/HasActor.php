<?php

namespace App\Models\Concerns;

use App\Contracts\Actor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * For a model that records who made it or a change to it (an issue, a comment, a description's history): a person or
 * a program, in the columns `actor_type` and `actor_id`. Add them with `$table->morphs('actor')`, and set them with
 * `$model->setActor($actor)`, where $actor is the Actor the action was given.
 *
 * @mixin Model
 */
trait HasActor
{
    /**
     * The person or program that made the change.
     *
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
    {
        return $this->morphTo('actor');
    }

    /**
     * Record who made the change.
     */
    public function setActor(Actor $actor): static
    {
        $this->setAttribute('actor_type', $actor->getMorphClass());
        $this->setAttribute('actor_id', $actor->getKey());

        return $this;
    }
}
