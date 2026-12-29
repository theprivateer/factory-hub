<?php

use App\Models\Program;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('files');
    $this->person = User::factory()->create(['email' => 'rae@example.com']);
    $this->folder = storage_path('framework/testing/upload-commands');
    File::deleteDirectory($this->folder);
    File::makeDirectory($this->folder, recursive: true);
    $this->file = "{$this->folder}/shot.png";
    File::put($this->file, 'some bytes');
});

afterEach(function () {
    File::deleteDirectory($this->folder);
});

/**
 * Run a command and give back its exit code and what it printed.
 *
 * @param  array<string, string>  $arguments
 * @return array{int, string}
 */
function runUploadCommand(string $command, array $arguments): array
{
    return [Artisan::call($command, $arguments), Artisan::output()];
}

test('upload:start prints the id and a curl command, and upload:finish records the file', function () {
    [$code, $output] = runUploadCommand('upload:start', ['file' => $this->file, '--person' => 'Rae@example.com']);
    $upload = Upload::query()->sole();

    expect($code)->toBe(0)
        ->and($output)->toContain("Upload {$upload->id}", "curl -g -fT '{$this->file}' '", 'Send the file before ')
        ->and($upload->only(['name', 'size', 'sha256', 'actor_id']))->toBe([
            'name' => 'shot.png', 'size' => 10, 'sha256' => hash('sha256', 'some bytes'), 'actor_id' => $this->person->id,
        ]);

    [$code, $output] = runUploadCommand('upload:start', ['file' => $this->file, '--person' => 'rae@example.com']);
    expect($code)->toBe(0)->and($output)->toContain("Upload {$upload->id}")->and(Upload::query()->count())->toBe(1);

    [$code, $output] = runUploadCommand('upload:finish', ['upload' => $upload->id, '--person' => 'rae@example.com']);
    expect($code)->toBe(1)->and($output)->toContain("hasn't arrived yet")->and($upload->fresh()->finished_at)->toBeNull();

    Upload::disk()->put($upload->putPath(), 'some bytes');

    [$code, $output] = runUploadCommand('upload:finish', ['upload' => $upload->id, '--person' => 'rae@example.com']);
    expect($code)->toBe(0)->and($output)->toContain("Finished upload {$upload->id}.")->and($upload->fresh()->finished_at)->not->toBeNull();

    [$code, $output] = runUploadCommand('upload:start', ['file' => $this->file, '--person' => 'rae@example.com']);
    expect($code)->toBe(0)->and($output)->toContain("Already uploaded as {$upload->id}")->not->toContain('curl');
});

test('a program can start and finish an upload', function () {
    $program = Program::factory()->create(['name' => 'Factory']);

    runUploadCommand('upload:start', ['file' => $this->file, '--program' => 'factory']);
    $upload = Upload::query()->sole();
    Upload::disk()->put($upload->putPath(), 'some bytes');
    [$code] = runUploadCommand('upload:finish', ['upload' => $upload->id, '--program' => 'Factory']);

    expect($code)->toBe(0)->and($upload->fresh()->actor->is($program))->toBeTrue();
});

test('the file\'s path is quoted for the shell and printed as it is', function () {
    $file = "{$this->folder}/it's <info> [1] é \$(x).png";
    File::put($file, 'some bytes');

    [$code, $output] = runUploadCommand('upload:start', ['file' => $file, '--person' => 'rae@example.com']);

    expect($code)->toBe(0)
        ->and($output)->toContain("curl -g -fT '{$this->folder}/it'\\''s <info> [1] é \$(x).png' '")
        ->and(Upload::query()->sole()->name)->toBe("it's <info> [1] é \$(x).png");
});

test('on R2 the curl command sends the headers, each quoted', function () {
    useR2Disk();

    [$code, $output] = runUploadCommand('upload:start', ['file' => $this->file, '--person' => 'rae@example.com']);

    expect($code)->toBe(0)
        ->and($output)->toContain("-H 'Content-Type: image/png'")
        ->toContain("-H 'x-amz-checksum-sha256: ".base64_encode(hash('sha256', 'some bytes', true))."'")
        ->toContain("'https://example.r2.cloudflarestorage.com/test-bucket/uploads/");
});

test('a command that cannot say who is uploading, or has no file it allows, fails and saves nothing', function (array $arguments, string $message) {
    File::put("{$this->folder}/page.html", '<p>Hello</p>');
    $arguments['file'] = "{$this->folder}/".($arguments['file'] ?? 'shot.png');

    [$code, $output] = runUploadCommand('upload:start', $arguments);

    expect($code)->toBe(1)->and($output)->toContain($message)->and(Upload::query()->count())->toBe(0);
})->with([
    'neither' => [[], 'exactly one of --person or --program'],
    'both' => [['--person' => 'rae@example.com', '--program' => 'Factory'], 'exactly one of --person or --program'],
    'an unknown person' => [['--person' => 'no@example.com'], "There's no person with the email address"],
    'an unknown program' => [['--program' => 'Nobody'], "There's no program called Nobody"],
    'a missing file' => [['--person' => 'rae@example.com', 'file' => 'missing.png'], "There's no file"],
    'a folder' => [['--person' => 'rae@example.com', 'file' => '.'], "There's no file"],
    'a kind not allowed' => [['--person' => 'rae@example.com', 'file' => 'page.html'], 'ending in'],
]);

test('both commands print the Markdown for a finished file, with its name as it is', function () {
    $file = "{$this->folder}/<info>shot.png";
    File::put($file, 'some bytes');
    runUploadCommand('upload:start', ['file' => $file, '--person' => 'rae@example.com']);
    $upload = Upload::query()->sole();
    Upload::disk()->put($upload->putPath(), 'some bytes');
    $markdown = "![\\<info\\>shot.png](/uploads/{$upload->id})\n";

    [, $finished] = runUploadCommand('upload:finish', ['upload' => $upload->id, '--person' => 'rae@example.com']);
    [, $again] = runUploadCommand('upload:start', ['file' => $file, '--person' => 'rae@example.com']);

    expect($finished)->toContain($markdown)->and($again)->toContain($markdown);
});

test('upload:finish needs exactly one of --person and --program', function (array $arguments) {
    $upload = Upload::factory()->unfinished()->by($this->person)->create();

    [$code, $output] = runUploadCommand('upload:finish', ['upload' => $upload->id, ...$arguments]);

    expect($code)->toBe(1)->and($output)->toContain('exactly one of --person or --program');
})->with([
    'neither' => [[]],
    'both' => [['--person' => 'rae@example.com', '--program' => 'Factory']],
]);
