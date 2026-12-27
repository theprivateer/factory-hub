<?php

namespace App\Console\Commands;

use App\Actions\Issues\CreateIssue;
use App\Contracts\Actor;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Label;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Makes an issue from the terminal, for the factory's scripts or for Phil before the screens exist, and prints its
 * identifier and branch name. A program makes it with --program; otherwise the reporter does.
 *
 * With --count, it makes several at the same moment, each in a process of its own: it runs itself once for each,
 * passing --at, a time about three seconds ahead that each waits for once it has booted, so they all reach the
 * project's number lock together. That's how QA checks, on Postgres, that issues made at once never share a number.
 * The processes inherit this one's environment, so they use the same database.
 */
#[Signature('issue:create
    {project : The project\'s key, such as HUB}
    {title : The issue\'s title}
    {reporter : The reporter\'s email address}
    {--description= : The description, in Markdown}
    {--status= : The status to start in, such as in_progress, in any case; without it, triage}
    {--priority= : none, urgent, high, medium or low, in any case; without it, none}
    {--label=* : A label to add, by name in any case; give it once for each label}
    {--program= : The program making it, such as "Factory"; without it, the reporter makes it}
    {--count=1 : How many to make at the same moment, each in a process of its own (1 to 50)}
    {--at= : Used by --count: a Unix time to wait for before making it}')]
#[Description('Create an issue in a project, or several at the same moment')]
class CreateIssueCommand extends Command
{
    /**
     * The most issues --count makes at once.
     */
    public const int MAX_COUNT = 50;

    /**
     * How far ahead, in seconds, the processes --count starts are told to wait for, so they've all booted by then.
     */
    public const float LEAD_SECONDS = 3.0;

    public function handle(CreateIssue $create): int
    {
        $count = $this->requestedCount();

        if ($count === null) {
            $this->components->error('--count must be from 1 to '.self::MAX_COUNT.'.');

            return self::FAILURE;
        }

        $at = $this->option('at');

        if ($at !== null && (! is_numeric($at) || (float) $at > microtime(true) + 60)) {
            $this->components->error('--at must be a time within the next minute.');

            return self::FAILURE;
        }

        $key = Project::normaliseKey((string) $this->argument('project'));
        $project = Project::query()->where('key', $key)->first();

        if ($project === null) {
            $this->components->error("There's no project with the key {$key}.");

            return self::FAILURE;
        }

        $email = User::normaliseEmail((string) $this->argument('reporter'));
        $reporter = User::query()->where('email', $email)->first();

        if ($reporter === null) {
            $this->components->error("There's no person with the email address {$email}.");

            return self::FAILURE;
        }

        $actor = $reporter;
        $programName = $this->option('program');

        if ($programName !== null) {
            $programName = trim((string) $programName);
            $actor = Program::findByName($programName);

            if ($actor === null) {
                $this->components->error("There's no program called {$programName}. Create one with program:create first.");

                return self::FAILURE;
            }
        }

        $statusName = $this->option('status');
        $status = $statusName === null ? IssueStatus::Triage : IssueStatus::tryFrom(Str::lower(trim((string) $statusName)));

        if ($status === null) {
            $this->components->error("There's no status called {$statusName}.");

            return self::FAILURE;
        }

        $priorityName = $this->option('priority');
        $priority = $priorityName === null ? IssuePriority::None : collect(IssuePriority::cases())->first(
            fn (IssuePriority $case): bool => Str::lower($case->name) === Str::lower(trim((string) $priorityName)),
        );

        if ($priority === null) {
            $this->components->error("There's no priority called {$priorityName}.");

            return self::FAILURE;
        }

        /** @var Collection<int, Label> $labels */
        $labels = new Collection;

        foreach ((array) $this->option('label') as $name) {
            $name = trim((string) $name);
            $label = Label::findByName($name);

            if ($label === null) {
                $this->components->error("There's no label called {$name}.");

                return self::FAILURE;
            }

            $labels->push($label);
        }

        if ($count > 1) {
            return $this->createAtTheSameMoment($project, $count);
        }

        if ($at !== null) {
            $this->waitUntil((float) $at);
        }

        return $this->createOne($create, $actor, $project, $reporter, $status, $priority, $labels);
    }

    /**
     * Make one issue and print its identifier and branch name.
     *
     * @param  Collection<int, Label>  $labels
     */
    private function createOne(
        CreateIssue $create,
        Actor $actor,
        Project $project,
        User $reporter,
        IssueStatus $status,
        IssuePriority $priority,
        Collection $labels,
    ): int {
        $description = $this->option('description');

        try {
            $issue = $create->handle(
                $actor,
                $project,
                $reporter,
                (string) $this->argument('title'),
                description: $description === null ? null : (string) $description,
                status: $status,
                priority: $priority,
                labels: $labels,
            );
        } catch (ValidationException $e) {
            $this->components->error($e->validator->errors()->first());

            return self::FAILURE;
        }

        $this->line("Created {$issue->identifier()}: {$issue->branchName()}");

        return self::SUCCESS;
    }

    /**
     * Run this command once for each issue, all at once, each told to wait for the same moment.
     */
    private function createAtTheSameMoment(Project $project, int $count): int
    {
        $command = [
            PHP_BINARY,
            base_path('artisan'),
            'issue:create',
            (string) $this->argument('project'),
            (string) $this->argument('title'),
            (string) $this->argument('reporter'),
        ];

        if ($this->option('program') !== null) {
            $command[] = '--program='.$this->option('program');
        }

        if ($this->option('description') !== null) {
            $command[] = '--description='.$this->option('description');
        }

        foreach (['status', 'priority'] as $option) {
            if ($this->option($option) !== null) {
                $command[] = "--{$option}=".$this->option($option);
            }
        }

        foreach ((array) $this->option('label') as $label) {
            $command[] = '--label='.$label;
        }

        $command[] = '--at='.sprintf('%.6F', microtime(true) + self::LEAD_SECONDS);
        $command[] = '--no-interaction';

        $results = Process::pool(function (Pool $pool) use ($command, $count): void {
            for ($i = 0; $i < $count; $i++) {
                $pool->path(base_path())->command($command);
            }
        })->start()->wait();

        $failed = false;

        foreach ($results as $result) {
            $output = trim($result->output());

            if ($result->successful()) {
                $this->line($output);

                continue;
            }

            $failed = true;
            $errorOutput = trim($result->errorOutput());
            $this->components->error(collect([$output, $errorOutput])->filter()->implode(PHP_EOL) ?: 'A process failed with no output.');
        }

        if ($failed) {
            return self::FAILURE;
        }

        $this->line("Made {$count} issues in {$project->key}.");

        return self::SUCCESS;
    }

    /**
     * The --count option as a number from 1 to MAX_COUNT, or null when it isn't one.
     */
    private function requestedCount(): ?int
    {
        $count = (string) $this->option('count');

        if (! ctype_digit($count) || (int) $count < 1 || (int) $count > self::MAX_COUNT) {
            return null;
        }

        return (int) $count;
    }

    /**
     * Wait for a Unix time, going straight on if it has passed.
     */
    private function waitUntil(float $at): void
    {
        $wait = $at - microtime(true);

        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
    }
}
