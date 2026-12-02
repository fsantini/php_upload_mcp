<?php
/**
 * Human management page for the projects created by mcp.php.
 * Login: admin API key + Cloudflare Turnstile. After login: list projects, delete projects.
 * Must live in the same folder as mcp.php.
 */

// ============================== CONFIGURATION ==============================

// Must be DIFFERENT from BOT_API_KEY in mcp.php. Generate with:
//   php -r 'echo bin2hex(random_bytes(32)), "\n";'
const ADMIN_API_KEY = 'CHANGE_ME_ADMIN_KEY';

// Cloudflare Turnstile keys (https://dash.cloudflare.com/ -> Turnstile -> Add site).
const TURNSTILE_SITE_KEY = 'CHANGE_ME_SITE_KEY';
const TURNSTILE_SECRET_KEY = 'CHANGE_ME_SECRET_KEY';

// Log out automatically after this many seconds of inactivity.
const SESSION_IDLE_TIMEOUT = 1800;

// ===========================================================================

const PROJECT_RE = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D';
const ASSET_RE = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}\.(html|js|css|svg|jpg|png|webp|gif|ico)$/D';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; script-src https://challenges.cloudflare.com; "
    . "frame-src https://challenges.cloudflare.com; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");

if (ADMIN_API_KEY === 'CHANGE_ME_ADMIN_KEY' || strlen(ADMIN_API_KEY) < 32
    || TURNSTILE_SITE_KEY === 'CHANGE_ME_SITE_KEY' || TURNSTILE_SECRET_KEY === 'CHANGE_ME_SECRET_KEY') {
    http_response_code(500);
    exit('Server not configured: set ADMIN_API_KEY (at least 32 characters) and the Turnstile keys in admin.php.');
}

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('upl_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
ini_set('session.use_strict_mode', '1');
session_start();

// ------------------------------ helpers -----------------------------------

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): bool
{
    $t = $_POST['csrf'] ?? '';
    return is_string($t) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
}

function is_logged_in(): bool
{
    if (empty($_SESSION['admin']) || empty($_SESSION['last_seen'])) {
        return false;
    }
    if (time() - $_SESSION['last_seen'] > SESSION_IDLE_TIMEOUT) {
        $_SESSION = [];
        return false;
    }
    $_SESSION['last_seen'] = time();
    return true;
}

function verify_turnstile(string $token): bool
{
    if ($token === '' || strlen($token) > 2048) {
        return false;
    }
    $post = http_build_query([
        'secret' => TURNSTILE_SECRET_KEY,
        'response' => $token,
        'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
    ]);
    $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $resp = curl_exec($ch);
    } else {
        $resp = @file_get_contents($url, false, stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $post,
            'timeout' => 10,
        ]]));
    }
    $data = is_string($resp) ? json_decode($resp, true) : null;
    return is_array($data) && ($data['success'] ?? false) === true;
}

/**
 * Returns the list of assets if $dir is a genuine project folder (real directory directly in this
 * script's folder, containing only regular files with allowed names), or null otherwise.
 */
function project_assets(string $name): ?array
{
    if (!preg_match(PROJECT_RE, $name)) {
        return null;
    }
    $base = realpath(__DIR__);
    $dir = $base . DIRECTORY_SEPARATOR . $name;
    if (is_link($dir) || !is_dir($dir) || realpath($dir) === false || dirname(realpath($dir)) !== $base) {
        return null;
    }
    $assets = [];
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_link($p) || !is_file($p) || !preg_match(ASSET_RE, $entry)) {
            return null; // contains something we did not create: not a project, never touch it
        }
        $assets[] = ['name' => $entry, 'size' => filesize($p), 'mtime' => filemtime($p)];
    }
    usort($assets, function ($a, $b) { return strcmp($a['name'], $b['name']); });
    return $assets;
}

function list_projects(): array
{
    $projects = [];
    foreach (scandir(__DIR__) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $assets = project_assets($entry);
        if ($assets !== null) {
            $mtime = filemtime(__DIR__ . DIRECTORY_SEPARATOR . $entry);
            foreach ($assets as $a) {
                $mtime = max($mtime, $a['mtime']);
            }
            $projects[] = ['name' => $entry, 'assets' => $assets, 'mtime' => $mtime,
                'size' => array_sum(array_column($assets, 'size'))];
        }
    }
    usort($projects, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
    return $projects;
}

function delete_project(string $name): bool
{
    $assets = project_assets($name); // re-validates everything at deletion time
    if ($assets === null) {
        return false;
    }
    $dir = realpath(__DIR__) . DIRECTORY_SEPARATOR . $name;
    foreach ($assets as $a) {
        if (!@unlink($dir . DIRECTORY_SEPARATOR . $a['name'])) {
            return false;
        }
    }
    return @rmdir($dir);
}

function human_size(int $b): string
{
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return round($b / 1024, 1) . ' KB';
    return round($b / 1048576, 1) . ' MB';
}

// ------------------------------ actions -----------------------------------

$error = '';
$notice = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
$action = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($action === 'login') {
        if (!check_csrf()) {
            $error = 'Session expired, please try again.';
        } elseif (!verify_turnstile((string) ($_POST['cf-turnstile-response'] ?? ''))) {
            $error = 'Captcha verification failed.';
        } elseif (!hash_equals(ADMIN_API_KEY, (string) ($_POST['api_key'] ?? ''))) {
            usleep(random_int(500000, 1000000));
            $error = 'Invalid API key.';
        } else {
            session_regenerate_id(true);
            $_SESSION = ['admin' => true, 'last_seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'), true, 303);
            exit;
        }
    } elseif ($action === 'logout' && check_csrf()) {
        $_SESSION = [];
        session_destroy();
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'), true, 303);
        exit;
    } elseif ($action === 'delete') {
        if (!is_logged_in() || !check_csrf()) {
            $error = 'Not authorised or session expired.';
        } else {
            $p = (string) ($_POST['project'] ?? '');
            $_SESSION['flash'] = delete_project($p)
                ? 'Project "' . $p . '" deleted.'
                : 'Could not delete project "' . $p . '" (not found, or it contains unexpected files).';
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'), true, 303);
            exit;
        }
    }
}

$loggedIn = is_logged_in();
$csrf = csrf_token();
$projects = $loggedIn ? list_projects() : [];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Project manager</title>
<?php if (!$loggedIn): ?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php endif; ?>
<style>
  :root { color-scheme: light dark; --fg:#1d1d1f; --bg:#f6f6f4; --card:#fff; --muted:#6b6b6b; --line:#e2e2de; --danger:#b42318; --accent:#2b5cd9; }
  @media (prefers-color-scheme: dark) { :root { --fg:#ececec; --bg:#141414; --card:#1e1e1e; --muted:#9a9a9a; --line:#333; --danger:#ff6b5e; --accent:#7aa2ff; } }
  * { box-sizing: border-box; }
  body { margin:0; font:15px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--fg); background:var(--bg); }
  main { max-width: 860px; margin: 48px auto; padding: 0 20px; }
  h1 { font-size: 22px; margin: 0 0 24px; }
  .card { background:var(--card); border:1px solid var(--line); border-radius:10px; padding:24px; }
  .login { max-width: 400px; margin: 0 auto; }
  label { display:block; font-weight:600; margin-bottom:6px; }
  input[type=password] { width:100%; padding:10px 12px; border:1px solid var(--line); border-radius:6px; font:inherit; background:var(--bg); color:var(--fg); margin-bottom:16px; }
  button { font:inherit; padding:8px 16px; border-radius:6px; border:1px solid var(--line); background:var(--card); color:var(--fg); cursor:pointer; }
  button.primary { background:var(--accent); border-color:var(--accent); color:#fff; width:100%; margin-top:16px; }
  button.danger { color:var(--danger); border-color:var(--danger); }
  button.danger:hover { background:var(--danger); color:#fff; }
  .msg { padding:10px 14px; border-radius:6px; margin-bottom:16px; border:1px solid var(--line); }
  .msg.err { border-color:var(--danger); color:var(--danger); }
  .top { display:flex; justify-content:space-between; align-items:center; margin-bottom:24px; }
  .top h1 { margin:0; }
  table { width:100%; border-collapse:collapse; }
  th, td { text-align:left; padding:12px 8px; border-bottom:1px solid var(--line); vertical-align:top; }
  th { font-size:13px; color:var(--muted); font-weight:600; }
  td.num { font-variant-numeric: tabular-nums; white-space:nowrap; }
  details summary { cursor:pointer; font-weight:600; }
  details ul { margin:8px 0 0; padding-left:18px; color:var(--muted); font-size:14px; }
  details a { color:var(--accent); }
  details.confirm summary { list-style:none; display:inline-block; padding:6px 14px; border:1px solid var(--danger); border-radius:6px; color:var(--danger); font-weight:400; }
  details.confirm summary::-webkit-details-marker { display:none; }
  details.confirm[open] summary { opacity:.6; }
  details.confirm p { margin:10px 0; font-size:14px; max-width:220px; margin-left:auto; text-align:right; }
  .empty { color:var(--muted); text-align:center; padding:32px 0; }
</style>
</head>
<body>
<main>
<?php if (!$loggedIn): ?>
  <div class="card login">
    <h1>Project manager</h1>
    <?php if ($error): ?><div class="msg err"><?= h($error) ?></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <input type="hidden" name="action" value="login">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <label for="api_key">Admin API key</label>
      <input type="password" id="api_key" name="api_key" required autofocus>
      <div class="cf-turnstile" data-sitekey="<?= h(TURNSTILE_SITE_KEY) ?>"></div>
      <button class="primary" type="submit">Sign in</button>
    </form>
  </div>
<?php else: ?>
  <div class="top">
    <h1>Projects <span style="color:var(--muted);font-weight:400">(<?= count($projects) ?>)</span></h1>
    <form method="post">
      <input type="hidden" name="action" value="logout">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <button type="submit">Log out</button>
    </form>
  </div>
  <?php if ($notice): ?><div class="msg"><?= h($notice) ?></div><?php endif; ?>
  <?php if ($error): ?><div class="msg err"><?= h($error) ?></div><?php endif; ?>
  <div class="card">
    <?php if (!$projects): ?>
      <div class="empty">No projects yet.</div>
    <?php else: ?>
    <table>
      <thead><tr><th>Project</th><th>Size</th><th>Last change</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($projects as $p): ?>
        <tr>
          <td>
            <details>
              <summary><?= h($p['name']) ?> <span style="color:var(--muted);font-weight:400">· <?= count($p['assets']) ?> asset(s)</span></summary>
              <ul>
                <?php foreach ($p['assets'] as $a): ?>
                  <li><a href="<?= h(rawurlencode($p['name']) . '/' . rawurlencode($a['name'])) ?>" target="_blank" rel="noopener"><?= h($a['name']) ?></a> — <?= h(human_size($a['size'])) ?></li>
                <?php endforeach; ?>
              </ul>
            </details>
          </td>
          <td class="num"><?= h(human_size($p['size'])) ?></td>
          <td class="num"><?= h(date('Y-m-d H:i', $p['mtime'])) ?></td>
          <td style="text-align:right">
            <details class="confirm">
              <summary>Delete…</summary>
              <form method="post">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="project" value="<?= h($p['name']) ?>">
                <p>Delete <strong><?= h($p['name']) ?></strong> and all its assets? This cannot be undone.</p>
                <button class="danger" type="submit">Yes, delete</button>
              </form>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
<?php endif; ?>
</main>
</body>
</html>
