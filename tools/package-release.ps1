[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$module = Join-Path $root 'module'
$utf8 = [Text.UTF8Encoding]::new($false, $true)
$files = @(
    'bookstack-module.json', 'functions.php', 'Gallery.php', 'Settings.php',
    'views/media-gallery.blade.php', 'views/media-gallery-settings.blade.php',
    'views/settings/parts/navbar.blade.php', 'views/layouts/parts/header-links-start.blade.php',
    'assets/gallery.js', 'assets/gallery.css', 'embedded/Engine.php', 'embedded/schema.sql',
    'embedded/Albums.php', 'embedded/AlbumBin.php', 'embedded/Lifecycle.php',
    'embedded/Media.php', 'embedded/Video.php', 'embedded/Tags.php', 'embedded/Items.php',
    'embedded/Activity.php', 'embedded/Resources.php',
    'readme.md'
)

$entries = [ordered]@{}
foreach ($file in $files) {
    $path = Join-Path $module $file
    $source = [IO.File]::ReadAllText($path, $utf8).Replace("`r`n", "`n")
    if (!$source -or $source -match '-----BEGIN [^\r\n]*PRIVATE KEY-----|\b(?:APP_KEY|DB_PASSWORD|CLIENT_SECRET|ACCESS_TOKEN)\s*=\s*["'']?[a-z0-9_+/:-]{12,}') {
        throw "Unexpected release content in $file"
    }
    $entries.Add($file, $source)
}
$version = ($entries['bookstack-module.json'] | ConvertFrom-Json).version
if (!$version -or !$entries['readme.md'].StartsWith("# Media Gallery $version for BookStack")) {
    throw 'Installation guide and manifest versions must match.'
}

# Stable ordering, timestamps and encoding keep local checkout metadata out of the ZIP.
$buffer = [IO.MemoryStream]::new()
try {
    $zip = [IO.Compression.ZipArchive]::new($buffer, [IO.Compression.ZipArchiveMode]::Create, $true)
    try {
        foreach ($file in $files) {
            $entry = $zip.CreateEntry($file, [IO.Compression.CompressionLevel]::Optimal)
            $entry.LastWriteTime = [DateTimeOffset]::new(2000, 1, 1, 0, 0, 0, [TimeSpan]::Zero)
            $entry.ExternalAttributes = 0
            $bytes = $utf8.GetBytes($entries[$file])
            $stream = $entry.Open()
            try { $stream.Write($bytes, 0, $bytes.Length) } finally { $stream.Dispose() }
        }
    } finally { $zip.Dispose() }
    $dist = Join-Path $root 'dist'
    [IO.Directory]::CreateDirectory($dist) | Out-Null
    $output = Join-Path $dist 'media-gallery.zip'
    [IO.File]::WriteAllBytes($output, $buffer.ToArray())
    Get-FileHash -Algorithm SHA256 -LiteralPath $output
} finally { $buffer.Dispose() }
