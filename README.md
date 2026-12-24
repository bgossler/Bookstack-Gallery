# Media Gallery for BookStack

Browse photographs, uploaded videos and video links in BookStack. The gallery uses the existing login and roles, credits the uploader and lets publishers review submissions before they go public.

**[Download the install ZIP](dist/media-gallery.zip)** · [Installation and upgrade guide](module/readme.md)

## Version 0.8.1

Anyone who can manage BookStack site settings (`settings-manage`) can enable and configure Gallery with their existing login, including users with custom roles. **Publish** remains separate. Upgrading from 0.8.0 requires no database changes.

**Disable Gallery** under **System & storage** hides Media and blocks browsing, direct file links, uploads, review and changes. Site admins can re-enable the gallery with its existing catalog, media and settings.

Under **Settings → Gallery → Access & roles**, assign permissions to BookStack roles. A user's roles combine to determine access. Individual album rules still apply.

The role grids flag the default registration role and ask for confirmation before giving it higher privileges. **Gallery manager** remains a single checkbox for albums, tags and recovery. Site administrators retain control of configuration and reports.

**Require independent approval** defaults to off. When enabled, all new requests for public visibility go to the review queue, including publisher uploads and placements in public albums. Neither the uploader nor the person submitting the request may approve it. If they are different people, a third person with publishing rights is needed. Older pending requests only identify the uploader. Switching the option off restores normal publishing and leaves pending requests in the queue.

### Security and storage changes included since 0.6.0

- Site administrators can assign **Gallery manager** in the existing role grid. Managers can organize albums, maintain tags and handle recovery. Publishing is a separate permission.
- The gallery checks rolling upload limits, storage quotas, free space and concurrent video jobs before processing files. Storage usage includes recycled items. The optional per-user storage quota defaults to unlimited.
- New images are re-encoded to remove identifying metadata. The gallery applies orientation and keeps PNG sRGB rendering intent. It discards arbitrary embedded profiles. A private archive of new originals is optional.
- Remote thumbnails are off by default. Embedded players load on request. Uploaded videos use bounded FFprobe and FFmpeg processes. Optional ClamAV scanning blocks files when the scan cannot complete.
- **Activity log** records changes and blocked operations. Entries are visible to site administrators for 90 days by default. The gallery removes expired records in batches during catalog activity. Security notices appear in Gallery settings.

Back up the catalog and files before upgrading. Schema 3 inventories existing media once. Schema 4 records who requests publication for each album placement. Published items keep their visibility. Legacy files are preserved without retroactive sanitization.

## Install

Extract `dist/media-gallery.zip` into `themes/<active-theme>/modules/media-gallery/`. Open **Settings → Gallery → System & storage** as a BookStack administrator, enable the gallery and assign roles under **Access & roles**. See the [guide](module/readme.md) for storage requirements and video support.

## Build from source

The [module directory](module/) contains all runtime files and the installation guide. With PowerShell 7, run this command from the repository root.

```powershell
./tools/package-release.ps1
```

The build checks the manifest and guide versions, packages only the listed files and prints the SHA-256 digest of `dist/media-gallery.zip`.

## Test locally

Use PHP 8.2 or later with PDO SQLite, mbstring and GD. The checks create temporary catalogs and use simulated BookStack services. No running site or account is required.

```sh
php tests/embedded.php
php tests/gallery_release.php module
php tests/gallery_paging.php module
php tests/gallery_resources.php
php tests/gallery_activity.php
php tests/gallery_approval.php module
php tests/gallery_media_safety.php
php tests/gallery_thumbnails.php module
php -d disable_functions=imagewebp tests/gallery_thumbnails.php module
```

The media safety test also processes a generated clip when the Linux video tools are present. For a mocked browser check, install Playwright and Chromium in your test environment, then run `node tests/gallery_ui.cjs`.

Run `php tests/gallery_benchmark.php module 20 50000` to measure catalog operations at 100, 10,000 and 50,000 images. Timings exclude browser and network costs.
