<?php

namespace App\Actions\Labels;

use App\Enums\LabelGroupType;
use App\Models\LabelGroup;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Makes a group of labels. A group's name can't be used by any other label or group, in any case.
 */
class CreateLabelGroup
{
    public function __construct(private ValidateLabel $validate) {}

    /**
     * @throws ValidationException
     */
    public function handle(string $name, LabelGroupType $type, string $colour, #[SensitiveParameter] ?string $description = null): LabelGroup
    {
        return LabelGroup::query()->create([
            ...$this->validate->handle($name, $colour, $description),
            'type' => $type,
        ]);
    }
}
