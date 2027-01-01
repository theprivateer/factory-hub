<?php

namespace App\Enums;

/**
 * What came of catching up one pull request (CatchUpPullRequests).
 */
enum CatchUpResult: string
{
    case Read = 'read';
    /** Nothing is kept of it, as it has never named an issue. */
    case NamesNoIssue = 'names_no_issue';
    case Fork = 'fork';
    /** Deleted, or the app can't see it: GitHub doesn't say which. */
    case NotFound = 'not_found';
    case Failed = 'failed';
    case BadAddress = 'bad_address';
    case NotTried = 'not_tried';

    /**
     * The name people see, after a pull request's.
     */
    public function label(): string
    {
        return match ($this) {
            self::Read => 'read',
            self::NamesNoIssue => 'names no issue',
            self::Fork => 'from a fork',
            self::NotFound => 'not found',
            self::Failed => 'failed',
            self::BadAddress => "not a pull request's address",
            self::NotTried => 'not tried',
        };
    }

    /**
     * Whether the run failed because of it. One that isn't found counts only when it was asked for by its address, or a
     * deleted repository would fail every scheduled run for good.
     */
    public function isFailure(bool $wasAskedFor): bool
    {
        return match ($this) {
            self::Read, self::NamesNoIssue, self::Fork => false,
            self::NotFound => $wasAskedFor,
            self::Failed, self::BadAddress, self::NotTried => true,
        };
    }
}
