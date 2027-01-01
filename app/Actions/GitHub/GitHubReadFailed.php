<?php

namespace App\Actions\GitHub;

use RuntimeException;

/**
 * Why Hub couldn't read something from GitHub. The message is one of Hub's own sentences and is printed and logged, so
 * never put GitHub's text, a repository's name, a key or a token in it, and never give it a previous exception: Laravel's
 * and Guzzle's quote what was sent and answered.
 */
class GitHubReadFailed extends RuntimeException
{
    /**
     * @param  bool  $stops  whether nothing else can be read now either
     */
    public function __construct(string $reason, public readonly bool $stops = false)
    {
        parent::__construct($reason);
    }
}
