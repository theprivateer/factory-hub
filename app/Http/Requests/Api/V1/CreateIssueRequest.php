<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Issues\CreateIssueWithLinks;
use App\Actions\Markdown\ApplyDescriptionEdit;
use App\Models\Label;
use Closure;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * An issue to make. The rules about the reporter and the key are CreateIssueWithLinks's.
 */
class CreateIssueRequest extends ApiRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        $short = ['nullable', 'string', 'max:'.CreateIssueWithLinks::MAX_SHORT_TEXT];

        return [
            'project' => ['required', 'string'],
            'title' => ['required', 'string'],
            'description' => ['nullable', 'string', 'max:'.ApplyDescriptionEdit::MAX_LENGTH],
            // Checked in after(), as Laravel skips its rules for a blank string.
            'labels' => ['nullable'],
            'reporter_email' => $short,
            'reporter_name' => $short,
            'key' => $short,
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $labels = $this->input('labels');
            $most = CreateIssueWithLinks::MAX_LABELS;

            if ($labels !== null && (! is_array($labels) || ! array_is_list($labels) || count($labels) > $most || ! array_all($labels, fn (mixed $name): bool => is_string($name)))) {
                $validator->errors()->add('labels', "labels is a list of up to {$most} label names. GET /api/v1/labels lists them.");
            }
        }];
    }

    /**
     * The labels named in `labels`, retired ones too, which CreateIssue refuses. Call it after validation.
     *
     * @return list<Label>
     *
     * @throws ValidationException
     */
    public function labels(): array
    {
        return array_map(fn (string $name): Label => Label::findByName($name) ?? throw ValidationException::withMessages([
            'labels' => "There's no label \"".mb_substr($name, 0, 50).'". GET /api/v1/labels lists them.',
        ]), array_values((array) $this->input('labels')));
    }
}
