# Media Gallery 0.8.0 for BookStack

Requires [BookStack v26.03+ with an active theme](https://www.bookstackapp.com/blog/bookstack-release-v26-03/), PHP 8.2+, PDO SQLite, mbstring and GD with JPEG and PNG. GD WebP support enables WebP uploads and smaller thumbnails.

1. Extract the ZIP into `themes/<active-theme>/modules/media-gallery/` so `functions.php` sits directly inside that folder. Install only one copy.
2. Give BookStack write access to private, persistent storage at `storage/app/media-gallery/` or its parent. On LinuxServer.io use `/config/media-gallery-data/`. Start with an empty directory and avoid symlinks.
3. As a BookStack administrator, open **Settings → Gallery → System & storage**. Confirm the storage path and select **Enable gallery** to create the catalog.
4. Under **Access & roles**, assign **Member** for uploads, **Manage** for moderation and **Publish** for public review. Moderators and publishers require membership. Even administrators need a publishing grant. Published media is visible to everyone with site access.
5. Optionally check **Gallery manager** for roles that manage albums, tags and recovery. Only BookStack site administrators can change policies or view reports. Review **Resource limits** before uploading. Defaults reserve 5 GiB and suspend uploads at 90% disk use.
6. Open **Media** and verify uploads and review with the intended accounts.

Under **Access & roles**, search for a user by name or ID to check saved permissions. Confirm elevated grants to the default registration role only if new accounts should receive them.

**Require independent approval** is off by default. When enabled, new public submissions need a publisher other than the uploader and the person requesting publication. Make sure another eligible publisher is available.

**Upgrading from 0.6.0 or 0.7.0** — Pause writes and back up the gallery folder, BookStack database and configuration. Replace the module files in the same folder. The first catalog access upgrades the database. Existing Gallery admin assignments become Gallery managers. Rollback requires the matching backup.

New images are re-encoded for display and download. Private original retention is off by default. Existing files and video originals can still contain metadata.

## Optional Linux tools

- For uploaded video, install `ffmpeg` and `ffprobe` together in `/usr/bin` or `/usr/local/bin`, plus `/usr/bin/prlimit`. Set server and PHP upload limits above the size in **Videos**.
- For antivirus scanning, install `clamscan` in either binary directory and keep its signatures current. Enable scanning under **Security**. Failed or unavailable scans block file uploads.

Executables must be owned by root without group or world write access. PHP must allow `proc_open`, `proc_get_status`, `proc_terminate` and `proc_close`.
