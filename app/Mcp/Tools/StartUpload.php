<?php

namespace App\Mcp\Tools;

use App\Actions\Uploads\StartUpload as StartOneUpload;
use App\Mcp\Concerns\ActsAsCaller;
use App\Models\Upload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('start_upload')]
#[Description('The first of three steps to upload a file, up to 25 MB. Get its size with wc -c < file and its SHA-256 with shasum -a 256 file, call this, run command, then call finish_upload with the id. In command, replace /path/to with the file\'s folder, keeping the quotes, and write an apostrophe in the folder as \'\\\'\'. Give the folder in full: ~ doesn\'t expand inside quotes. Send every header given. Never add a token: the URL is signed, and a token may go to another company. The URL works for '.Upload::URL_MINUTES.' minutes. A file that\'s already uploaded comes back finished, with its markdown and nothing to run.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class StartUpload extends HubTool
{
    use ActsAsCaller;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description("The file's name, with its ending, such as shot.png.")->required(),
            'size' => $schema->integer()->description("The file's size in bytes.")->required(),
            'sha256' => $schema->string()->description("The file's SHA-256, as 64 hex characters.")->required(),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $name = $this->givenText($request, 'name') ?? throw $this->refusal("Give name: the file's name, such as shot.png.");
        $size = $this->wholeNumber($request, 'size', "isn't a size. Give the file's size in bytes, as wc -c prints it.")
            ?? throw $this->refusal("Give size: the file's size in bytes, as wc -c prints it.");
        $sha256 = $this->givenText($request, 'sha256') ?? throw $this->refusal("Give sha256: the file's SHA-256, as shasum -a 256 prints it.");

        $started = app(StartOneUpload::class)->handle($this->actor($request), $name, $size, $sha256);
        $upload = $started->upload;
        $finished = $started->url === null;

        return $this->reply(
            $finished
                ? "{$upload->name} is already uploaded. Put markdown in a description or comment."
                : "Run command with the file's path, then call finish_upload with the id.",
            [
                'id' => $upload->id,
                'name' => $upload->name,
                'finished' => $finished,
                'url' => $started->url,
                // An empty object, never an empty list.
                'headers' => (object) $started->headers,
                'command' => $started->command("/path/to/{$upload->name}"),
                'expires_at' => $started->expiresAt?->utc()->toIso8601ZuluString(),
                'markdown' => $finished ? $upload->markdown() : null,
            ],
        );
    }
}
