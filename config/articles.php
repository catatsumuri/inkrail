<?php

return [
    'markdown_download_enabled' => env('ARTICLES_MARKDOWN_DOWNLOAD_ENABLED', false),
    'locales' => ['en', 'ja'],
    'public_index_enabled' => env('ARTICLES_PUBLIC_INDEX_ENABLED', true),

    /*
    | What the root URL (/) shows: the "welcome" landing page, or the "articles"
    | public index rendered in place (no redirect). "articles" needs the public
    | index to be enabled; otherwise the welcome page is shown.
    */
    'home_page' => env('ARTICLES_HOME_PAGE', 'welcome'),
    'zenn_repository_path' => env('ZENN_REPOSITORY_PATH'),

    /*
    | Usernames (comma separated in ZENN_PUBLISHERS) of the users allowed to
    | send their articles to the Zenn GitHub repository. When empty, nobody can.
    */
    'zenn_publishers' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ZENN_PUBLISHERS', '')),
    ))),

    /*
    | Largest data.json (article text and edit history) accepted when an article
    | package is imported. It is decoded in memory as a whole, so check the
    | PHP memory limit before raising it far. The package as a whole stays
    | limited to 100 MiB.
    */
    'package_max_data_bytes' => (int) env('ARTICLES_PACKAGE_MAX_DATA_BYTES', 10_485_760),

    /*
    | Where images dropped into the article editor are stored, and the longest
    | side (in pixels) they are scaled down to. Images are served from /images
    | to anyone who knows the content-hash URL, including those of drafts.
    */
    'image_disk' => env('ARTICLE_IMAGE_DISK', 'public'),
    'image_max_dimension' => 2048,

    /*
    | Where articles:backup and the dashboard keep backup archives: a disk from
    | config/filesystems.php (use an S3 compatible one such as R2 when the app
    | filesystem is not persistent) and a directory on it. Kept outside the
    | database so migrate:fresh does not remove them.
    */
    'backup_disk' => env('ARTICLES_BACKUP_DISK', 'local'),
    'backup_directory' => env('ARTICLES_BACKUP_DIR', 'backups'),
];
