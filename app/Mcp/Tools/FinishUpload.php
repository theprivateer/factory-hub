<?php

namespace App\Mcp\Tools;

use App\Actions\Uploads\FinishUpload as FinishOneUpload;
use App\Mcp\Concerns\ActsAsCaller;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('finish_upload')]
#[Description('The last step of an upload: checks that the file start_upload was told about has arrived whole, records it and gives the markdown to put in a description or comment. Only whoever started an upload can finish it. Sending it again gives the same reply.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class FinishUpload extends HubTool
{
    use ActsAsCaller;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description('The id start_upload gave.')->required(),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $given = $request->get('id') ?? throw $this->refusal('Give id: the id start_upload gave.');

        // Anything but a UUID gets the action's own refusal.
        $upload = app(FinishOneUpload::class)->handle($this->actor($request), is_string($given) ? Str::trim($given) : '');

        return $this->uploaded($upload);
    }
}
