<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        // Hub's files on this server. The app serves its own signed upload and download URLs. It has no visibility
        // setting, as "public" would let anyone download without a signature.
        'files' => [
            'driver' => 'local',
            'root' => storage_path('app/private/files'),
            'serve' => true,
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/files',
            // AppServiceProvider resolves this disk on every boot, which mustn't make its folder.
            'lazy_root_creation' => true,
            'throw' => true,
            'report' => false,
        ],

        // Hub's files in a private R2 bucket, reached only through signed URLs. The endpoint belongs to the account,
        // so it isn't named for this disk.
        'files_r2' => [
            'driver' => 's3',
            'key' => env('FILES_R2_ACCESS_KEY_ID'),
            'secret' => env('FILES_R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            'bucket' => env('FILES_R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            // The SDK sets no limit of its own. These are seconds for each try, and three tries end within a minute.
            'http' => ['connect_timeout' => 5, 'timeout' => 15],
            'throw' => true,
            'report' => false,
        ],

        // Backups (config/backup.php), in a bucket of their own with its own token, so that a leaked files token or a
        // mistake with one bucket doesn't take both.
        'backups_r2' => [
            'driver' => 's3',
            'key' => env('BACKUPS_R2_ACCESS_KEY_ID'),
            'secret' => env('BACKUPS_R2_SECRET_ACCESS_KEY'),
            'region' => 'auto',
            // A string even when unset: null is a TypeError, which the backup commands don't catch, so nothing is emailed.
            'bucket' => (string) env('BACKUPS_R2_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            // Longer than the files disk's, as one request can carry 16 MB of a backup.
            'http' => ['connect_timeout' => 5, 'timeout' => 120],
            'throw' => true,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Files
    |--------------------------------------------------------------------------
    |
    | The disk Hub keeps files on: "files" on this server, or "files_r2" in R2.
    | An empty setting means "files", not the default disk above.
    |
    */

    'files' => [
        'disk' => env('FILES_DISK') ?: 'files',
    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
