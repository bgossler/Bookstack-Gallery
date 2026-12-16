# Media Gallery 0.6.0 for BookStack

Requires [BookStack v26.03+ with an active theme](https://www.bookstackapp.com/blog/bookstack-release-v26-03/), PHP 8.2+, PDO SQLite, mbstring and GD with JPEG and PNG. GD WebP support enables WebP uploads and smaller thumbnails.

1. Extract the ZIP into `themes/<active-theme>/modules/media-gallery/` so `functions.php` sits directly inside that folder. Install only one copy.
2. Give BookStack write access to private, persistent storage at `storage/app/media-gallery/` or its parent. On LinuxServer.io use `/config/media-gallery-data/`. Start with an empty directory and avoid symlinks.
3. As a BookStack administrator, open **Settings → Gallery → System & storage**. Confirm the storage path and select **Enable gallery** to create the catalog.
4. Under **Access & roles**, save the BookStack roles for **Member**, **Manage** and **Publish**. Management and publishing require membership. Even administrators need a publishing grant. Published media is visible to everyone with site access.
5. Open **Media** and verify uploads and review with the intended accounts.

Back up the gallery data folder with the BookStack database and configuration while writes are paused.

## Optional local video uploads

Install FFmpeg at `/usr/bin/ffmpeg` or `/usr/local/bin/ffmpeg`, owned and writable only by root. PHP must allow `proc_open`, `proc_get_status`, `proc_terminate` and `proc_close`. Set PHP and web server upload limits above the clip limit in **Videos**.
