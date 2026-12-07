<#
  Builds a deployable package for cPanel shared hosting (Step 39). Nothing is uploaded or deployed by this script.

  Output:  build\seo-intelligence-<timestamp>.zip  (+ .sha256 and a file manifest)
  Contains: application code, compiled front-end assets (public\build), PRODUCTION Composer dependencies only.
  Excludes: .env and any secrets, .git, .local-db, node_modules, tests, dev/fixture seeders, logs, caches, screenshots, dev tooling.

  Usage:  powershell -ExecutionPolicy Bypass -File scripts\build-release.ps1 [-SkipAssets]
#>
param([switch]$SkipAssets)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
# A unique staging folder per run: editors / language servers / antivirus can briefly lock freshly written vendor files on Windows,
# so cleanup of older staging folders is best-effort and never blocks a build.
$stage = Join-Path $root "build\stage-$stamp"
$zip = Join-Path $root "build\seo-intelligence-$stamp.zip"
New-Item -ItemType Directory -Force (Join-Path $root 'build') | Out-Null
Get-ChildItem (Join-Path $root 'build') -Directory -Filter 'stage*' -ErrorAction SilentlyContinue | ForEach-Object { try { Remove-Item -Recurse -Force $_.FullName -ErrorAction Stop } catch { Write-Host "  (could not remove old staging folder $($_.Name); it is git-ignored and safe to delete later)" } }
New-Item -ItemType Directory -Force $stage | Out-Null

if (-not $SkipAssets) {
    Write-Host '1/5 Building front-end assets...'
    npm run build | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'npm run build failed' }
} else { Write-Host '1/5 Skipping asset build (using existing public\build)' }
if (-not (Test-Path (Join-Path $root 'public\build\manifest.json'))) { throw 'public\build\manifest.json is missing: build the assets first' }

Write-Host '2/5 Copying application files...'
$excludeDirs = @('.git', '.claude', '.agents', '.ai', '.local-db', 'node_modules', 'tests', 'build', '.idea', '.vscode', '.phpunit.cache', 'docs', 'storage\logs', 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views')
$excludeFiles = @('.env', '.env.backup', '.env.production', 'phpunit.xml', 'package.json', 'package-lock.json', 'vite.config.js', '.phpunit.result.cache', 'auth.json', 'capture-screenshots.mjs', 'start-local-db.ps1', 'build-release.ps1', 'DevFixtureSeeder.php', 'LocalDevSeeder.php', 'CLAUDE.md', 'AGENTS.md', 'README.md', '.mcp.json', 'boost.json', '*.log', 'hot')
$xd = $excludeDirs | ForEach-Object { '/XD'; (Join-Path $root $_) }
$xf = $excludeFiles | ForEach-Object { '/XF'; $_ }
# vendor is copied from the local install (which matches composer.lock) and pruned to production packages in step 3.
robocopy $root $stage /E /NFL /NDL /NJH /NJS /NP @xd @xf | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy failed ($LASTEXITCODE)" }

# Empty runtime directories the framework needs (contents are never shipped).
foreach ($d in 'storage\logs', 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views', 'storage\app\private', 'bootstrap\cache') {
    New-Item -ItemType Directory -Force (Join-Path $stage $d) | Out-Null
    # Laravel's standard placeholder so the (otherwise empty) directory exists after extraction.
    [IO.File]::WriteAllText((Join-Path $stage "$d\.gitignore"), "*`n!.gitignore`n")
}
Get-ChildItem (Join-Path $stage 'bootstrap\cache') -File -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne '.gitignore' } | Remove-Item -Force

Write-Host '3/5 Pruning vendor to production dependencies (packages-dev from composer.lock)...'
# `composer install --no-dev` is avoided on purpose: Composer 2 crashes on PHP 8.5 workstations (download/remove steps). The locked
# set is already installed locally, so the dev packages named in composer.lock are removed and the autoloader regenerated offline.
$lock = Get-Content (Join-Path $root 'composer.lock') -Raw | ConvertFrom-Json
$devNames = @($lock.'packages-dev' | ForEach-Object { $_.name })
$removed = 0
foreach ($n in $devNames) {
    $p = Join-Path $stage ('vendor\' + ($n -replace '/', '\'))
    if (Test-Path $p) { Remove-Item -Recurse -Force $p -ErrorAction Stop; $removed++ }
    $vendorDir = Split-Path -Parent $p
    if ((Test-Path $vendorDir) -and -not (Get-ChildItem $vendorDir -Force)) { Remove-Item -Force $vendorDir }
}
if (Test-Path (Join-Path $stage 'vendor\bin')) { Remove-Item -Recurse -Force (Join-Path $stage 'vendor\bin') }
Write-Host "  removed $removed of $($devNames.Count) dev packages"
# Laravel's package discovery reads vendor/composer/installed.json, which still lists every installed package (dev ones included) until
# it is rewritten; a leftover entry for a removed dev package makes the app fail to boot. Do what `install --no-dev` would do.
$fixer = Join-Path $env:TEMP "seo-fix-installed-$stamp.php"
@'
<?php
[$file, $namesFile] = [$argv[1], $argv[2]];
$dev = array_flip(array_filter(array_map('trim', file($namesFile))));
$data = json_decode(file_get_contents($file), true);
$data['packages'] = array_values(array_filter($data['packages'], fn ($p) => ! isset($dev[$p['name']])));
$data['dev'] = false;
$data['dev-package-names'] = [];
file_put_contents($file, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo count($data['packages']) . " production packages recorded in installed.json\n";
'@ | Set-Content $fixer -Encoding ascii
$prevEap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
$namesFile = Join-Path $env:TEMP "seo-dev-names-$stamp.txt"
$devNames | Set-Content $namesFile -Encoding ascii
php $fixer (Join-Path $stage 'vendor\composer\installed.json') $namesFile 2>$null
$fixCode = $LASTEXITCODE
$ErrorActionPreference = $prevEap
Remove-Item $fixer, $namesFile -Force -ErrorAction SilentlyContinue
if ($fixCode -ne 0) { throw 'could not rewrite vendor/composer/installed.json' }
Push-Location $stage
$prev = $ErrorActionPreference
try {
    $ErrorActionPreference = 'Continue'   # Composer prints PHP deprecation notices to stderr; judge by exit code only
    composer dump-autoload --no-dev --optimize --no-scripts 2>$null | Select-Object -Last 2
    $code = $LASTEXITCODE
    $ErrorActionPreference = $prev
    if ($code -ne 0) { throw "composer dump-autoload --no-dev failed (exit $code)" }
    $ErrorActionPreference = 'Continue'
    php -r "require 'vendor/autoload.php'; echo class_exists('Illuminate\Foundation\Application') ? 'autoload ok' : 'autoload BROKEN';" 2>$null
    $ErrorActionPreference = $prev
} finally { $ErrorActionPreference = $prev; Pop-Location }

Write-Host '4/5 Safety checks on the package contents...'
$bad = @()
foreach ($pattern in '.env', '.env.*', '*.log', 'auth.json', '*.pem', '*.key') {
    if ($pattern -eq '.env.*') { $found = Get-ChildItem $stage -Recurse -Force -File -Filter '.env.*' -ErrorAction SilentlyContinue | Where-Object { $_.Name -ne '.env.example' } }
    else { $found = Get-ChildItem $stage -Recurse -Force -File -Filter $pattern -ErrorAction SilentlyContinue | Where-Object { $_.FullName -notmatch '\\vendor\\' } }
    $bad += $found
}
$bad += Get-ChildItem $stage -Recurse -Force -Directory -ErrorAction SilentlyContinue | Where-Object { $_.Name -in '.git', '.local-db', 'node_modules', 'tests' -and $_.FullName -notmatch '\\vendor\\' }
$bad += Get-ChildItem (Join-Path $stage 'vendor') -Recurse -Directory -Filter 'phpunit' -ErrorAction SilentlyContinue | Select-Object -First 1
$installed = Get-Content (Join-Path $stage 'vendor\composer\installed.json') -Raw
foreach ($n in $devNames) { if ($installed.Contains('"name": "' + $n + '"')) { $bad += [pscustomobject]@{ FullName = "installed.json still lists dev package $n" } } }
if ($bad) { $bad | ForEach-Object { Write-Host "  UNEXPECTED: $($_.FullName)" }; throw 'The package contains files that must not be shipped.' }
if (Select-String -Path (Join-Path $stage '.env.example') -Pattern '^(LOCAL_ADMIN_PASSWORD|GEMINI_API_KEY|APP_KEY)=.+' -Quiet) { throw '.env.example contains a value for a secret' }

Write-Host '5/5 Creating the archive...'
# Built with .NET directly so entry names use forward slashes: Windows PowerShell 5.1 Compress-Archive writes backslashes,
# which extract as literal "dir\file" names on Linux cPanel hosts.
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$fs = [IO.File]::Open($zip, [IO.FileMode]::Create)
$archive = New-Object IO.Compression.ZipArchive($fs, [IO.Compression.ZipArchiveMode]::Create)
try {
    $prefixLen = $stage.Length + 1
    foreach ($f in Get-ChildItem $stage -Recurse -File -Force) {
        $entryName = $f.FullName.Substring($prefixLen).Replace('\', '/')
        [void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($archive, $f.FullName, $entryName, [IO.Compression.CompressionLevel]::Optimal)
    }
} finally { $archive.Dispose(); $fs.Dispose() }
$hash = (Get-FileHash $zip -Algorithm SHA256).Hash.ToLower()
"$hash  $(Split-Path -Leaf $zip)" | Set-Content "$zip.sha256" -Encoding ascii
Get-ChildItem $stage -Recurse -File | ForEach-Object { $_.FullName.Substring($stage.Length + 1) } | Sort-Object | Set-Content "$zip.manifest.txt" -Encoding utf8
try { Remove-Item -Recurse -Force $stage -ErrorAction Stop } catch { Write-Host "  (staging folder $stage could not be fully removed; it is git-ignored and safe to delete later)" }

$mb = [math]::Round((Get-Item $zip).Length / 1MB, 1)
Write-Host ''
Write-Host "Package: $zip ($mb MB)"
Write-Host "SHA-256: $hash"
Write-Host 'Nothing was uploaded. Follow docs/DEPLOYMENT_GUIDE.md after the hosting has been inspected and the deployment approved.'
