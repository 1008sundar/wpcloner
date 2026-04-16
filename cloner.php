<?php
/**
 * cloner.php  —  WP Site Cloner v7
 *
 * KEY FIX (v7):  Subdomain / www-redirect host detection
 * ────────────────────────────────────────────────────────
 * After fetching the first page with cURL FOLLOWLOCATION we read the
 * CURLINFO_EFFECTIVE_URL to learn the *real* canonical host.
 * We then build an "accepted hosts" set that includes:
 *   • the host the user typed
 *   • the host the server actually served (after redirect)
 *   • the www ↔ non-www counterpart of both
 * Any page or link on any of these hosts is treated as internal.
 *
 * Modes
 * ──────
 *  GET  /cloner.php                       → Dashboard (all projects)
 *  GET  /cloner.php?action=stream&url=…   → SSE real-time crawl stream
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

define('BASE_DIR',     __DIR__);
define('VVVEB_DIR',    BASE_DIR . '/vvvebjs');
define('PROJECTS_DIR', VVVEB_DIR . '/projects');
define('LOG_FILE',     BASE_DIR . '/cloner.log');
define('MAX_PAGES',    80);

set_time_limit(0);
ini_set('memory_limit', '512M');

// ─── Logging ──────────────────────────────────────────────────────────────────

$_log = '';
function logMsg(string $m, bool $toFile = true): void {
    global $_log;
    $line = '[' . date('H:i:s') . '] ' . $m;
    $_log .= $line . "\n";
    if ($toFile) @file_put_contents(LOG_FILE, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

// ─── SSE ─────────────────────────────────────────────────────────────────────

function sseSetup(): void {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no');
    ini_set('output_buffering', '0');
    ini_set('zlib.output_compression', '0');
}

function sseEvent(string $type, array $data): void {
    $data['type'] = $type;
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    @ob_flush(); @flush();
}

function sseProgress(int $pct, string $msg, array $extra = []): void {
    sseEvent('progress', array_merge(['pct' => $pct, 'msg' => $msg], $extra));
}

// ─── HTTP fetch ───────────────────────────────────────────────────────────────

/**
 * Fetch a URL.
 * Returns ['body' => string, 'effective_url' => string] or false on failure.
 */
function fetchFull(string $url, int $timeout = 25): array|false {
    if (!function_exists('curl_init')) {
        $ctx  = stream_context_create([
            'http' => ['timeout'=>$timeout,'user_agent'=>'WPCloner/7.0','ignore_errors'=>true],
            'ssl'  => ['verify_peer'=>false,'verify_peer_name'=>false],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) return false;
        return ['body' => (string)$body, 'effective_url' => $url];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,   // follow redirects
        CURLOPT_MAXREDIRS      => 8,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; WPCloner/7.0)',
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml,*/*;q=0.9'],
    ]);
    $body        = curl_exec($ch);
    $code        = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effectiveUrl= (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $err         = curl_error($ch);
    curl_close($ch);

    if (!$body || $err || $code >= 400) {
        logMsg("FAIL [$code] $err  url=$url");
        return false;
    }
    return ['body' => (string)$body, 'effective_url' => $effectiveUrl];
}

/** Simple fetch — returns body string or false. */
function fetch(string $url, int $timeout = 20): string|false {
    $r = fetchFull($url, $timeout);
    return $r !== false ? $r['body'] : false;
}

// ─── Host utilities ───────────────────────────────────────────────────────────

/**
 * Given a hostname return all variants we should accept as "same site".
 * e.g. "workwellengineers.com"  → ["workwellengineers.com","www.workwellengineers.com"]
 *      "www.workwellengineers.com" → ["www.workwellengineers.com","workwellengineers.com"]
 *      "blog.example.com"       → ["blog.example.com"]   (subdomain kept as-is)
 */
function acceptedHosts(string ...$rawHosts): array {
    $set = [];
    foreach ($rawHosts as $h) {
        $h = strtolower(trim($h));
        if (!$h) continue;
        $set[$h] = true;
        // Add/remove www counterpart only for root domains or www. prefix
        if (str_starts_with($h, 'www.')) {
            $set[substr($h, 4)] = true;  // strip www.
        } else {
            // Only add www. if it looks like a root domain (one dot, no subdomain)
            $parts = explode('.', $h);
            if (count($parts) === 2) {
                $set['www.' . $h] = true;
            }
        }
    }
    return array_keys($set);
}

function isAcceptedHost(string $host, array $accepted): bool {
    return in_array(strtolower($host), $accepted, true);
}

// ─── URL utilities ────────────────────────────────────────────────────────────

function normaliseUrl(string $url): string {
    $url = (string)strtok($url, '#');   // strip fragment
    return rtrim($url, '?& ');
}

function resolveUrl(string $url, string $base): string {
    $url = trim($url);
    if (!$url || $url === '#')                return '';
    if (str_starts_with($url, 'data:'))       return '';
    if (str_starts_with($url, 'javascript:')) return '';
    if (str_starts_with($url, '//'))          return 'https:' . $url;
    if (str_starts_with($url, 'http'))        return $url;
    $p = parse_url($base);
    if (!$p) return '';
    $s = $p['scheme'] ?? 'https';
    $h = $p['host']   ?? '';
    if (str_starts_with($url, '/')) return "$s://$h$url";
    $dir = rtrim(dirname($p['path'] ?? '/'), '/');
    return "$s://$h$dir/$url";
}

function urlToFilePath(string $url): string {
    $path = parse_url($url, PHP_URL_PATH) ?? '/';
    $path = trim($path, '/');
    if ($path === '') return 'index.html';
    if (pathinfo($path, PATHINFO_EXTENSION) !== '') return $path;
    return $path . '/index.html';
}

function assetPrefix(string $filePath): string {
    $depth = substr_count($filePath, '/');
    return $depth === 0 ? './' : str_repeat('../', $depth);
}

function safeFilename(string $url): string {
    $path = parse_url($url, PHP_URL_PATH) ?? '';
    $name = basename($path);
    $name = (string)preg_replace('/[?#].*$/', '', $name);
    $name = (string)preg_replace('/[^a-zA-Z0-9._\-]/', '_', $name);
    if (strlen($name) > 100) $name = substr($name, 0, 80) . '_' . substr(md5($url), 0, 8);
    return $name ?: 'asset_' . md5($url);
}

function ensureDir(string $p): void { if (!is_dir($p)) @mkdir($p, 0755, true); }

// ─── Asset downloader ─────────────────────────────────────────────────────────

function downloadAsset(string $remoteUrl, string $assetBase, array $accepted, string $prefix): string {
    $h = strtolower(parse_url($remoteUrl, PHP_URL_HOST) ?? '');
    if ($h && !isAcceptedHost($h, $accepted)) return $remoteUrl;  // external → keep

    $ext = strtolower(pathinfo(parse_url($remoteUrl, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
    $ext = (string)preg_replace('/[?#].*$/', '', $ext);
    $sub = match(true) {
        $ext === 'css'                                                            => 'css',
        $ext === 'js'                                                             => 'js',
        in_array($ext, ['jpg','jpeg','png','gif','svg','webp','ico','avif','bmp'])=> 'img',
        in_array($ext, ['woff','woff2','ttf','eot','otf'])                        => 'fonts',
        default                                                                   => 'misc',
    };
    ensureDir($assetBase . '/' . $sub);
    $fn   = safeFilename($remoteUrl);
    $dest = $assetBase . '/' . $sub . '/' . $fn;
    $rel  = $prefix . 'assets/' . $sub . '/' . $fn;

    if (!file_exists($dest)) {
        $data = fetch($remoteUrl, 15);
        if ($data !== false) file_put_contents($dest, $data);
        else logMsg("  ⚠ asset skip: $remoteUrl");
    }
    return $rel;
}

// ─── CSS url() rewriter ───────────────────────────────────────────────────────

function rewriteCssUrls(string $css, string $assetBase, string $pageUrl, array $accepted, string $prefix): string {
    return (string)preg_replace_callback(
        '/url\(\s*([\'"]?)([^\'"\)\s]+)\1\s*\)/i',
        function(array $m) use ($assetBase, $pageUrl, $accepted, $prefix): string {
            $raw = trim($m[2]);
            if (str_starts_with($raw,'data:') || str_starts_with($raw,'#')) return $m[0];
            $abs = resolveUrl($raw, $pageUrl);
            if (!$abs) return $m[0];
            $h = strtolower(parse_url($abs, PHP_URL_HOST) ?? '');
            if ($h && !isAcceptedHost($h, $accepted)) return $m[0];
            return "url('" . downloadAsset($abs, $assetBase, $accepted, $prefix) . "')";
        }, $css
    ) ?? $css;
}

// ─── HTML asset rewriter ──────────────────────────────────────────────────────

function rewriteAssets(string $html, string $assetBase, string $pageUrl, array $accepted, string $prefix): string {
    // Tag attributes
    $html = (string)preg_replace_callback(
        '/(<(?:img|script|link|source|video|audio|input|iframe)\b[^>]*?\s)(src|href|data-src|data-lazy-src|poster|srcset)\s*=\s*([\'"])([^\'"]+)\3/i',
        function(array $m) use ($assetBase, $pageUrl, $accepted, $prefix): string {
            [$full, $tagPart, $attr, $q, $val] = $m;
            $al = strtolower($attr);
            if ($al === 'href') {
                if (!preg_match('/<link\b/i', $tagPart)) return $full;
                if (preg_match('/rel\s*=\s*[\'"]([^\'"]+)[\'"]/i', $tagPart, $rm) &&
                    !in_array(strtolower(trim($rm[1])), ['stylesheet','preload','prefetch'], true)) return $full;
            }
            if ($al === 'srcset') {
                $parts = array_map(function(string $part) use ($assetBase, $pageUrl, $accepted, $prefix): string {
                    $part = trim($part); if (!$part) return $part;
                    $pieces = preg_split('/\s+/', $part, 2) ?: [];
                    $url  = $pieces[0] ?? ''; $desc = isset($pieces[1]) ? ' '.$pieces[1] : '';
                    $abs = resolveUrl($url, $pageUrl); if (!$abs) return $part;
                    $h = strtolower(parse_url($abs, PHP_URL_HOST) ?? '');
                    if ($h && !isAcceptedHost($h, $accepted)) return $part;
                    return downloadAsset($abs, $assetBase, $accepted, $prefix) . $desc;
                }, explode(',', $val));
                return $tagPart . $attr . '=' . $q . implode(', ', $parts) . $q;
            }
            $abs = resolveUrl($val, $pageUrl); if (!$abs) return $full;
            $h = strtolower(parse_url($abs, PHP_URL_HOST) ?? '');
            if ($h && !isAcceptedHost($h, $accepted)) return $full;
            return $tagPart . $attr . '=' . $q . downloadAsset($abs, $assetBase, $accepted, $prefix) . $q;
        }, $html
    ) ?? $html;

    // <style> blocks
    $html = (string)preg_replace_callback('/<style(\b[^>]*)>(.*?)<\/style>/is',
        fn($m) => '<style'.$m[1].'>'.rewriteCssUrls($m[2], $assetBase, $pageUrl, $accepted, $prefix).'</style>',
        $html) ?? $html;

    // Inline style=""
    $html = (string)preg_replace_callback('/\bstyle\s*=\s*([\'"])(.*?)\1/is',
        fn($m) => 'style='.$m[1].rewriteCssUrls($m[2], $assetBase, $pageUrl, $accepted, $prefix).$m[1],
        $html) ?? $html;

    return $html;
}

// ─── WordPress junk stripper ──────────────────────────────────────────────────

function stripWpJunk(string $html): string {
    $html = (string)preg_replace('#<link[^>]+(?:api\.w\.org|wp-json|oembed|wlwmanifest|EditURI|shortlink)[^>]*/?\s*>#i', '', $html);
    $html = (string)preg_replace('#<meta[^>]+name=[\'"]generator[\'"][^>]*/?\s*>#i', '', $html);
    $html = (string)preg_replace('#<div[^>]+id=[\'"]wpadminbar[\'"][^>]*>.*?</div>\s*#is', '', $html);
    $html = (string)preg_replace('#<!--\s*/?wp:[^>]*-->#', '', $html);
    $html = (string)preg_replace('#<script[^>]*>\s*(?:window\._wpemojiSettings|/\*\*[\s\S]*?emoji)[\s\S]*?</script>#i', '', $html);
    $html = (string)preg_replace('#<style[^>]*>\s*img\.wp-smiley[\s\S]*?</style>#i', '', $html);
    $html = (string)preg_replace_callback('#(<body\b[^>]*\bclass\s*=\s*[\'"])([^\'"]+)([\'"])#i', function($m) {
        $cls = array_filter(preg_split('/\s+/', $m[2]) ?: [],
            fn($c) => $c !== '' && !str_starts_with($c,'wp-') && $c !== 'admin-bar' && $c !== 'logged-in');
        return $m[1].implode(' ', $cls).$m[3];
    }, $html) ?? $html;
    return $html;
}

// ─── Extract internal links ───────────────────────────────────────────────────

function extractInternalLinks(string $html, string $pageUrl, array $accepted): array {
    $links = [];
    preg_match_all('/<a\b[^>]+href\s*=\s*[\'"]([^\'"#?][^\'"]*)[\'"][^>]*>/i', $html, $m);
    foreach ($m[1] as $href) {
        $abs = resolveUrl(trim($href), $pageUrl);
        if (!$abs) continue;
        $host = strtolower(parse_url($abs, PHP_URL_HOST) ?? '');
        if (!isAcceptedHost($host, $accepted)) continue;    // ← uses accepted set, not just siteHost
        $path = parse_url($abs, PHP_URL_PATH) ?? '/';
        // Skip non-HTML resource extensions
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext && !in_array($ext, ['html','htm','php',''], true)) continue;
        // Skip WP admin / system paths
        if (preg_match('#/(wp-admin|wp-login|wp-cron|xmlrpc|feed|wp-json|wp-includes/js)#i', $path)) continue;
        // Normalise to canonical host (first in accepted list = what we started with after redirect)
        $scheme = parse_url($abs, PHP_URL_SCHEME) ?: 'https';
        $clean  = $scheme . '://' . $accepted[0] . $path;
        $links[] = $clean;
    }
    return array_values(array_unique($links));
}

// ─── Rewrite internal <a href> links ─────────────────────────────────────────

function rewriteInternalLinks(string $html, string $pageFilePath, array $accepted, array $urlToFile): string {
    // Build regex alternation for all accepted hosts
    $hostPat = implode('|', array_map(fn($h) => preg_quote($h, '/'), $accepted));

    return (string)preg_replace_callback(
        '/(<a\b[^>]*?\s)href\s*=\s*([\'"])(https?:\/\/(?:' . $hostPat . ')[^\'"]*)\2/i',
        function(array $m) use ($urlToFile, $pageFilePath, $accepted): string {
            $absUrl  = normaliseUrl($m[3]);
            $path    = parse_url($absUrl, PHP_URL_PATH) ?? '/';
            // Try all accepted hosts to find the file
            $targetFile = null;
            foreach ($accepted as $h) {
                $try  = 'https://' . $h . $path;
                $try2 = 'https://' . $h . rtrim($path,'/') . '/';
                if (isset($urlToFile[$try]))  { $targetFile = $urlToFile[$try];  break; }
                if (isset($urlToFile[$try2])) { $targetFile = $urlToFile[$try2]; break; }
            }
            if (!$targetFile) $targetFile = urlToFilePath($absUrl);
            $rel = relativePath($pageFilePath, $targetFile);
            return $m[1] . 'href=' . $m[2] . $rel . $m[2];
        },
        $html
    ) ?? $html;
}

function relativePath(string $from, string $to): string {
    $fromParts = explode('/', dirname($from));
    $toParts   = explode('/', $to);
    while (count($fromParts) > 0 && count($toParts) > 0 && $fromParts[0] === $toParts[0]) {
        array_shift($fromParts);
        array_shift($toParts);
    }
    $up = str_repeat('../', count($fromParts));
    return ($up ?: './') . implode('/', $toParts);
}

// ─── Project stats ────────────────────────────────────────────────────────────

function countProjectPages(string $projectDir): int {
    if (!is_dir($projectDir)) return 0;
    $count = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($projectDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        if (str_contains($f->getPathname(), DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR)) continue;
        if (strtolower($f->getExtension()) === 'html') $count++;
    }
    return $count;
}

function projectSizeMB(string $projectDir): float {
    if (!is_dir($projectDir)) return 0.0;
    $total = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($projectDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if ($f->isFile()) $total += $f->getSize();
    return round($total / 1024 / 1024, 2);
}

// ─── Core multi-page crawler ──────────────────────────────────────────────────

function cloneSiteSSE(string $startUrl): void {
    $startUrl = normaliseUrl(rtrim($startUrl, '/'));
    if (!filter_var($startUrl, FILTER_VALIDATE_URL)) {
        sseEvent('error', ['message' => "Invalid URL: $startUrl"]); return;
    }

    $inputHost = strtolower(parse_url($startUrl, PHP_URL_HOST) ?? '');
    if (!$inputHost) {
        sseEvent('error', ['message' => 'Cannot parse host from URL.']); return;
    }

    // ── Step 1: fetch the home page to discover the real canonical host ───────
    sseProgress(2, "Connecting to $inputHost …");
    $firstFetch = fetchFull($startUrl . '/', 30);

    if ($firstFetch === false) {
        // Try without trailing slash
        $firstFetch = fetchFull($startUrl, 30);
    }
    if ($firstFetch === false) {
        sseEvent('error', ['message' => "Cannot connect to $startUrl — check the URL is reachable."]); return;
    }

    // Canonical host = host of the effective URL after all redirects
    $effectiveUrl  = normaliseUrl($firstFetch['effective_url']);
    $canonicalHost = strtolower(parse_url($effectiveUrl, PHP_URL_HOST) ?? $inputHost);

    // Build the accepted-hosts set: input, canonical, and their www↔non-www counterparts
    $accepted = acceptedHosts($inputHost, $canonicalHost);
    logMsg("Input host    : $inputHost");
    logMsg("Canonical host: $canonicalHost");
    logMsg("Accepted hosts: " . implode(', ', $accepted));

    // Use canonical host for project naming
    $siteName   = (string)preg_replace('/[^a-zA-Z0-9_\-]/', '_', $canonicalHost);
    $projectDir = PROJECTS_DIR . '/' . $siteName;
    $assetBase  = $projectDir . '/assets';
    foreach (['','/css','/js','/img','/fonts','/misc'] as $s) ensureDir($assetBase . $s);

    sseProgress(4, "Crawling " . implode(', ', $accepted) . " …", ['project' => $siteName]);
    logMsg("=== START: $startUrl → project=$siteName ===");

    // ── BFS queue ─────────────────────────────────────────────────────────────
    // Normalise the start URL to canonical host
    $startPath  = parse_url($effectiveUrl, PHP_URL_PATH) ?: '/';
    $startNorm  = 'https://' . $canonicalHost . rtrim($startPath, '/') . '/';

    $queue     = [$startNorm];
    $visited   = [];    // normalised URL → local file path
    $urlToFile = [];
    $pageData  = [];    // normalised URL → ['html'=>…, 'file'=>…]
    $discovered = 1;   // for display only

    $pagesDone = 0;

    while (!empty($queue) && $pagesDone < MAX_PAGES) {
        $url = array_shift($queue);
        $url = normaliseUrl($url);
        // Ensure trailing slash for directory URLs
        $urlPath = parse_url($url, PHP_URL_PATH) ?? '/';
        if (pathinfo($urlPath, PATHINFO_EXTENSION) === '') {
            $url = rtrim($url, '/') . '/';
        }
        if (isset($visited[$url])) continue;

        $filePath = urlToFilePath($url);
        $visited[$url]   = $filePath;
        $urlToFile[$url] = $filePath;

        $pct = (int)min(88, 5 + ($pagesDone / max($discovered, 1)) * 80);
        sseProgress($pct,
            "Page " . ($pagesDone + 1) . "/" . min($discovered, MAX_PAGES) . ": $urlPath",
            ['page' => $pagesDone + 1, 'total' => min($discovered, MAX_PAGES)]
        );
        logMsg("Fetch [$pagesDone] $url → $filePath");

        // Always re-fetch using canonical host URL to avoid redirect loops
        $result = fetchFull($url, 30);
        if ($result === false) {
            logMsg("  ⚠ Cannot fetch: $url — skip");
            $pagesDone++;
            continue;
        }

        $html = $result['body'];
        logMsg("  " . number_format(strlen($html)) . " bytes");

        // Strip WP noise
        $html = stripWpJunk($html);

        // Discover links BEFORE asset rewriting (originals needed)
        $newLinks = extractInternalLinks($html, $url, $accepted);
        foreach ($newLinks as $link) {
            $norm = normaliseUrl($link);
            $lPath = parse_url($norm, PHP_URL_PATH) ?? '/';
            if (pathinfo($lPath, PATHINFO_EXTENSION) === '') $norm = rtrim($norm,'/').'/';
            if (!isset($visited[$norm]) && !in_array($norm, $queue, true)) {
                $queue[] = $norm;
                $discovered++;
            }
        }
        $discovered = min($discovered, MAX_PAGES);

        // Rewrite assets
        $prefix = assetPrefix($filePath);
        $html   = rewriteAssets($html, $assetBase, $url, $accepted, $prefix);

        $pageData[$url] = ['html' => $html, 'file' => $filePath];
        $pagesDone++;
    }

    // ── Second pass: rewrite internal <a href> links ──────────────────────────
    sseProgress(92, "Rewriting internal links across " . count($pageData) . " pages …");
    logMsg("Link rewrite pass: " . count($pageData) . " pages");

    foreach ($pageData as $url => ['html' => $html, 'file' => $filePath]) {
        $html = rewriteInternalLinks($html, $filePath, $accepted, $urlToFile);
        $meta = "\n<!-- WP Cloner v7 | " . $canonicalHost . " | " . date('Y-m-d H:i:s') . " -->\n";
        $html = (string)preg_replace('/(<head\b[^>]*>)/i', '$1' . $meta, $html, 1);
        $dest = $projectDir . '/' . $filePath;
        ensureDir(dirname($dest));
        file_put_contents($dest, $html);
        logMsg("  saved: $filePath");
    }

    $pageCount = count($pageData);
    $sizeMB    = projectSizeMB($projectDir);
    logMsg("=== DONE: $pageCount pages, {$sizeMB} MB, hosts=" . implode(',', $accepted) . " ===");

    sseProgress(100, "Done! $pageCount pages cloned ({$sizeMB} MB).");
    sseEvent('done', [
        'success' => true,
        'message' => "Cloned $pageCount pages.",
        'project' => $siteName,
        'display' => str_replace('_', '.', $siteName),
        'pages'   => $pageCount,
        'size_mb' => $sizeMB,
        'hosts'   => $accepted,
        'path'    => 'vvvebjs/projects/' . $siteName . '/index.html',
    ]);
}

// ─── Routes ───────────────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'stream') {
    $url = trim($_GET['url'] ?? '');
    sseSetup();
    if (!$url) { sseEvent('error', ['message' => 'No URL provided.']); exit; }
    cloneSiteSSE($url);
    exit;
}

// ─── Dashboard ────────────────────────────────────────────────────────────────

$vvvebOk  = file_exists(VVVEB_DIR . '/editor.html');
$projects = [];

if (is_dir(PROJECTS_DIR)) {
    foreach (array_diff((array)scandir(PROJECTS_DIR), ['.','..']) as $entry) {
        $pDir = PROJECTS_DIR . '/' . $entry;
        if (!is_dir($pDir)) continue;
        $indexFile = $pDir . '/index.html';
        $projects[] = [
            'name'      => $entry,
            'display'   => str_replace('_', '.', $entry),
            'pages'     => countProjectPages($pDir),
            'size'      => projectSizeMB($pDir),
            'modified'  => date('d M Y, H:i', (int)(file_exists($indexFile) ? filemtime($indexFile) : filectime($pDir))),
            'has_index' => file_exists($indexFile),
        ];
    }
    usort($projects, fn($a,$b) => strcmp($b['modified'], $a['modified']));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>WP Cloner — Dashboard</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=Syne:wght@700;800&display=swap"/>
  <style>
    :root{--bg:#07080c;--s1:#0d0f17;--s2:#111420;--bdr:#1c2030;--a:#4f7ef8;--a2:#7c3aed;--g:#22c55e;--r:#ef4444;--tx:#cdd5e8;--mu:#434b63;}
    *,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
    body{background:var(--bg);color:var(--tx);font-family:system-ui,sans-serif;min-height:100vh;}
    h1{font-family:'Syne',sans-serif;}
    .mono{font-family:'IBM Plex Mono',monospace;}
    .shell{max-width:940px;margin:0 auto;padding:2.5rem 1.25rem 5rem;}

    .hdr{display:flex;align-items:center;gap:.85rem;margin-bottom:2.5rem;}
    .hdr-ic{width:42px;height:42px;border-radius:.6rem;background:linear-gradient(135deg,var(--a),var(--a2));display:flex;align-items:center;justify-content:center;flex-shrink:0;}
    .hdr h1{font-size:1.35rem;font-weight:800;letter-spacing:-.02em;}
    .hdr-sub{font-size:.7rem;font-family:'IBM Plex Mono',monospace;color:var(--mu);margin-top:.15rem;}

    .card{background:var(--s1);border:1px solid var(--bdr);border-radius:.85rem;padding:1.75rem;margin-bottom:1.5rem;}
    .card-label{font-size:.63rem;font-weight:700;letter-spacing:.15em;text-transform:uppercase;color:var(--mu);margin-bottom:1.25rem;}

    .warn{background:#130f04;border:1px solid #78350f;color:#fbbf24;border-radius:.5rem;padding:.75rem 1rem;font-size:.82rem;margin-bottom:1.2rem;display:flex;align-items:center;gap:.5rem;}

    .inp-row{display:flex;gap:.6rem;margin-bottom:.5rem;}
    .url-inp{flex:1;background:#05060c;border:1px solid var(--bdr);color:var(--tx);border-radius:.45rem;padding:.68rem 1rem;outline:none;font-family:'IBM Plex Mono',monospace;font-size:.83rem;transition:border-color .15s,box-shadow .15s;}
    .url-inp:focus{border-color:var(--a);box-shadow:0 0 0 3px rgba(79,126,248,.13);}
    .url-inp::placeholder{color:var(--mu);}

    .btn{border:none;cursor:pointer;font-weight:700;border-radius:.45rem;transition:opacity .15s,transform .1s;white-space:nowrap;}
    .btn:hover{opacity:.87;}.btn:active{transform:scale(.97);}.btn:disabled{opacity:.35;cursor:not-allowed;}
    .btn-clone{background:linear-gradient(135deg,var(--a),var(--a2));color:#fff;padding:.68rem 1.35rem;font-size:.84rem;}
    .btn-edit{background:#131e3a;color:#7baeff;border:1px solid #1f3060;font-size:.72rem;padding:.38rem .85rem;border-radius:.4rem;text-decoration:none;display:inline-flex;align-items:center;gap:.3rem;}
    .btn-reclone{background:var(--s2);color:var(--mu);border:1px solid var(--bdr);font-size:.68rem;padding:.32rem .7rem;border-radius:.35rem;}

    /* Progress */
    #prog-section{display:none;margin-bottom:1.25rem;}
    .prog-hdr{display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem;}
    .prog-pct{font-size:.8rem;font-weight:700;color:var(--a);font-family:'IBM Plex Mono',monospace;}
    .prog-msg{font-size:.74rem;color:var(--mu);font-family:'IBM Plex Mono',monospace;margin-top:.3rem;min-height:1.1em;}
    .prog-track{background:var(--bdr);border-radius:9999px;height:5px;overflow:hidden;}
    .prog-fill{height:100%;border-radius:9999px;background:linear-gradient(90deg,var(--a),var(--a2));transition:width .4s ease;}
    .prog-fill.active{animation:pglow 1.5s ease-in-out infinite;}
    @keyframes pglow{0%,100%{box-shadow:0 0 4px rgba(79,126,248,.4);}50%{box-shadow:0 0 12px rgba(79,126,248,.9);}}
    .page-ctr{display:inline-flex;align-items:center;gap:.4rem;background:var(--s2);border:1px solid var(--bdr);border-radius:.35rem;padding:.28rem .65rem;font-size:.72rem;font-family:'IBM Plex Mono',monospace;color:var(--mu);}
    .page-ctr b{color:var(--tx);}

    /* Host badge */
    .host-badge{display:inline-flex;align-items:center;gap:.3rem;background:#0d1a30;border:1px solid #1a3060;border-radius:.35rem;padding:.2rem .6rem;font-size:.68rem;font-family:'IBM Plex Mono',monospace;color:#7baeff;margin-top:.4rem;}

    /* Log */
    .log-box{background:#02030a;border:1px solid var(--bdr);border-radius:.45rem;font-family:'IBM Plex Mono',monospace;font-size:.67rem;line-height:1.75;color:#4ade80;padding:.85rem 1rem;max-height:220px;overflow-y:auto;white-space:pre-wrap;margin-top:.9rem;}
    .log-box::-webkit-scrollbar{width:3px;}.log-box::-webkit-scrollbar-thumb{background:var(--bdr);}

    /* Banner */
    .banner{border-radius:.45rem;padding:.8rem 1rem;font-size:.82rem;font-weight:600;margin-top:.9rem;}
    .b-ok{background:#0a1910;border:1px solid #14532d;color:#86efac;}
    .b-err{background:#190909;border:1px solid #7f1d1d;color:#fca5a5;}

    /* Projects grid */
    .proj-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:1rem;}
    .proj-card{background:var(--s2);border:1px solid var(--bdr);border-radius:.7rem;padding:1.25rem;display:flex;flex-direction:column;gap:.65rem;transition:border-color .2s;}
    .proj-card:hover{border-color:#2a3460;}
    .proj-name{font-family:'IBM Plex Mono',monospace;font-size:.82rem;color:var(--a);font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
    .proj-meta{display:flex;gap:.5rem;flex-wrap:wrap;}
    .proj-tag{background:var(--s1);border:1px solid var(--bdr);border-radius:.3rem;padding:.2rem .55rem;font-size:.67rem;font-family:'IBM Plex Mono',monospace;color:var(--mu);}
    .proj-tag b{color:var(--tx);}
    .proj-actions{display:flex;gap:.5rem;margin-top:auto;flex-wrap:wrap;}

    .hint{font-size:.71rem;color:var(--mu);margin-top:.45rem;line-height:1.55;}
    .empty{text-align:center;padding:2.5rem 1rem;color:var(--mu);font-size:.85rem;}
    .empty svg{margin:0 auto .75rem;display:block;opacity:.25;}
  </style>
</head>
<body>
<div class="shell">

  <!-- Header -->
  <div class="hdr">
    <div class="hdr-ic">
      <svg width="20" height="20" fill="none" stroke="#fff" stroke-width="2.2" viewBox="0 0 24 24">
        <path d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-4 10h2a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2h2"/>
      </svg>
    </div>
    <div>
      <h1>WP Cloner</h1>
      <p class="hdr-sub">Full-site crawler · Subdomain-aware · VvvebJs Editor</p>
    </div>
    <div style="flex:1"></div>
    <?php if (!$vvvebOk): ?>
      <a href="setup.php?action=install" style="background:var(--s2);color:var(--tx);border:1px solid var(--bdr);border-radius:.4rem;padding:.38rem .85rem;font-size:.72rem;font-weight:700;text-decoration:none;">⚙ Run Setup</a>
    <?php else: ?>
      <span class="mono" style="font-size:.67rem;color:var(--g);">● VvvebJs ready</span>
    <?php endif; ?>
  </div>

  <?php if (!$vvvebOk): ?>
  <div class="warn">
    <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0zM12 9v4M12 17h.01"/></svg>
    VvvebJs not installed — <a href="setup.php?action=install" style="text-decoration:underline;margin-left:.25rem;color:inherit;">run setup.php first →</a>
  </div>
  <?php endif; ?>

  <!-- Clone form -->
  <div class="card">
    <p class="card-label">New Clone</p>

    <div id="prog-section">
      <div class="prog-hdr">
        <div class="page-ctr">
          <svg width="10" height="10" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
          Pages: <b id="pdone">0</b> / <b id="ptotal">?</b>
        </div>
        <span class="prog-pct" id="ppct">0%</span>
      </div>
      <div class="prog-track"><div class="prog-fill active" id="pfill" style="width:0%"></div></div>
      <p class="prog-msg" id="pmsg">Initialising …</p>
      <div id="host-badges" style="display:none;margin-top:.4rem;"></div>
    </div>

    <div class="inp-row">
      <input class="url-inp" type="url" id="ui" placeholder="https://workwellengineers.com  or  https://sub.domain.com"/>
      <button class="btn btn-clone" id="cb">Clone Entire Site</button>
    </div>
    <p class="hint">
      Follows redirects · Detects canonical host &amp; www/non-www variants · Crawls up to <?= MAX_PAGES ?> pages ·
      Downloads all assets · Saves to <span class="mono">vvvebjs/projects/</span>
    </p>

    <div id="lw" style="display:none;"><div id="lb" class="log-box"></div></div>
    <div id="bn" style="display:none;" class="banner"></div>
  </div>

  <!-- All Projects -->
  <div class="card">
    <p class="card-label">
      All Projects
      <span class="mono" style="font-weight:400;letter-spacing:0;text-transform:none;margin-left:.5rem;font-size:.7rem;color:var(--mu);"><?= count($projects) ?> site<?= count($projects) !== 1 ? 's' : '' ?></span>
    </p>
    <?php if (empty($projects)): ?>
    <div class="empty">
      <svg width="36" height="36" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><path d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"/></svg>
      No projects yet — clone a site above.
    </div>
    <?php else: ?>
    <div class="proj-grid">
      <?php foreach ($projects as $p): ?>
      <div class="proj-card">
        <div class="proj-name" title="<?= htmlspecialchars($p['display']) ?>"><?= htmlspecialchars($p['display']) ?></div>
        <div class="proj-meta">
          <span class="proj-tag">📄 <b><?= $p['pages'] ?></b> page<?= $p['pages'] !== 1 ? 's' : '' ?></span>
          <span class="proj-tag">💾 <b><?= $p['size'] ?></b> MB</span>
          <span class="proj-tag" style="font-size:.62rem;">🕐 <?= $p['modified'] ?></span>
        </div>
        <div class="proj-actions">
          <?php if ($vvvebOk && $p['has_index']): ?>
            <a href="editor.php?project=<?= urlencode($p['name']) ?>" class="btn btn-edit">
              <svg width="11" height="11" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
              Open Editor
            </a>
          <?php else: ?>
            <span style="font-size:.7rem;color:var(--mu);"><?= $p['has_index'] ? 'Install VvvebJs' : 'No index.html' ?></span>
          <?php endif; ?>
          <button class="btn btn-reclone"
                  onclick="startClone('https://<?= htmlspecialchars(str_replace('_','.',$p['name'])) ?>')"
                  title="Re-clone">↺ Re-clone</button>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

</div>

<script>
const cb=document.getElementById('cb'), ui=document.getElementById('ui'),
      progSec=document.getElementById('prog-section'),
      pfill=document.getElementById('pfill'), ppct=document.getElementById('ppct'),
      pmsg=document.getElementById('pmsg'), pdone=document.getElementById('pdone'),
      ptotal=document.getElementById('ptotal'), hostBadges=document.getElementById('host-badges'),
      lw=document.getElementById('lw'), lb=document.getElementById('lb'),
      bn=document.getElementById('bn');

let activeES = null;

function startClone(url) { ui.value = url; cb.click(); }

cb.addEventListener('click', () => {
  const url = ui.value.trim();
  if (!url) { alert('Please enter a URL.'); return; }
  if (activeES) { activeES.close(); activeES = null; }

  cb.disabled = true; cb.textContent = 'Cloning …';
  lb.textContent = ''; lw.style.display = 'block';
  progSec.style.display = 'block'; bn.style.display = 'none';
  pfill.style.width = '2%'; pfill.classList.add('active');
  ppct.textContent = '2%'; pmsg.textContent = 'Connecting …';
  pdone.textContent = '0'; ptotal.textContent = '?';
  hostBadges.style.display = 'none'; hostBadges.innerHTML = '';

  const sse = new EventSource('cloner.php?action=stream&url=' + encodeURIComponent(url));
  activeES = sse;

  sse.onmessage = (e) => {
    let data;
    try { data = JSON.parse(e.data); } catch(_) { logLine(e.data); return; }

    if (data.type === 'progress') {
      pfill.style.width = (data.pct||0) + '%';
      ppct.textContent  = (data.pct||0) + '%';
      pmsg.textContent  = data.msg || '';
      if (data.page)  pdone.textContent  = data.page;
      if (data.total) ptotal.textContent = data.total;
      logLine(data.msg);
    }

    if (data.type === 'done') {
      pfill.style.width = '100%'; ppct.textContent = '100%';
      pfill.classList.remove('active');
      pdone.textContent = data.pages || '?';
      ptotal.textContent = data.pages || '?';
      pmsg.textContent = `✓ ${data.pages} pages · ${data.size_mb} MB`;

      // Show detected hosts
      if (data.hosts && data.hosts.length) {
        hostBadges.style.display = 'flex';
        hostBadges.style.gap = '.4rem';
        hostBadges.style.flexWrap = 'wrap';
        data.hosts.forEach(h => {
          const b = document.createElement('span');
          b.className = 'host-badge';
          b.textContent = '🌐 ' + h;
          hostBadges.appendChild(b);
        });
      }

      if (data.success) {
        logLine(`\n✓ Done! ${data.pages} pages · ${data.size_mb} MB`);
        showBn(true, `✓ ${data.message} &nbsp;<a href="editor.php?project=${encodeURIComponent(data.project)}" style="text-decoration:underline;">Open in Editor →</a>`);
        setTimeout(() => location.reload(), 2800);
      } else {
        showBn(false, '✗ ' + (data.message || 'Clone failed.'));
      }
      sse.close(); activeES = null;
      cb.disabled = false; cb.textContent = 'Clone Entire Site';
    }

    if (data.type === 'error') {
      pfill.classList.remove('active');
      pmsg.textContent = '✗ ' + data.message;
      showBn(false, '✗ ' + data.message);
      sse.close(); activeES = null;
      cb.disabled = false; cb.textContent = 'Clone Entire Site';
    }
  };

  sse.onerror = () => {
    if (sse.readyState === EventSource.CLOSED) return;
    pfill.classList.remove('active');
    pmsg.textContent = '✗ Connection lost';
    showBn(false, 'Connection lost. Check server error log.');
    sse.close(); activeES = null;
    cb.disabled = false; cb.textContent = 'Clone Entire Site';
  };
});

function logLine(msg) { lb.textContent += (msg||'') + '\n'; lb.scrollTop = lb.scrollHeight; }
function showBn(ok, html) {
  bn.style.display = 'block';
  bn.className = 'banner ' + (ok ? 'b-ok' : 'b-err');
  bn.innerHTML = html;
}
</script>
</body>
</html>
