<?php

namespace App\Http\Requests\Api\V1;

use App\Contracts\Actor;
use App\Models\Project;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * A request to the HTTP API, and every route's: what it takes is the keys of rules(), none by default.
 *
 * Before any rule, it refuses an argument that isn't taken, a POST with anything in its query string (an address there
 * would end up in a web server's log), a JSON body that isn't an object, and text that isn't UTF-8 (Postgres would
 * fail on it). Nothing is trimmed or made null on the way in (bootstrap/app.php), so a blank is never read as "not
 * given". Only null is.
 */
class ApiRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * Who's asking, to pass to the same actions as the screens and tools use.
     *
     * @throws AuthenticationException
     */
    public function actor(): Actor
    {
        $actor = $this->user();

        return $actor instanceof Actor ? $actor : throw new AuthenticationException;
    }

    /**
     * The project whose key is in `project`, in any case. Null when none was given. Call it after validation.
     *
     * @throws ValidationException
     */
    public function project(): ?Project
    {
        $key = $this->input('project');

        if (! is_string($key)) {
            return null;
        }

        return Project::findByKey($key) ?? throw ValidationException::withMessages([
            'project' => "There's no project ".mb_substr(Project::normaliseKey($key), 0, 50).'. GET /api/v1/projects lists them.',
        ]);
    }

    /**
     * @throws ValidationException
     */
    protected function prepareForValidation(): void
    {
        // The real method, as a form can ask to be routed as another.
        if ($this->getRealMethod() === 'POST') {
            // Nothing of it is repeated.
            if ((string) $this->server->get('QUERY_STRING') !== '') {
                throw ValidationException::withMessages(['query' => 'A POST takes its arguments in its body. Send it again with nothing after the ? in the address.']);
            }

            if (! $this->bodyIsReadable()) {
                throw ValidationException::withMessages(['body' => "The body isn't a JSON object in UTF-8."]);
            }
        }

        if (! $this->isUtf8($this->all())) {
            throw ValidationException::withMessages(['argument' => "An argument isn't valid UTF-8 text."]);
        }

        $this->refuseUnknownArguments();
    }

    /**
     * Whether a JSON body is an object. Laravel reads one it can't as no arguments at all. An empty list counts, as that's
     * how some clients send nothing.
     */
    private function bodyIsReadable(): bool
    {
        $body = (string) $this->getContent();

        if (! $this->isJson() || trim($body) === '') {
            return true;
        }

        $read = json_decode($body, true);

        return is_array($read) && ($read === [] || ! array_is_list($read));
    }

    private function isUtf8(#[\SensitiveParameter] mixed $value): bool
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8');
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (! $this->isUtf8((string) $key) || ! $this->isUtf8($item)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @throws ValidationException
     */
    private function refuseUnknownArguments(): void
    {
        $taken = array_keys($this->rules());
        $takes = $taken === [] ? 'no arguments' : implode(', ', $taken);

        foreach (array_keys($this->all()) as $argument) {
            $argument = (string) $argument;

            if (in_array($argument, $taken, true)) {
                continue;
            }

            // Only what looks like a name is repeated: a body sent the wrong way arrives as one long name, addresses and
            // all.
            $named = preg_match('/\A[a-zA-Z0-9_]{1,50}\z/', $argument) === 1;

            throw ValidationException::withMessages([
                $named ? $argument : 'argument' => ($named ? "There's no \"{$argument}\" here." : "There's an argument here that isn't taken.")." This takes {$takes}.",
            ]);
        }
    }
}
