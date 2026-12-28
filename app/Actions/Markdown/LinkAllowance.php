<?php

namespace App\Actions\Markdown;

/**
 * How many more issue links the texts that share it can have, for a page with many texts, each with its own limit too
 * (LinkIssueIdentifiers). Make one for each time the page is rendered.
 */
class LinkAllowance
{
    public function __construct(private int $left) {}

    public function isUsedUp(): bool
    {
        return $this->left <= 0;
    }

    public function use(): void
    {
        $this->left--;
    }
}
