<?php

namespace App\Actions\Labels;

use App\Models\Label;
use App\Models\LabelGroup;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Changes a label's name, colour, description and group, by the same rules as CreateLabel. It doesn't look at the
 * issues that have the label, so one moved into a pick-one group can leave an issue with two of its labels. It never
 * changes whether the label is retired.
 */
class UpdateLabel
{
    public function __construct(private ValidateLabel $validate) {}

    /**
     * @throws ValidationException
     */
    public function handle(Label $label, string $name, string $colour, #[SensitiveParameter] ?string $description, ?LabelGroup $group): Label
    {
        $label->update([
            ...$this->validate->handle($name, $colour, $description, $label),
            'label_group_id' => $group?->id,
        ]);

        return $label;
    }
}
