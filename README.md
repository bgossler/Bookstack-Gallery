# Media Gallery for BookStack

Browse photographs, uploaded videos and video links in BookStack. The gallery uses the existing login and roles, credits the uploader and lets publishers review submissions before they go public.

**[Download v0.6.0](https://github.com/bgossler/Bookstack-Gallery/blob/main/dist/media-gallery.zip?raw=true)** · [Installation guide](module/readme.md) · [Performance report](dist/media-gallery-refactor-report.md)

## Install

Extract `dist/media-gallery.zip` into `themes/<active-theme>/modules/media-gallery/`. Open **Settings → Gallery → System & storage** as a BookStack administrator, enable the gallery and assign roles under **Access & roles**. See the [guide](module/readme.md) for storage requirements and video support.

## Build from source

The [module directory](module/) contains all runtime files and the installation guide. With PowerShell 7, run this command from the repository root.

```powershell
./tools/package-release.ps1
```

The build checks the manifest and guide versions, packages only the listed files and prints the SHA-256 digest of `dist/media-gallery.zip`. The [performance report](dist/media-gallery-refactor-report.md) records the digest of the published build.

## Test locally

Use PHP 8.2 or later with PDO SQLite, mbstring and GD. The checks create temporary catalogs and use simulated BookStack services. No running site or account is required.

```sh
php tests/embedded.php
php tests/gallery_release.php module
php tests/gallery_paging.php module
php tests/gallery_thumbnails.php module
php -d disable_functions=imagewebp tests/gallery_thumbnails.php module
```

Run `php tests/gallery_benchmark.php module 20 50000` to measure catalog operations at 100, 10,000 and 50,000 images. Timings exclude browser and network costs.
