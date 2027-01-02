<?php

namespace App\Actions\Linear;

use App\Actions\Markdown\FencedCodeTracker;
use App\Actions\People\FindOrAddPerson;
use App\Actions\People\ValidatePerson;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Finds the person each of Linear's issues came from: the one its Reporter label names, or else the one in the footer of a
 * report sent through Caitlin, or else the admin. Linear has only names, so LINEAR_REPORTERS says whose address each one is,
 * and someone who isn't in Hub yet is added as a member. Nobody is sent anything.
 *
 * Every name has to be in LINEAR_REPORTERS, the admin's too, as Hub doesn't guess who a first name is. No name or address is
 * ever in the report, and both are marked sensitive to keep them out of a logged error's trace.
 *
 * @phpstan-import-type LinearIssue from LinearApi
 *
 * @phpstan-type Found array{person: User, from: 'label'|'footer'|'default', hasFooter: bool}
 */
class FindReporters
{
    /** The line that a report sent through Caitlin has, alone or in a bullet. More can follow it. */
    private const string FOOTER = '/^ {0,3}(?:[*+-][ \t]+)?Sent by (?<name>[^()]{1,100}?) \([a-z ]+\) through Caitlin on \w{3} \d{1,2} \w{3} \d{4} at \d{1,2}:\d{2}[ap]m(?=$|[,.\s])/u';

    private const string NEARLY_A_FOOTER = '/^ {0,3}(?:[*+-][ \t]+)?Sent by .*through Caitlin/u';

    public function __construct(private ValidatePerson $validate, private FindOrAddPerson $people) {}

    /**
     * Call it in a transaction that's rolled back if the report has problems, after locking any issues.
     *
     * @param  User  $admin  who adds people
     * @param  array<string, LinearIssue>  $issues  by any key
     * @param  array<string, string>  $labelNames  who each Reporter label names, by its id in Linear
     * @param  array<string, string>  $identifiers  the issues', by the same key
     * @return array<string, Found> by the same key, without those that were refused
     */
    public function handle(User $admin, array $issues, #[SensitiveParameter] array $labelNames, array $identifiers, ImportReport $report): array
    {
        $addresses = $this->addresses((string) config('services.linear.reporters'));

        if ($addresses === null) {
            $report->refuseAll("LINEAR_REPORTERS isn't in the form Name=address, Name=address.");

            return [];
        }

        $found = [];
        $people = [];

        foreach ($issues as $key => $issue) {
            $onLabels = $this->onLabels($issue, $labelNames);
            [$inFooter, $isNearlyFooter] = $this->inFooter($issue['description']);
            $named = array_values(array_filter([...$onLabels, $inFooter], fn (?string $name): bool => $name !== null));

            if (array_any($named, fn (string $name): bool => ! isset($addresses[$this->lowered($name)]))) {
                $report->refuseIssue("the Reporter label or footer names someone who isn't in LINEAR_REPORTERS.", $identifiers[$key]);

                continue;
            }

            if ($isNearlyFooter) {
                $report->noteIssue($identifiers[$key], "it has a line like a report's footer, but not in the form Hub knows, so it wasn't used.");
            }

            $named = array_map(fn (string $name): array => $addresses[$this->lowered($name)], $named);

            if (count(array_unique(array_column($named, 'email'))) > 1) {
                $report->noteIssue($identifiers[$key], count($onLabels) > 1
                    ? 'it names more than one reporter. Used the Reporter label with the lowest id.'
                    : 'its Reporter label and its footer name different people. Used the label.');
            }

            $details = $named[0] ?? null;

            if ($details === null) {
                $person = $admin;
            } else {
                // False for someone who couldn't be added, which is only said once.
                $person = $people[$details['email']] ??= $this->person($admin, $details['email'], $details['name'], $report) ?? false;
            }

            if ($person === false) {
                continue;
            }

            $found[$key] = [
                'person' => $person,
                'from' => match (true) {
                    $onLabels !== [] => 'label',
                    $inFooter !== null => 'footer',
                    default => 'default',
                },
                'hasFooter' => $inFooter !== null,
            ];
        }

        return $found;
    }

    /**
     * Who each name is, from LINEAR_REPORTERS.
     *
     * @return array<string, array{name: string, email: string}>|null by name, in lower case. Null when it can't be read
     */
    private function addresses(#[SensitiveParameter] string $setting): ?array
    {
        if (trim($setting) === '') {
            return [];
        }

        $addresses = [];

        foreach (explode(',', $setting) as $entry) {
            [$name, $email] = [...explode('=', $entry, 2), ''];

            try {
                $details = $this->validate->clean($name, $email);
            } catch (ValidationException) {
                return null;
            }

            if (isset($addresses[$this->lowered($name)]) || str_contains($name, '@')) {
                return null;
            }

            $addresses[$this->lowered($name)] = $details;
        }

        return $addresses;
    }

    private function person(User $admin, #[SensitiveParameter] string $email, #[SensitiveParameter] string $name, ImportReport $report): ?User
    {
        try {
            return $this->people->handle($admin, $email, $name)['person'];
        } catch (ValidationException) {
            $report->refuseAll("Someone in LINEAR_REPORTERS couldn't be added. Check that HUB_ADMIN_EMAIL is an admin's.");

            return null;
        }
    }

    /**
     * The names on an issue's Reporter labels, the label with the lowest id first. There's usually one at most.
     *
     * @param  LinearIssue  $issue
     * @param  array<string, string>  $labelNames
     * @return list<string>
     */
    private function onLabels(array $issue, #[SensitiveParameter] array $labelNames): array
    {
        $names = array_intersect_key($labelNames, array_flip($issue['labelIds']));
        ksort($names, SORT_STRING);

        return array_values($names);
    }

    /**
     * The name in the footer of a report, and whether there's only a line that's nearly one. Code is passed over, in
     * a list item too.
     *
     * @return array{string|null, bool}
     */
    private function inFooter(#[SensitiveParameter] ?string $description): array
    {
        $code = new FencedCodeTracker;
        $isNearlyFooter = false;

        foreach (explode("\n", Issue::normaliseLineEndings((string) $description)) as $line) {
            if ($code->isCode($line) || $code->isCodeInItem()) {
                continue;
            }

            if (preg_match(self::FOOTER, $line, $matches) === 1) {
                return [trim($matches['name']), false];
            }

            $isNearlyFooter = $isNearlyFooter || preg_match(self::NEARLY_A_FOOTER, $line) === 1;
        }

        return [null, $isNearlyFooter];
    }

    private function lowered(#[SensitiveParameter] string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
