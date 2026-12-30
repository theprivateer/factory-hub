<?php

namespace App\Enums;

/**
 * The orders ListIssues can give. It's separate from IssueSort, whose cases are the sort menu on the project page.
 */
enum IssueOrder: string
{
    case Oldest = 'oldest';
    case Newest = 'newest';
    case Priority = 'priority';
}
