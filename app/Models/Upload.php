<?php

namespace App\Models;

use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Database\Factories\UploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A file a person or a program has uploaded to the files disk, or has started to. Only one with `finished_at` counts:
 * until then nothing says the file has arrived. Written by StartUpload and FinishUpload only.
 *
 * The file is stored at `path`, which is named for the id. The name it was given is kept only here.
 *
 * @property string $id
 * @property string $actor_type
 * @property int $actor_id
 * @property string $name
 * @property string $mime_type
 * @property int $size
 * @property string $sha256
 * @property string $path
 * @property CarbonImmutable $expires_at When the latest upload URL stops working
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['id', 'actor_type', 'actor_id', 'name', 'mime_type', 'size', 'sha256', 'path', 'expires_at'])]
class Upload extends Model
{
    /** @use HasFactory<UploadFactory> */
    use HasActor, HasFactory, HasUuids;

    /**
     * The extensions that can be uploaded, and the type each is recorded as. The type comes from here, never from the
     * client. Contents aren't checked, so anything serving a file has to send this type and `nosniff`.
     *
     * @var array<string, string>
     */
    public const array TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'log' => 'text/plain',
        'md' => 'text/markdown',
        'csv' => 'text/csv',
        'json' => 'application/json',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    /** The largest file that can be uploaded: 25 MB. */
    public const int MAX_BYTES = 25 * 1024 * 1024;

    /** How long an upload URL lasts, in minutes. */
    public const int URL_MINUTES = 15;

    /**
     * The disk Hub keeps files on.
     */
    public static function disk(): FilesystemAdapter
    {
        return Storage::disk(config()->string('filesystems.files.disk'));
    }

    /**
     * Whether the disk refuses a file that doesn't match its SHA-256, as R2 does from the hash signed into the upload
     * URL. A local disk doesn't, so Hub checks it there.
     */
    public static function diskChecksHash(): bool
    {
        return self::disk() instanceof AwsS3V3Adapter;
    }

    /**
     * Where the client's PUT goes. On a local disk that isn't where the file is kept: finishing copies it to `path`,
     * so that using the URL again afterwards can't change a finished file.
     */
    public function putPath(): string
    {
        return self::diskChecksHash() ? $this->path : Str::replaceStart('uploads/', 'incoming/', $this->path);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actor_id' => 'integer',
            'size' => 'integer',
            'expires_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
