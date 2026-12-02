<?php
/**
 * MCP endpoint for AI agents (Streamable HTTP transport, stateless, JSON responses).
 *
 * Connect an MCP client to:   https://example.com/path/mcp.php?key=YOUR_BOT_API_KEY
 * or to https://example.com/path/mcp.php sending the header
 *   "Authorization: Bearer YOUR_BOT_API_KEY"   (or "X-API-Key: YOUR_BOT_API_KEY").
 *
 * Tools:
 *   add_asset(project, asset_name, content)                     – create a NEW asset (fails if it exists)
 *   replace_asset(project, asset_name, content, user_approved)  – overwrite an EXISTING asset (fails if missing)
 *   list_assets(project)                                        – read-only helper
 *
 * Projects are folders created directly inside this script's folder.
 * Install this script in a DEDICATED folder (e.g. /ai-uploads/) — see README.md.
 */

// ============================== CONFIGURATION ==============================

// Long random secret, e.g. generated with:  php -r 'echo bin2hex(random_bytes(32)), "\n";'
const BOT_API_KEY = 'CHANGE_ME_BOT_KEY';

// Name this server reports to agents, so that several installations can be told apart.
const SERVER_NAME = 'my-site-uploader';
// Free text shown to the agent describing this target (e.g. the public URL of the folder).
const SERVER_DESCRIPTION = 'Uploads static assets to my site (https://example.com/ai-uploads/).';

// Maximum decoded size of a single asset, in bytes.
const MAX_ASSET_BYTES = 5 * 1024 * 1024;

// ===========================================================================

const SERVER_VERSION = '1.0.0';
const SUPPORTED_PROTOCOLS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
const ALLOWED_EXTENSIONS = ['html', 'js', 'css', 'svg', 'jpg', 'png', 'webp', 'gif', 'ico'];
// Binary types: sent as base64 and checked to really be an image of that type.
const BINARY_TYPES = ['jpg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'webp' => IMAGETYPE_WEBP, 'gif' => IMAGETYPE_GIF, 'ico' => IMAGETYPE_ICO];
const PROJECT_RE = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D';
// Exactly one dot, lowercase allowed extension, base name of letters/digits/_/-, starting
// with a letter or digit. This rules out "x.php", "x.php.jpg", ".htaccess", "../x", "a/b", etc.
const ASSET_RE = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}\.(html|js|css|svg|jpg|png|webp|gif|ico)$/D';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// ------------------------------ helpers -----------------------------------

function send_json($data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function rpc_error($id, int $code, string $message, int $http = 200): void
{
    send_json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], $http);
}

/** Exception whose message is reported to the agent as a tool error (isError: true). */
class ToolError extends Exception {}

function base_dir(): string
{
    $base = realpath(__DIR__);
    if ($base === false) {
        throw new ToolError('Server misconfiguration: base directory not found.');
    }
    return $base;
}

function validate_project($project): string
{
    if (!is_string($project) || !preg_match(PROJECT_RE, $project)) {
        throw new ToolError('Invalid project name: use 1-64 characters among letters, digits, "_" and "-", starting with a letter or digit. No paths, dots, slashes or spaces.');
    }
    return $project;
}

function validate_asset_name($name): string
{
    if (!is_string($name) || !preg_match(ASSET_RE, $name)) {
        throw new ToolError('Invalid asset name: it must look like "name.ext", where name uses letters, digits, "_" or "-" '
            . '(max 100 chars, starting with a letter or digit) and ext is one of: '
            . implode(', ', ALLOWED_EXTENSIONS) . ' (lowercase). Exactly one dot, no path separators.');
    }
    // Defence in depth, independent of the regex above.
    $ext = pathinfo($name, PATHINFO_EXTENSION);
    if (!in_array($ext, ALLOWED_EXTENSIONS, true)
        || substr_count($name, '.') !== 1
        || $name[0] === '.'
        || strpbrk($name, "/\\\0:") !== false
        || preg_match('/\.(php\d?|phtml|phar|pht|shtml|cgi|pl|py|htaccess|htpasswd|ini|user\.ini)$/i', $name)) {
        throw new ToolError('File type not allowed.');
    }
    return $name;
}

/**
 * Checks that an existing directory is a genuine project folder: a real directory (not a symlink)
 * directly inside the base dir, containing only regular files with allowed names.
 * This prevents the endpoint from writing into unrelated folders that happen to sit next to it.
 */
function assert_clean_project_dir(string $dir): void
{
    if (is_link($dir) || !is_dir($dir)) {
        throw new ToolError('Project path exists but is not a regular project folder.');
    }
    $real = realpath($dir);
    if ($real === false || dirname($real) !== base_dir()) {
        throw new ToolError('Project folder is outside the allowed location.');
    }
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_link($p) || !is_file($p) || !preg_match(ASSET_RE, $entry)) {
            throw new ToolError('This folder contains files that were not created by this tool, so it is not treated as a project. Choose another project name.');
        }
    }
}

/**
 * SVG files are XML and could carry JavaScript that runs on your domain when opened directly.
 * Accept only well-formed SVG documents without scripts, event handlers, javascript: URLs or DTDs.
 */
function validate_svg(string $svg): void
{
    $bad = [
        '/<!DOCTYPE|<!ENTITY/i'                  => 'DOCTYPE/ENTITY declarations are not allowed in SVG.',
        '/<\s*script\b/i'                         => '<script> is not allowed in SVG.',
        '/\son[a-z]+\s*=/i'                       => 'Event-handler attributes (onload, onclick, ...) are not allowed in SVG.',
        '/(java|vb)script\s*:|data\s*:\s*text\/html/i' => 'javascript: and data:text/html URLs are not allowed in SVG.',
        '/<\s*foreignObject\b/i'                  => '<foreignObject> is not allowed in SVG.',
    ];
    foreach ($bad as $re => $msg) {
        if (preg_match($re, $svg)) {
            throw new ToolError($msg);
        }
    }
    if (!svg_root_is_valid($svg)) {
        throw new ToolError('Content is not a well-formed SVG document (root element must be <svg>).');
    }
}

/** Checks that the document is well-formed XML whose root is <svg>, using whatever XML support PHP has. */
function svg_root_is_valid(string $svg): bool
{
    if (class_exists('DOMDocument')) {
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $ok = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $ok && $doc->documentElement && $doc->documentElement->localName === 'svg';
    }
    if (function_exists('xml_parser_create')) {
        $root = null;
        $parser = xml_parser_create('UTF-8');
        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
        xml_set_element_handler($parser, function ($p, $name) use (&$root) {
            if ($root === null) {
                $root = $name;
            }
        }, function () {});
        $ok = xml_parse($parser, $svg, true) === 1;
        return $ok && ($root === 'svg' || substr((string) $root, -4) === ':svg');
    }
    // No XML extension available: structural check only (security checks above still apply).
    $body = preg_replace('/^(?:\xEF\xBB\xBF)?\s*(<\?xml\s[^?]*\?>)?\s*(<!--.*?-->\s*)*/s', '', $svg, 1);
    return (bool) preg_match('/^<svg[\s>\/]/', $body) && (bool) preg_match('/(<\/svg>|\/>)\s*$/', $body);
}

/** Decodes and validates the content for the given asset; returns the raw bytes to write. */
function prepare_content(string $assetName, $content): string
{
    if (!is_string($content)) {
        throw new ToolError('"content" must be a string.');
    }
    $ext = strtolower(pathinfo($assetName, PATHINFO_EXTENSION));

    if (isset(BINARY_TYPES[$ext])) {
        // Allow an optional data-URL prefix, then require strict base64.
        $b64 = preg_replace('#^data:image/[a-z0-9.+-]+;base64,#i', '', $content);
        $b64 = preg_replace('/\s+/', '', $b64);
        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            throw new ToolError('For .' . implode(', .', array_keys(BINARY_TYPES)) . ' assets, "content" must be the file encoded in base64.');
        }
        if (strlen($bytes) > MAX_ASSET_BYTES) {
            throw new ToolError('Asset too large (max ' . MAX_ASSET_BYTES . ' bytes).');
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[2] !== BINARY_TYPES[$ext]) {
            throw new ToolError('The decoded content is not a valid ' . strtoupper($ext) . ' image.');
        }
        return $bytes;
    }

    // Text assets: html, js, css, svg.
    if (strlen($content) > MAX_ASSET_BYTES) {
        throw new ToolError('Asset too large (max ' . MAX_ASSET_BYTES . ' bytes).');
    }
    if (!preg_match('//u', $content)) {
        throw new ToolError('Text content must be valid UTF-8.');
    }
    $check = $content;
    if ($ext === 'svg') {
        validate_svg($content);
        // An SVG may start with an XML declaration; ignore it for the "<?" check below.
        $check = preg_replace('/^(?:\xEF\xBB\xBF)?\s*<\?xml\s[^?]*\?>/', '', $content, 1);
    }
    // Some hosts run .html (or other files) through PHP: refuse anything that looks like PHP code.
    if (strpos($check, '<?') !== false) {
        throw new ToolError('Text content must not contain "<?" (PHP/XML processing tags are not allowed). '
            . 'Use &lt;? in HTML, or split the string in JavaScript.');
    }
    return $content;
}

/** Returns [projectDir, assetPath] after validating names; does not create anything. */
function resolve_paths($project, $assetName): array
{
    $project = validate_project($project);
    $assetName = validate_asset_name($assetName);
    $dir = base_dir() . DIRECTORY_SEPARATOR . $project;
    return [$dir, $dir . DIRECTORY_SEPARATOR . $assetName];
}

// ------------------------------ tools --------------------------------------

function tool_add_asset(array $args): string
{
    [$dir, $path] = resolve_paths($args['project'] ?? null, $args['asset_name'] ?? null);
    $bytes = prepare_content($args['asset_name'], $args['content'] ?? null);

    if (file_exists($dir) || is_link($dir)) {
        assert_clean_project_dir($dir);
    } else {
        if (!@mkdir($dir, 0755) && !is_dir($dir)) {
            throw new ToolError('Could not create the project folder.');
        }
        assert_clean_project_dir($dir);
    }

    if (file_exists($path) || is_link($path)) {
        throw new ToolError("Asset \"{$args['asset_name']}\" already exists in project \"{$args['project']}\". "
            . 'add_asset never overwrites. If you really need to overwrite it, ask the user for explicit approval and use replace_asset.');
    }

    // 'x' = create exclusively: fails if the file appeared in the meantime (no race overwrite).
    $fh = @fopen($path, 'xb');
    if ($fh === false) {
        throw new ToolError('Could not create the asset (it may already exist).');
    }
    $ok = fwrite($fh, $bytes) === strlen($bytes);
    fclose($fh);
    if (!$ok) {
        @unlink($path);
        throw new ToolError('Failed to write the asset.');
    }
    @chmod($path, 0644);

    return sprintf('[%s] Created %s/%s (%d bytes).', SERVER_NAME, $args['project'], $args['asset_name'], strlen($bytes));
}

function tool_replace_asset(array $args): string
{
    if (($args['user_approved'] ?? null) !== true) {
        throw new ToolError('Replacing an asset destroys its previous content. You must first ask the user and obtain their '
            . 'explicit approval to overwrite this specific asset, then call replace_asset again with "user_approved": true.');
    }
    [$dir, $path] = resolve_paths($args['project'] ?? null, $args['asset_name'] ?? null);
    $bytes = prepare_content($args['asset_name'], $args['content'] ?? null);

    if (!file_exists($dir) && !is_link($dir)) {
        throw new ToolError("Project \"{$args['project']}\" does not exist. Use add_asset to create new assets.");
    }
    assert_clean_project_dir($dir);

    if (is_link($path) || !is_file($path)) {
        throw new ToolError("Asset \"{$args['asset_name']}\" does not exist in project \"{$args['project']}\". "
            . 'replace_asset only overwrites existing assets; use add_asset to create it.');
    }

    // 'c' = open for writing without creating or truncating; then lock, truncate and write.
    $fh = @fopen($path, 'cb');
    if ($fh === false || !flock($fh, LOCK_EX)) {
        throw new ToolError('Could not open the asset for writing.');
    }
    ftruncate($fh, 0);
    $ok = fwrite($fh, $bytes) === strlen($bytes);
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    if (!$ok) {
        throw new ToolError('Failed to write the asset; it may be corrupted.');
    }

    return sprintf('[%s] Replaced %s/%s (%d bytes).', SERVER_NAME, $args['project'], $args['asset_name'], strlen($bytes));
}

function tool_list_assets(array $args): string
{
    $project = validate_project($args['project'] ?? null);
    $dir = base_dir() . DIRECTORY_SEPARATOR . $project;
    if (!file_exists($dir) && !is_link($dir)) {
        return sprintf('[%s] Project "%s" does not exist yet (add_asset will create it).', SERVER_NAME, $project);
    }
    assert_clean_project_dir($dir);
    $lines = [];
    foreach (scandir($dir) as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $lines[] = sprintf('- %s (%d bytes)', $entry, filesize($dir . DIRECTORY_SEPARATOR . $entry));
        }
    }
    return sprintf("[%s] Project \"%s\": %d asset(s)\n%s", SERVER_NAME, $project, count($lines), implode("\n", $lines));
}

function tool_definitions(): array
{
    $common = [
        'project' => [
            'type' => 'string',
            'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$',
            'description' => 'Project name: letters, digits, "_" and "-" only, starting with a letter or digit (no paths). Becomes a folder on the site.',
        ],
        'asset_name' => [
            'type' => 'string',
            'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]{0,99}\.(html|js|css|svg|jpg|png|webp|gif|ico)$',
            'description' => 'File name with one extension among .html, .js, .css, .svg, .jpg, .png, .webp, .gif, .ico. No path separators.',
        ],
        'content' => [
            'type' => 'string',
            'description' => 'File content. UTF-8 text for .html/.js/.css/.svg (SVG without scripts or event handlers); base64-encoded bytes for .jpg/.png/.webp/.gif/.ico.',
        ],
    ];

    return [
        [
            'name' => 'add_asset',
            'title' => 'Add a new asset',
            'description' => 'Create a NEW asset file inside a project folder on ' . SERVER_NAME . ' (the project is created if needed). '
                . 'Fails if the asset already exists: it never overwrites. Allowed types: .html, .js, .css, .svg (text), .jpg, .png, .webp, .gif, .ico (base64).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => $common,
                'required' => ['project', 'asset_name', 'content'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
        ],
        [
            'name' => 'replace_asset',
            'title' => 'Replace an existing asset (destructive)',
            'description' => 'DESTRUCTIVE: overwrite an EXISTING asset on ' . SERVER_NAME . '; the previous content is lost permanently. '
                . 'Before calling this tool you MUST ask the user and get explicit approval to overwrite this specific asset, '
                . 'then set user_approved to true. Fails if the asset does not exist (use add_asset for new assets).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => $common + [
                    'user_approved' => [
                        'type' => 'boolean',
                        'description' => 'Set to true ONLY if the user explicitly approved overwriting this asset in this conversation.',
                    ],
                ],
                'required' => ['project', 'asset_name', 'content', 'user_approved'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
        ],
        [
            'name' => 'list_assets',
            'title' => 'List assets of a project',
            'description' => 'Read-only: list the assets in a project on ' . SERVER_NAME . ', to check whether a file already exists.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['project' => $common['project']],
                'required' => ['project'],
                'additionalProperties' => false,
            ],
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ],
    ];
}

// ------------------------------ request handling ---------------------------

// Refuse to run with the placeholder key.
if (BOT_API_KEY === 'CHANGE_ME_BOT_KEY' || strlen(BOT_API_KEY) < 32) {
    send_json(['error' => 'Server not configured: set BOT_API_KEY (at least 32 characters) in mcp.php.'], 500);
}

// Authentication: API key passed in any of
//   - the URL:     ?key=...
//   - a header:    Authorization: Bearer ...
//   - a header:    X-API-Key: ...
function provided_api_keys(): array
{
    $keys = [];
    if (isset($_GET['key']) && is_string($_GET['key'])) {
        $keys[] = $_GET['key'];
    }
    // Apache with PHP-FPM/CGI often hides Authorization; the .htaccess passes it on, and it may
    // then appear under REDIRECT_HTTP_AUTHORIZATION.
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($auth === '' && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $auth = (string) $value;
            }
        }
    }
    if (is_string($auth) && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $auth, $m)) {
        $keys[] = $m[1];
    }
    if (isset($_SERVER['HTTP_X_API_KEY']) && is_string($_SERVER['HTTP_X_API_KEY'])) {
        $keys[] = trim($_SERVER['HTTP_X_API_KEY']);
    }
    return $keys;
}

$authorized = false;
foreach (provided_api_keys() as $candidate) {
    if (hash_equals(BOT_API_KEY, $candidate)) {
        $authorized = true;
    }
}
if (!$authorized) {
    usleep(random_int(200000, 400000)); // slow down brute force a little
    send_json(['error' => 'Unauthorized'], 401);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'POST') {
    // This server does not offer an SSE stream (GET) nor sessions (DELETE).
    header('Allow: POST');
    send_json(['error' => 'Method not allowed. Use POST with JSON-RPC.'], 405);
}

// Read body with a hard cap (base64 inflates by ~4/3, plus JSON overhead).
$maxBody = (int) (MAX_ASSET_BYTES * 1.4) + 65536;
$raw = file_get_contents('php://input', false, null, 0, $maxBody + 1);
if ($raw === false || strlen($raw) > $maxBody) {
    rpc_error(null, -32600, 'Request too large.', 413);
}

$msg = json_decode($raw, true);
if (!is_array($msg)) {
    rpc_error(null, -32700, 'Parse error: invalid JSON.', 400);
}
if (isset($msg[0])) {
    rpc_error(null, -32600, 'Batch requests are not supported.', 400);
}

$id = $msg['id'] ?? null;
$rpcMethod = $msg['method'] ?? null;
$params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

if (($msg['jsonrpc'] ?? null) !== '2.0' || !is_string($rpcMethod)) {
    // Could be a JSON-RPC response from the client (we never send requests); just acknowledge.
    if (array_key_exists('result', $msg) || array_key_exists('error', $msg)) {
        http_response_code(202);
        exit;
    }
    rpc_error($id, -32600, 'Invalid JSON-RPC request.', 400);
}

// Notifications (no id) get 202 Accepted with no body.
if (!array_key_exists('id', $msg)) {
    http_response_code(202);
    exit;
}

switch ($rpcMethod) {
    case 'initialize':
        $requested = $params['protocolVersion'] ?? '';
        $version = in_array($requested, SUPPORTED_PROTOCOLS, true) ? $requested : SUPPORTED_PROTOCOLS[0];
        send_json(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => SERVER_NAME, 'title' => SERVER_NAME, 'version' => SERVER_VERSION],
            'instructions' => 'You are connected to "' . SERVER_NAME . '". ' . SERVER_DESCRIPTION
                . ' Use add_asset to create new files. Never overwrite files unless the user explicitly approves it; '
                . 'only then use replace_asset with user_approved=true. Allowed types: .html, .js, .css, .svg, .jpg, .png, .webp, .gif, .ico.',
        ]]);
        break;

    case 'ping':
        send_json(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
        break;

    case 'tools/list':
        send_json(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => tool_definitions()]]);
        break;

    case 'tools/call':
        $name = $params['name'] ?? null;
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $handlers = ['add_asset' => 'tool_add_asset', 'replace_asset' => 'tool_replace_asset', 'list_assets' => 'tool_list_assets'];
        if (!is_string($name) || !isset($handlers[$name])) {
            rpc_error($id, -32602, 'Unknown tool: ' . (is_string($name) ? $name : '(none)'));
        }
        try {
            $text = $handlers[$name]($args);
            $result = ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false];
        } catch (ToolError $e) {
            $result = ['content' => [['type' => 'text', 'text' => '[' . SERVER_NAME . '] Error: ' . $e->getMessage()]], 'isError' => true];
        } catch (Throwable $e) {
            error_log('mcp.php: ' . $e);
            $result = ['content' => [['type' => 'text', 'text' => '[' . SERVER_NAME . '] Error: internal server error.']], 'isError' => true];
        }
        send_json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
        break;

    default:
        rpc_error($id, -32601, 'Method not found: ' . $rpcMethod);
}
