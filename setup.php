<?php
/**
 * setup.php — VvvebJs Installer
 *
 * Verified release asset URL (confirmed 03 May 2025):
 *   https://github.com/givanz/VvvebJs/releases/download/2.0.4/VvvebJs.zip
 *
 * On install:
 *   1. Tries GitHub API to find the latest release asset URL dynamically.
 *   2. Falls back to the hardcoded 2.0.4 URL if the API is unreachable.
 *   3. Extracts to ./vvvebjs/
 *   4. Creates ./vvvebjs/projects/
 *
 * Visit: http://your-server/setup.php?action=install
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

define('VVVEB_DIR',       __DIR__ . '/vvvebjs');
define('PROJECTS_DIR',    VVVEB_DIR . '/projects');
define('VERIFY_FILE',     VVVEB_DIR . '/editor.html');

// Hardcoded fallback — confirmed working as of 2025-05-03
define('FALLBACK_URL',    'https://github.com/givanz/VvvebJs/releases/download/2.0.4/VvvebJs.zip');
// GitHub API for auto-detecting latest release
define('GITHUB_API_URL',  'https://api.github.com/repos/givanz/VvvebJs/releases/latest');

$action    = trim($_GET['action'] ?? '');
$steps     = [];
$hasError  = false;
$installed = file_exists(VERIFY_FILE);

function ensureDir(string $p): void { if (!is_dir($p)) @mkdir($p, 0755, true); }
function ok(string $m):   void { global $steps;           $steps[] = [true,  $m]; }
function fail(string $m): void { global $steps, $hasError; $steps[] = [false, $m]; $hasError = true; }

function curlGet(string $url, int $timeout = 30, array $headers = []): string|false
{
    if (!function_exists('curl_init')) return false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT      => 'WPCloner/5.0 (setup)',
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if (!$body || $err || $code >= 400) return false;
    return (string)$body;
}

// ─── Install action ───────────────────────────────────────────────────────────

if (in_array($action, ['install', 'reinstall'], true)) {

    if ($action === 'reinstall' && is_dir(VVVEB_DIR)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(VVVEB_DIR, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) $f->isDir() ? @rmdir((string)$f) : @unlink((string)$f);
        @rmdir(VVVEB_DIR);
        $installed = false;
        ok('Removed existing ./vvvebjs/ directory.');
    }

    // Extensions check
    if (!function_exists('curl_init') && !ini_get('allow_url_fopen')) {
        fail('Need cURL or allow_url_fopen enabled in php.ini.'); goto render;
    }
    if (!class_exists('ZipArchive')) {
        fail('ZipArchive missing — run: sudo apt install php-zip && sudo service apache2 restart'); goto render;
    }
    ok('PHP extensions OK (cURL ✓  ZipArchive ✓).');

    // ── Resolve download URL via GitHub API, fall back to hardcoded ─────────
    $downloadUrl = '';

    ok('Checking GitHub API for latest release …');
    $apiResp = curlGet(GITHUB_API_URL, 15, ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28']);
    if ($apiResp) {
        $release = @json_decode($apiResp, true);
        if ($release && isset($release['assets'])) {
            foreach ($release['assets'] as $asset) {
                if (isset($asset['browser_download_url']) && str_ends_with($asset['browser_download_url'], '.zip')) {
                    $downloadUrl = $asset['browser_download_url'];
                    $tagName     = $release['tag_name'] ?? 'unknown';
                    ok("GitHub API: latest release is <strong>$tagName</strong>, asset: " . basename($downloadUrl));
                    break;
                }
            }
        }
    }

    if (!$downloadUrl) {
        $downloadUrl = FALLBACK_URL;
        ok('GitHub API not reachable — using hardcoded fallback: <span style="font-family:monospace;font-size:.78rem;">2.0.4/VvvebJs.zip</span>');
    }

    // ── Download ─────────────────────────────────────────────────────────────
    ok("Downloading from: <span style='font-family:monospace;font-size:.75rem;'>" . htmlspecialchars($downloadUrl) . "</span> …");

    $tmpZip = sys_get_temp_dir() . '/vvvebjs_install.zip';

    if (function_exists('curl_init')) {
        $data = curlGet($downloadUrl, 180);
    } else {
        $ctx  = stream_context_create([
            'http' => ['follow_location'=>true,'timeout'=>120,'user_agent'=>'WPCloner/5.0'],
            'ssl'  => ['verify_peer'=>false],
        ]);
        $data = @file_get_contents($downloadUrl, false, $ctx);
    }

    if (!$data) {
        fail("Download failed. Please manually download VvvebJs.zip from:<br><a href='https://github.com/givanz/VvvebJs/releases' target='_blank' style='color:#93b4ff'>github.com/givanz/VvvebJs/releases</a><br>and extract it to <code>./vvvebjs/</code> on your server.");
        goto render;
    }

    // Sanity check: must be a ZIP (PK magic bytes)
    if (strlen($data) < 1024 || substr($data, 0, 2) !== 'PK') {
        fail('Downloaded file is not a valid ZIP archive. Got ' . strlen($data) . ' bytes, magic: ' . bin2hex(substr($data, 0, 4)));
        fail("Try manually: download VvvebJs.zip from <a href='https://github.com/givanz/VvvebJs/releases' target='_blank' style='color:#93b4ff'>GitHub releases</a> and unzip to ./vvvebjs/");
        goto render;
    }

    file_put_contents($tmpZip, $data);
    ok('Downloaded ' . number_format(strlen($data)) . ' bytes (' . round(strlen($data)/1024/1024, 1) . ' MB).');

    // ── Extract ──────────────────────────────────────────────────────────────
    ensureDir(VVVEB_DIR);
    $za  = new ZipArchive();
    $res = $za->open($tmpZip);
    if ($res !== true) { fail("ZipArchive::open() error code: $res"); goto render; }

    $count = 0;
    for ($i = 0; $i < $za->numFiles; $i++) {
        $name = (string)$za->getNameIndex($i);
        $dest = VVVEB_DIR . '/' . $name;
        if (str_ends_with($name, '/')) {
            ensureDir($dest);
        } else {
            ensureDir(dirname($dest));
            $bytes = $za->getFromIndex($i);
            if ($bytes !== false) { file_put_contents($dest, $bytes); $count++; }
        }
    }
    $za->close();
    @unlink($tmpZip);
    ok("Extracted $count files to ./vvvebjs/");

    // If ZIP had a top-level folder (e.g. VvvebJs-2.0.4/), flatten it
    if (!file_exists(VERIFY_FILE)) {
        $dirs = array_values(array_filter((array)glob(VVVEB_DIR . '/*'), 'is_dir'));
        if (count($dirs) === 1) {
            $sub = $dirs[0];
            ok('Detected top-level folder <code>' . basename($sub) . '</code> — flattening …');
            $it2 = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($sub, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it2 as $f) {
                $rel  = substr((string)$f, strlen($sub) + 1);
                $dest = VVVEB_DIR . '/' . $rel;
                $f->isDir() ? ensureDir($dest) : (ensureDir(dirname($dest)) ?: null) || rename((string)$f, $dest);
            }
            // cleanup empty subdir
            $it3 = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($sub, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it3 as $f) $f->isDir() ? @rmdir((string)$f) : @unlink((string)$f);
            @rmdir($sub);
        }
    }

    // ── Verify ───────────────────────────────────────────────────────────────
    if (!file_exists(VERIFY_FILE)) {
        fail('<strong>editor.html not found</strong> after extraction.');
        $found = array_map('basename', (array)glob(VVVEB_DIR . '/*'));
        fail('Contents of vvvebjs/: <code>' . implode(', ', array_slice($found, 0, 15)) . '</code>');
        fail("Manual install: download VvvebJs.zip from <a href='https://github.com/givanz/VvvebJs/releases' target='_blank' style='color:#93b4ff'>GitHub releases</a>, unzip to ./vvvebjs/, then check that editor.html is at ./vvvebjs/editor.html");
        goto render;
    }
    ok('Verified: ./vvvebjs/editor.html ✓');

    // Check key JS files
    foreach (['libs/builder/builder.js', 'js/popper.min.js', 'js/bootstrap.min.js'] as $f) {
        if (file_exists(VVVEB_DIR . '/' . $f)) ok("Found: $f ✓");
        else fail("Missing: $f — the ZIP may be incomplete.");
    }
    if ($hasError) goto render;

    // ── Create projects directory ─────────────────────────────────────────────
    ensureDir(PROJECTS_DIR);
    ok('Created ./vvvebjs/projects/ ✓');

    ok('<strong style="color:#4ade80">VvvebJs installed successfully! ✓</strong>');
    $installed = true;
}

render:
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>Setup — WP Cloner</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=Syne:wght@700;800&display=swap"/>
  <style>
    :root{--bg:#07080c;--s:#0d0f17;--b:#1c2030;--a:#4f7ef8;--t:#cdd5e8;--m:#434b63;}
    body{background:var(--bg);color:var(--t);font-family:system-ui,sans-serif;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:1.5rem;}
    h1{font-family:'Syne',sans-serif;}
    .card{background:var(--s);border:1px solid var(--b);border-radius:.9rem;padding:2.25rem;max-width:640px;width:100%;}
    .mono{font-family:'IBM Plex Mono',monospace;font-size:.78rem;}
    .btn{display:inline-block;border-radius:.45rem;padding:.6rem 1.3rem;font-weight:700;font-size:.86rem;text-decoration:none;transition:opacity .15s;}
    .btn:hover{opacity:.87;}
    .btn-p{background:var(--a);color:#fff;}
    .btn-g{background:#1c2233;color:var(--t);}
    .row{display:flex;align-items:flex-start;gap:.5rem;padding:.4rem 0;border-bottom:1px solid var(--b);font-size:.81rem;line-height:1.5;}
    .row:last-child{border:none;}
    code{font-family:'IBM Plex Mono',monospace;font-size:.75rem;background:#0a0b12;padding:.1rem .35rem;border-radius:.25rem;}
  </style>
</head>
<body>
<div class="card">
  <div style="display:flex;align-items:center;gap:.8rem;margin-bottom:1.75rem;">
    <div style="width:38px;height:38px;border-radius:.5rem;background:var(--a);display:flex;align-items:center;justify-content:center;flex-shrink:0;">
      <svg width="18" height="18" fill="none" stroke="#fff" stroke-width="2.2" viewBox="0 0 24 24"><path d="M12 2L2 7l10 5 10-5-10-5zM2 17l10 5 10-5M2 12l10 5 10-5"/></svg>
    </div>
    <div>
      <h1 style="font-size:1.2rem;font-weight:800;letter-spacing:-.01em;">WP Cloner Setup</h1>
      <p class="mono" style="color:var(--m);margin-top:.15rem;">VvvebJs 2.0.4 installer</p>
    </div>
  </div>

  <?php if ($steps): ?>
    <div style="margin-bottom:1.5rem;">
      <?php foreach ($steps as [$good, $msg]): ?>
      <div class="row">
        <span style="flex-shrink:0;color:<?= $good?'#22c55e':'#ef4444' ?>"><?= $good?'✓':'✗' ?></span>
        <span style="color:<?= $good?'var(--t)':'#fca5a5' ?>"><?= $msg ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:.65rem;flex-wrap:wrap;">
      <?php if (!$hasError): ?>
        <a href="cloner.php" class="btn btn-p">Go to Dashboard →</a>
      <?php else: ?>
        <a href="setup.php?action=install" class="btn btn-p">Retry</a>
      <?php endif; ?>
      <a href="setup.php?action=reinstall" class="btn btn-g">Re-install from scratch</a>
    </div>

  <?php elseif ($installed): ?>
    <div style="background:#0b1a10;border:1px solid #14532d;color:#86efac;border-radius:.5rem;padding:.85rem 1rem;margin-bottom:1.25rem;font-size:.84rem;">
      ✓ VvvebJs is installed at <code>./vvvebjs/editor.html</code>
    </div>
    <div style="display:flex;gap:.65rem;">
      <a href="cloner.php" class="btn btn-p">Dashboard →</a>
      <a href="setup.php?action=reinstall" class="btn btn-g">Re-install</a>
    </div>

  <?php else: ?>
    <p style="color:var(--m);font-size:.86rem;margin-bottom:1.15rem;line-height:1.65;">
      Downloads the <strong style="color:var(--t)">official VvvebJs 2.0.4 release</strong> ZIP from GitHub
      and extracts it to <code>./vvvebjs/</code>. Run once before editing cloned sites.
    </p>
    <div class="mono" style="background:#05060a;border:1px solid var(--b);border-radius:.45rem;padding:.8rem 1rem;color:var(--m);line-height:2;margin-bottom:1.4rem;">
      Release : github.com/givanz/VvvebJs/releases/download/2.0.4/VvvebJs.zip<br/>
      Installs: ./vvvebjs/<br/>
      Projects: ./vvvebjs/projects/<br/>
      Requires: php-curl &amp; php-zip
    </div>
    <a href="setup.php?action=install" class="btn btn-p">⬇ Install VvvebJs 2.0.4</a>
  <?php endif; ?>
</div>
</body>
</html>
