# PHP MCP upload endpoint

| File | Who uses it | Auth |
|---|---|---|
| `mcp.php` | AI agents (MCP, Streamable HTTP) | `?key=BOT_API_KEY`, or header `Authorization: Bearer BOT_API_KEY` / `X-API-Key` |
| `admin.php` | You (browser) | `ADMIN_API_KEY` + Cloudflare Turnstile |

## Install

1. Create a **dedicated** folder on your site, e.g. `/ai-uploads/`, and put both files in it.
   Projects are created as subfolders of this folder, so do not put it in a folder that holds other parts of your site.
2. Edit the configuration block at the top of each file:
   - `mcp.php`: `BOT_API_KEY`, `SERVER_NAME`, `SERVER_DESCRIPTION`
   - `admin.php`: `ADMIN_API_KEY` (must differ from the bot key), `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY`
   - Generate keys with `php -r 'echo bin2hex(random_bytes(32)), "\n";'`. Both scripts refuse to run with the placeholder values.
3. Point your MCP client at the endpoint (transport: HTTP / Streamable HTTP). Either put the key in the URL,
   `https://your-site/ai-uploads/mcp.php?key=BOT_API_KEY`, or use `https://your-site/ai-uploads/mcp.php` with the header
   `Authorization: Bearer BOT_API_KEY`. The header is preferable because it keeps the key out of server logs. For example,
   in Claude Code:

   ```sh
   claude mcp add --transport http my-site https://your-site/ai-uploads/mcp.php \
     --header "Authorization: Bearer BOT_API_KEY"
   ```
4. Upload the included `.htaccess` (Apache 2.4) to the same folder. It:
   - only lets `mcp.php` and `admin.php` run, and blocks every other PHP/CGI file and dotfile anywhere in the folder tree;
   - forces uploaded assets to be served as static files, even on hosts that run `.html` through PHP;
   - sandboxes uploaded HTML pages so they cannot reach `admin.php` (see "Limits" below).
   If your host returns HTTP 500 after uploading it, delete the `Options` line. On nginx, configure the project
   folders to be served as static files only.
5. If uploads of large images fail, raise PHP's `post_max_size` above roughly 1.4 × `MAX_ASSET_BYTES` (default 5 MB).

## Tools exposed to the agent

- `add_asset(project, asset_name, content)`: creates the project if needed. Fails if the asset already exists.
- `replace_asset(project, asset_name, content, user_approved)`: fails unless the asset exists **and** `user_approved` is `true`.
  The tool is marked `destructiveHint: true`, so well-behaved clients ask you before running it.
- `list_assets(project)`: read-only, so the agent can check what exists before choosing add or replace.

Content is UTF-8 text for `.html`, `.js`, `.css` and `.svg`, and base64 for `.jpg`, `.png`, `.webp`, `.gif` and `.ico` (checked to be a real image of that type).

## Safety rules enforced

- SVG must be a well-formed `<svg>` document with no `<script>`, `on...=` event handlers, `javascript:` URLs,
  `<foreignObject>` or DOCTYPE/ENTITY declarations.
- Text assets that contain `<?` are rejected (except a leading `<?xml ...?>` declaration in SVG). This blocks PHP code even on hosts that run `.html` through PHP.
- Project name: `^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$` (letters, digits, `_`, `-`; must start with a letter or digit), so it
  can't contain paths or dots and can't have subfolders.
- Asset name: `^[A-Za-z0-9][A-Za-z0-9_-]{0,99}\.(html|js|css|svg|jpg|png|webp|gif|ico)$`. It has exactly one dot and a lowercase allowed extension.
  It can't be a dotfile or contain path separators. That rules out `x.php`, `x.php.jpg`, `.htaccess`, `.user.ini` and `../x`.
- Symlinks are never followed. A folder is treated as a project only if it is a real directory directly inside the script
  folder and holds nothing but allowed asset files. Any other folder (for example one containing a `.php` file) is never
  written to, listed or deleted.
- `add_asset` creates files with exclusive-create (`fopen 'x'`), so it can't overwrite a file even in a race.
- The keys are compared in constant time. The admin page uses sessions with HttpOnly and SameSite=Strict cookies, a CSRF
  token, a strict CSP and an idle timeout.

## Limits to know about

- **Approval for `replace_asset`:** the server cannot check that a human really approved. `user_approved` is a speed bump
  the agent sets itself. The real safeguard is your MCP client's permission prompt, so set `replace_asset` to
  "always ask" in the client.
- **Same-origin HTML:** uploaded `.html` and `.js` run on your own domain. A malicious uploaded page opened while you are
  logged in to `admin.php` could act on the admin page as you, for example deleting projects. The included `.htaccess` prevents this
  by sandboxing `.html` and `.svg` files. As a side effect, uploaded pages can't use cookies, localStorage or same-origin `fetch()`.

Note: if you pass the bot key in the URL, it can appear in web-server access logs. Keep those logs private, or rotate
the key if they leak.
