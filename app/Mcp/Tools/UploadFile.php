<?php

namespace App\Mcp\Tools;

use App\Actions\Uploads\StoreBase64File;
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

#[Name('upload_file')]
#[Description('Stores one small file sent as base64, for when you have no shell to run a command in, and gives the markdown to put in a description or comment. The file can be '.(Upload::BASE64_MAX_BYTES / 1024 / 1024).' MB at most, one file a call. For a larger file, or with a shell, use start_upload. The same file sent again gives the same upload.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(true)]
#[IsOpenWorld(false)]
class UploadFile extends HubTool
{
    use ActsAsCaller;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description("The file's name, with its ending, such as shot.png.")->required(),
            'content' => $schema->string()->description('The file as base64: the standard alphabet, with no data: prefix.')->required(),
            'size' => $schema->integer()->description("The file's size in bytes, if you know it. A file that arrives at another size is refused."),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $name = $this->givenText($request, 'name') ?? throw $this->refusal("Give name: the file's name, such as shot.png.");
        // StoreBase64File has the limit, and says what to do with a bigger file.
        $content = $this->givenText($request, 'content', PHP_INT_MAX) ?? throw $this->refusal('Give content: the file as base64.');
        $size = $this->wholeNumber($request, 'size', "isn't a size. Give the file's size in bytes, or leave it out.");

        return $this->uploaded(app(StoreBase64File::class)->handle($this->actor($request), $name, $content, $size, wholeImage: true));
    }
}
