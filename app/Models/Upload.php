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
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file a person or a program has uploaded to the files disk, or has started to. Only one with `finished_at` counts:
 * until then nothing says the file has arrived. Written by StartUpload, FinishUpload and StoreBase64File only, and an
 * abandoned one is deleted by ClearAbandonedUploads.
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
     * client. Contents aren't checked, so anything serving a file has to send this type, and `nosniff` when it's served
     * from Hub's own address (localResponse()). Images and PDFs open in the browser; everything else downloads.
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
        'ics' => 'text/calendar',
        'eml' => 'message/rfc822',
    ];

    /** The largest file that can be uploaded: 25 MB. */
    public const int MAX_BYTES = 25 * 1024 * 1024;

    /** The largest file that can be sent as base64, measured once decoded: 5 MB. */
    public const int BASE64_MAX_BYTES = 5 * 1024 * 1024;

    /** How long an upload URL lasts, in minutes. */
    public const int URL_MINUTES = 15;

    /** How long after its URL expires an unfinished upload is abandoned, in days. */
    public const int ABANDONED_DAYS = 1;

    /** How long a signed download URL lasts, in minutes. */
    public const int DOWNLOAD_MINUTES = 15;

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
     * What follows the last dot of a file's name, in lower case: the key its type has in TYPES. Not pathinfo(), which
     * depends on the locale.
     */
    public static function extensionOf(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? '' : strtolower(substr($name, $dot + 1));
    }

    /**
     * Where the client's PUT goes. On a local disk that isn't where the file is kept: finishing copies it to `path`,
     * so that using the URL again afterwards can't change a finished file.
     */
    public function putPath(): string
    {
        return self::diskChecksHash() ? $this->path : Str::replaceStart('uploads/', 'incoming/', $this->path);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }

    /**
     * Whether a browser shows the file, rather than downloading it.
     */
    public function opensInBrowser(): bool
    {
        return $this->isImage() || $this->mime_type === 'application/pdf';
    }

    /**
     * The Content-Disposition a download is sent with. Built here because the framework's own fails on some names:
     * it turns `½` into `1/2`, and a slash is refused. The fallback, for clients that can't read the name itself, is
     * ASCII with no `%`, as the header requires.
     */
    public function contentDisposition(): string
    {
        return HeaderUtils::makeDisposition(
            $this->opensInBrowser() ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $this->name,
            (string) preg_replace('/[^\x20-\x7E]|%/u', '_', $this->name),
        );
    }

    /**
     * A short-lived URL that fetches the file straight from its disk, with its recorded type and its name. Null on a
     * local disk, where Hub sends the file itself.
     */
    public function signedUrl(): ?string
    {
        if (! self::diskChecksHash()) {
            return null;
        }

        return self::disk()->temporaryUrl($this->path, now()->addMinutes(self::DOWNLOAD_MINUTES), [
            'ResponseContentType' => $this->mime_type,
            'ResponseContentDisposition' => $this->contentDisposition(),
        ]);
    }

    /**
     * The file sent from a local disk, on Hub's own address: with its recorded type and name, `nosniff` and a sandbox.
     * PDFs have no sandbox, which would likely stop a browser opening them. A 404 when the file has gone.
     */
    public function localResponse(): StreamedResponse
    {
        $disk = self::disk();

        abort_unless($disk->fileExists($this->path), 404);

        $headers = [
            'Content-Type' => $this->mime_type,
            'Content-Disposition' => $this->contentDisposition(),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($this->mime_type !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; sandbox";
        }

        return $disk->response($this->path, headers: $headers);
    }

    /**
     * A short-lived URL that fetches the file with no token, on either disk. On a local one it's the disk's own signed
     * route, which sends localResponse() (AppServiceProvider).
     */
    public function downloadUrl(): string
    {
        return $this->signedUrl() ?? self::disk()->temporaryUrl($this->path, now()->addMinutes(self::DOWNLOAD_MINUTES));
    }

    /**
     * How the file goes into Markdown: an image is shown, anything else is linked. The address has no host, so stored
     * text works on whatever host Hub is at.
     */
    public function markdown(): string
    {
        $name = (string) preg_replace('/[`*_\[\]<>&~|]/', '\\\\$0', $this->name);
        $address = route('uploads.show', $this->id, absolute: false);

        return ($this->isImage() ? '!' : '')."[{$name}]({$address})";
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
