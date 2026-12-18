<?php

namespace App\Actions\Labels;

use App\Models\Label;
use App\Models\LabelGroup;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Makes a label, in a group or outside any. A label's name can't be used by any other label or group, in any case.
 */
class CreateLabel
{
    /**
     * @throws ValidationException
     */
    public function handle(string $name, string $colour, ?string $description = null, ?LabelGroup $group = null): Label
    {
        $name = trim($name);
        $colour = Label::normaliseColour($colour);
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

        return Label::query()->create([
            'label_group_id' => $group?->id,
            'name' => $name,
            'colour' => $colour,
            'description' => $description,
        ]);
    }
}
