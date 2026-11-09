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

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        /*
         * Menu photographs: public, served to every customer browsing.
         *
         * `public` locally. In production MENU_IMAGE_DISK=s3_public points it
         * at a bucket - the container's own disk is replaced on every
         * redeploy, which took every uploaded photo with it.
         */
        'menu_images' => [
            'driver' => env('MENU_IMAGE_DISK', 'public') === 's3_public' ? 's3' : 'local',
            'root' => env('MENU_IMAGE_DISK', 'public') === 's3_public' ? null : storage_path('app/public'),
            'url' => env('MENU_IMAGE_DISK', 'public') === 's3_public'
                ? env('MENU_IMAGE_URL', env('AWS_URL'))
                : rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('MENU_IMAGE_BUCKET', env('AWS_BUCKET')),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => true,
        ],

        /*
         * The audit archive (audit:archive). Locally a private folder; in
         * production a bucket the database's credentials cannot reach,
         * ideally with object lock (AUDIT_ARCHIVE_DISK=s3_audit).
         */
        'audit_archive' => [
            'driver' => env('AUDIT_ARCHIVE_DISK', 'local') === 's3_audit' ? 's3' : 'local',
            'root' => env('AUDIT_ARCHIVE_DISK', 'local') === 's3_audit' ? null : storage_path('app/private/audit-archive'),
            'visibility' => 'private',
            'key' => env('AUDIT_ARCHIVE_ACCESS_KEY_ID'),
            'secret' => env('AUDIT_ARCHIVE_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AUDIT_ARCHIVE_BUCKET'),
            'throw' => true,
        ],

        /*
         * Driver identity documents: private, never served from a public URL.
         * A separate bucket in production (DOCUMENTS_DISK=s3_private), so a
         * misconfigured public bucket policy cannot expose them.
         */
        'documents' => [
            'driver' => env('DOCUMENTS_DISK', 'local') === 's3_private' ? 's3' : 'local',
            'root' => env('DOCUMENTS_DISK', 'local') === 's3_private' ? null : storage_path('app/private/documents'),
            'visibility' => 'private',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('DOCUMENTS_BUCKET'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => true,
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
