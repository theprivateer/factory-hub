<?php

namespace App\Enums;

/**
 * What a status means to programs, whatever the status is called.
 */
enum StatusType: string
{
    case Triage = 'triage';
    case Backlog = 'backlog';
    case Unstarted = 'unstarted';
    case Started = 'started';
    case Completed = 'completed';
    case Canceled = 'canceled';
    case Duplicate = 'duplicate';
}
