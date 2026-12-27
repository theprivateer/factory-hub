<?php

namespace App\Actions\Labels;

use App\Enums\LabelGroupType;
use App\Models\Label;
use App\Models\LabelGroup;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Makes a group of labels. A group's name can't be used by any other label or group, in any case.
 */
class CreateLabelGroup
{
    /**
     * @throws ValidationException
     */
    public function handle(string $name, LabelGroupType $type, string $colour, ?string $description = null): LabelGroup
    {
        $name = trim($name);
        $colour = LabelGroup::normaliseColour($colour);
        $description = filled($description) ? trim($description) : null;

        $validator = Validator::make(
            ['name' => $name, 'colour' => $colour, 'description' => $description],
            [
                'name' => ['required', 'string', 'max:255'],
                'colour' => ['required', 'regex:'.LabelGroup::COLOUR_PATTERN],
                'description' => ['nullable', 'string', 'max:5000'],
            ],
            [
                'colour.regex' => 'A colour is # followed by six hex digits, such as #5E6AD2.',
            ],
        );

        $validator->after(function ($validator) use ($name): void {
            if (! $validator->errors()->has('name') && Label::nameIsTaken($name)) {
                $validator->errors()->add('name', "There's already a label or group called {$name}.");
            }
        });

        $validator->validate();

        return LabelGroup::query()->create([
            'name' => $name,
            'type' => $type,
            'colour' => $colour,
            'description' => $description,
        ]);
    }
}
