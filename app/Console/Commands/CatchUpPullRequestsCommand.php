<?php

namespace App\Console\Commands;

use App\Actions\GitHub\CatchUpPullRequests;
use App\Enums\CatchUpResult;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Catches up with pull requests whose deliveries Hub missed: a line for each that wasn't simply read, then how many of
 * each result. It never prints or logs a pull request's text, and the log doesn't name its repository either.
 */
#[Signature('github:catch-up {url?* : The pull requests\' addresses on github.com; leave them out to read every one that Hub shows as open or a draft}')]
#[Description('Read pull requests from GitHub, to catch up with what Hub missed')]
class CatchUpPullRequestsCommand extends Command
{
    public function handle(CatchUpPullRequests $catchUp): int
    {
        $addresses = array_values((array) $this->argument('url'));
        ['results' => $results, 'stopped' => $stopped] = $catchUp->handle($addresses);

        foreach ($results as ['name' => $name, 'result' => $result, 'reason' => $reason]) {
            if ($result !== CatchUpResult::Read) {
                $this->line(OutputFormatter::escape("{$name}: {$result->label()}".($reason === null ? '' : ". {$reason}")));
            }
        }

        if ($stopped !== null) {
            $this->components->error("Stopped early. {$stopped}");
        }

        $results = collect($results);
        $counts = $results->countBy(fn (array $result): string => $result['result']->value)->all();

        $this->line(collect(CatchUpResult::cases())
            ->filter(fn (CatchUpResult $result): bool => $result === CatchUpResult::Read || isset($counts[$result->value]))
            ->map(fn (CatchUpResult $result): string => Str::ucfirst($result->label()).': '.($counts[$result->value] ?? 0).'.')
            ->implode(' '));

        if ($stopped === null && ! $results->contains(fn (array $result): bool => $result['result']->isFailure($addresses !== []))) {
            return self::SUCCESS;
        }

        Log::warning('Catching up with GitHub failed.', [
            'counts' => $counts,
            'reasons' => $results->pluck('reason')->push($stopped)->filter()->unique()->values()->all(),
        ]);

        return self::FAILURE;
    }
}
