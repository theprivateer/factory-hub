<?php

namespace App\Actions\Labels;

use App\Models\Label;
use App\Models\LabelGroup;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Cleans up and checks the name, colour and description of a label or a group, for the actions that make and change
 * them. A name can't be used by any other label or group, in any case.
 */
class ValidateLabel
{
    /**
     * @param  Label|LabelGroup|null  $changing  the one being changed, whose own name isn't taken
     * @return array{name: string, colour: string, description: string|null} as they're stored
     *
     * @throws ValidationException
     */
    public function handle(string $name, string $colour, #[SensitiveParameter] ?string $description, Label|LabelGroup|null $changing = null): array
    {
        $details = [
            'name' => trim($name),
            'colour' => LabelGroup::normaliseColour($colour),
            'description' => filled($description) ? trim($description) : null,
        ];

        $validator = Validator::make(
            $details,
            [
                'name' => ['required', 'string', 'max:255'],
                'colour' => ['required', 'regex:'.LabelGroup::COLOUR_PATTERN],
                'description' => ['nullable', 'string', 'max:5000'],
            ],
            [
                'colour.regex' => 'A colour is # followed by six hex digits, such as #5E6AD2.',
            ],
        );

        $validator->after(function ($validator) use ($details, $changing): void {
            if (! $validator->errors()->has('name') && Label::nameIsTaken($details['name'], $changing)) {
                $validator->errors()->add('name', "There's already a label or group called {$details['name']}.");
            }
        });

        $validator->validate();

        return $details;
    }
}
