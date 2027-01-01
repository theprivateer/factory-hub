<?php

namespace App\Enums;

use App\Models\GitHubDelivery;

/**
 * Where a pull request is up to. GitHub says it in three parts: `state`, `draft` and `merged`.
 */
enum PullRequestState: string
{
    case Draft = 'draft';
    case Open = 'open';
    case Merged = 'merged';
    case Closed = 'closed';

    /**
     * The state a delivery gives. One that's closed is closed, even if it's still a draft.
     */
    public static function fromDelivery(GitHubDelivery $delivery): self
    {
        return match (true) {
            $delivery->merged => self::Merged,
            $delivery->state === 'closed' => self::Closed,
            $delivery->draft => self::Draft,
            default => self::Open,
        };
    }

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Open => 'Open',
            self::Merged => 'Merged',
            self::Closed => 'Closed',
        };
    }
}
