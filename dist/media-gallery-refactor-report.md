# Media Gallery 0.6.0 — performance and release review

**15 December 2026** · [Installation ZIP](media-gallery.zip) · 82,472 bytes · 19 files

The largest delay came from selecting and ordering the gallery records. With 10,000 images, the median time to build the first 60 cards fell from **4,279 ms to 10.8 ms**. At 50,000 images the same operation took **47 ms**. The response stayed under 47 KB in all three fixtures. The main remaining database bottleneck is substring search.

These measurements cover the embedded PHP and SQLite engine on one machine. They exclude BookStack startup, browser rendering, network transfer and simultaneous visitors. Use them to compare code paths. They cannot establish how quickly a visitor sees the first photograph.

## What changed

| Area | Finding and change shipped |
| --- | --- |
| Recent media | The old query ranked full records twice and repeated a published-placement lookup for every candidate. The new path uses a date index, counts distinct visible IDs using a covering index, and loads full records for the requested page. It scans from the nearer end for late pages. |
| Permissions and metadata | A 60-card page used to fetch placements and tags per card. It now fetches each set in a batch and reads album permissions for the relevant IDs in one snapshot. An explicitly published file can still appear without exposing its restricted album. |
| Album and search results | Queries exclude recycled records early. Tag counts check visible assignments. Contributor totals are grouped in SQLite. Video searches start with the video records. The browser cancels superseded list and search requests. |
| Thumbnails | Each album-scoped request now checks the placement directly. Expiry cleanup runs on catalog activity, outside the file stream. New images use the smaller of a 480-pixel PNG and a validated WebP at quality 80 when supported. PNG remains available for existing PNG thumbnails and video posters. |
| Browser delivery | Versioned CSS and JavaScript use separate content hashes and private immutable caching. Unversioned requests revalidate. Protected files retain authorization on every request and `private, no-store`. The first six cards request thumbnails eagerly, and later cards use browser lazy loading. |

### Transfer sizes

A synthetic 1,280 × 720 scene with textured terrain and a status panel produced a 480 × 270 thumbnail of **69,035 bytes as PNG** and **12,912 bytes as WebP**, an 81.3% reduction. This is a single example. Thumbnail size varies with content. The original remains available at full quality.

The packaged JavaScript and CSS total 169,129 bytes uncompressed. A local gzip trial reduced them to 37,852 bytes combined. Verify actual HTTP compression at the host. ZIP compression affects installation only.

## Measurements from the extracted ZIP

Each cell shows **median / 95th percentile in milliseconds** for 20 sequential runs after one warmup. The first and late pages return up to 60 cards. The late offsets were 60, 9,000 and 45,000.

| Request | 100 images | 10,000 images | 50,000 images |
| --- | ---: | ---: | ---: |
| First page | 3.06 / 3.46 | 10.80 / 11.70 | 47.42 / 56.82 |
| Late page | 2.69 / 2.95 | 12.76 / 13.63 | 68.97 / 77.00 |
| One album | 1.88 / 2.19 | 13.11 / 15.74 | 36.90 / 41.67 |
| Album directory | 1.15 / 1.31 | 6.52 / 7.28 | 39.17 / 46.23 |
| Image search | 2.28 / 2.61 | 80.92 / 100.94 | 455.05 / 547.61 |
| Video search, no matches | 1.36 / 1.53 | 4.02 / 4.43 | 14.78 / 15.60 |
| Album, tag and contributor search | 1.42 / 1.66 | 17.87 / 18.70 | 234.66 / 292.22 |
| Thumbnail access and tiny file read | 1.06 / 1.69 | 1.11 / 1.22 | 1.20 / 1.40 |
| First page JSON, bytes | 46,300 | 46,562 | 46,682 |

**Method.** Windows PHP CLI 8.3.31, SQLite 3.51.3, schema 2. The fixture uses 37 owners, 10 named albums plus Unsorted, 20 tags and mixed image formats. Ten percent of images have both a published and a member placement. Each measurement opens the engine, checks housekeeping and encodes JSON or reads a seven-byte thumbnail fixture using a simulated stream response. This includes a conservative extra housekeeping check for the thumbnail case. Database creation is excluded. The 50,000-image fixture contains metadata only. It does not model 50,000 original files or video playback.

The 0.5.3 comparison used the same first-page workload, PHP and SQLite with schema 1. Its 10,000-image median and p95 were 4,279.45 and 4,741.41 ms over 20 measured runs. Both versions returned 60 results and 46,562 bytes. A separate three-run baseline confirmed the slow path. No 50,000-image baseline is claimed.

## Next work in priority order

1. **Measure the actual user experience.** Use an isolated BookStack install with representative screenshots, an empty browser cache, then a repeat visit. Test one and ten readers with an upload in progress. Record first visible thumbnail, largest contentful paint, per-request waiting time and total bytes. A suggested acceptance target is a first visible thumbnail within two seconds at the 95th percentile on the agreed connection. This target has not been tested.
2. **Index search if large catalogs are expected.** At 50,000 images the image branch alone reached 548 ms at p95. Grouped search waits for all three requests. Evaluate an optional SQLite FTS5 trigram index for substring matching, with a fallback for short queries and hosts without that extension. Reapply placement visibility, category aliases and recycling rules before returning results. Test Unicode case folding and index updates on edits and removal.
3. **Measure permissions and paging under load.** Exact totals still scan visible placement keys. The late-page test favors the reverse scan. Test the middle of the catalog, sparse public access, many albums, longer captions, large tag lists and concurrent writes. If those costs matter, use cursor pagination and request exact totals separately.
4. **Optimize full-screen viewing only after measuring transfers.** The viewer still opens the original. Consider a bounded display image with the original reserved for zoom or download. Keep media private and test permission revocation before considering any changes to caching.

## Clean-install checks

The flat ZIP contains 18 runtime files and `readme.md`. Two consecutive builds produced the same SHA-256. The package uses separate settings keys and a private data path. It has no sample catalog, user records, preset role mappings, external login configuration, credentials, test scripts or development endpoints. Signing material is derived from the installing BookStack instance at runtime. Supported external video providers remain available to users who add links.

PHP and JavaScript syntax, isolated activation, empty catalog, role defaults, paging, search, visibility, recycling, storage recovery, WebP and PNG fallback passed. The setup test used simulated BookStack services. A real BookStack installation, browser session, FFmpeg transcode and network load test remain unverified for this ZIP.

**Reproduce locally.** Extract the ZIP to an empty directory. From the project root run `php tests/gallery_benchmark.php <extracted-directory> 20 50000`. Run `php tests/gallery_paging.php <extracted-directory>` for visibility and paging. With GD enabled, run `php tests/gallery_release.php <extracted-directory>` and `php tests/gallery_thumbnails.php <extracted-directory>`. The test scripts stay outside the installation ZIP.

**ZIP SHA-256** `21F8716C44DFEAB1C056D362ABA7649746F6A4F4067ADA68E3125A70F2841223`
