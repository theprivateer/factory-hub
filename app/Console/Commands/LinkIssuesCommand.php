<?php

namespace App\Console\Commands;

use App\Actions\Issues\LinkIssues;
use App\Actions\Issues\UnlinkIssues;
use App\Contracts\Actor;
use App\Enums\IssueLinkType;
use App\Models\Issue;
use App\Models\Program;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Links two issues from the terminal, or removes a link with --remove, for the factory's scripts or for Phil before the
 * screens exist. The type is named from the first issue's end.
 */
#[Signature('issue:link
    {issue : The first issue\'s identifier, such as HUB-1}
    {type : related, blocks, blocked_by, duplicate_of or duplicated_by}
    {other : The other issue\'s identifier}
    {--person= : The email address of the person doing it; give this or --program}
    {--program= : The program doing it, such as "Factory"; give this or --person}
    {--remove : Remove the link instead of adding it}')]
#[Description('Link two issues, or remove a link')]
class LinkIssuesCommand extends Command
{
    public function handle(LinkIssues $link, UnlinkIssues $unlink): int
    {
        $issues = [];

        foreach (['issue', 'other'] as $argument) {
            $identifier = (string) $this->argument($argument);
            $issues[$argument] = Issue::findByIdentifier($identifier);

            if ($issues[$argument] === null) {
                $this->components->error("There's no issue {$identifier}.");

                return self::FAILURE;
            }
        }

        $typeName = (string) $this->argument('type');
        $type = IssueLinkType::tryFrom($typeName);

        if ($type === null) {
            $this->components->error("There's no link type called {$typeName}. Use related, blocks, blocked_by, duplicate_of or duplicated_by.");

            return self::FAILURE;
        }

        $actor = $this->requestedActor();

        if ($actor === null) {
            return self::FAILURE;
        }

        ['issue' => $issue, 'other' => $other] = $issues;
        [$from, $to] = [$issue->identifier(), $other->identifier()];

        if ($this->option('remove')) {
            $this->line($unlink->handle($actor, $issue, $type, $other)
                ? "Removed the link from {$from} to {$to}: {$type->label()}."
                : "{$from} and {$to} don't have that link: {$type->label()}.");

            return self::SUCCESS;
        }

        try {
            $added = $link->handle($actor, $issue, $type, $other)->wasRecentlyCreated;
        } catch (ValidationException $e) {
            $this->components->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->line($added
            ? "Linked {$from} to {$to}: {$type->label()}."
            : "{$from} and {$to} already have that link: {$type->label()}.");

        return self::SUCCESS;
    }

    /**
     * Whoever --person or --program names, or null, having said why, when it isn't exactly one of them that exists.
     */
    private function requestedActor(): ?Actor
    {
        $email = $this->option('person');
        $programName = $this->option('program');

        if (($email === null) === ($programName === null)) {
            $this->components->error('Give exactly one of --person or --program.');

            return null;
        }

        if ($programName !== null) {
            $programName = trim((string) $programName);
            $program = Program::findByName($programName);

            if ($program === null) {
                $this->components->error("There's no program called {$programName}. Create one with program:create first.");
            }

            return $program;
        }

        $email = User::normaliseEmail((string) $email);
        $person = User::query()->where('email', $email)->first();

        if ($person === null) {
            $this->components->error("There's no person with the email address {$email}.");
        }

        return $person;
    }
}
