<?php

namespace App\Http\Requests\Api\V1;

/**
 * The file to upload. Only the types are checked here: the rules are StartUpload's.
 */
class StartUploadRequest extends ApiRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string'],
            'size' => ['required', 'integer:strict'],
            'sha256' => ['required', 'string'],
        ];
    }
}
