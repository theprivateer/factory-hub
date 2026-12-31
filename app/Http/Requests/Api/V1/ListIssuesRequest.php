<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Issues\ListIssues;
use App\Models\Issue;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Which issues to find: by `ids`, by `title`, or both, and then `project` and `created_since`.
 */
class ListIssuesRequest extends ApiRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // Checked in after(), as Laravel skips its rules for a blank string.
            'ids' => ['nullable'],
            'title' => ['nullable', 'string'],
            'project' => ['nullable', 'string'],
            'created_since' => ['nullable', 'string'],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $ids = $this->input('ids');
            $title = $this->input('title');
            $since = $this->input('created_since');

            if ($ids === null && $title === null) {
                $validator->errors()->add('ids', 'Give ids or title, to say which issues to find.');
            }

            if ($ids !== null && ! $this->areIds($ids)) {
                $validator->errors()->add('ids', 'ids is a list of 1 to '.ListIssues::MAX_IDS." issue ids, such as ids[]=HUB-12. An id is a project's key and a number.");
            }

            if (is_string($title) && Issue::normaliseTitle($title) === '') {
                $validator->errors()->add('title', "title is an issue's exact title, and can't be blank.");
            }

            if (is_string($since) && ListIssues::momentFrom($since) === null) {
                $validator->errors()->add('created_since', 'created_since is a date, such as 2026-12-18, or a time with its zone, such as 2026-12-18T09:30:00Z. In a URL, write a + as %2B, or use Z.');
            }
        }];
    }

    /**
     * The ids in `ids`, each once, as Hub writes them. Null when it wasn't given. Call it after validation.
     *
     * @return list<string>|null
     */
    public function identifiers(): ?array
    {
        $ids = $this->input('ids');

        return $ids === null ? null : array_values(array_unique(array_map(
            fn (string $id): string => Issue::normaliseIdentifier(Str::trim($id)),
            array_values((array) $ids),
        )));
    }

    /**
     * The moment in `created_since`, or null when it wasn't given. Call it after validation.
     */
    public function createdSince(): ?CarbonImmutable
    {
        $since = $this->input('created_since');

        return is_string($since) ? ListIssues::momentFrom($since) : null;
    }

    private function areIds(mixed $ids): bool
    {
        if (! is_array($ids) || ! array_is_list($ids) || $ids === []) {
            return false;
        }

        if (! array_all($ids, fn (mixed $id): bool => is_string($id) && Issue::isIdentifier(Str::trim($id)))) {
            return false;
        }

        return count((array) $this->identifiers()) <= ListIssues::MAX_IDS;
    }
}
