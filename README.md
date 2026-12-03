takian # Codiware

A self-contained, embeddable web IDE delivered as a single PSR-15 middleware
plus a dependency-free SPA. Codiware is designed to be mounted under an
arbitrary base path inside any PHP host application (e.g. the ExFace
workbench) and operate on a configurable set of workspace folders.

## Features

- File tree, multi-tab editor, save / rename / delete / upload / download
- Pluggable editor registry (textarea fallback included), Monaco code editing,
  and Markian Markdown editing from prebuilt Composer-installed assets
- Cropper.js image editing with crop, exact pixel resizing, aspect lock,
  zoom/fit, undo/redo and reset, installed through Asset Packagist without a build step
- Git source-control panel (status, stage / unstage / discard, commit, amend,
  push, branches, worktrees, history) over the local `git` CLI
- Workspace-wide search and search-and-replace with regex / case options
- In-IDE console with a deny-by-default allowlist + operator-curated presets
- Light/dark themes via CSS custom properties; per-locale translations
- All paths protected by a single `PathGuard` that rejects traversal, symlink
  escape, and matches configurable deny patterns (`.env`, `*.key`, …)

## Requirements

- PHP **8.2+**
- Composer
- Server Content-Security-Policies must include these:
  - `font-src data: ; worker-src blob: ;`
- Optional: a local `git` binary for the source-control panel

## Install

```bash
composer require axenox/codiware
```

Monaco Editor 0.57.0 is bundled with its prebuilt browser assets; no npm install
or compilation is required. Other front-end dependencies use `npm-asset/*`
packages through [Asset Packagist](https://asset-packagist.org), enabled in
`composer.json`.

## Mount in a host

```php
use kabachello\Codiware\Middleware\CodiwareMiddleware;
use kabachello\Codiware\Middleware\CodiwareConfig;
use kabachello\Codiware\Middleware\UserContext;

$middleware = new CodiwareMiddleware(
    config: CodiwareConfig::fromFile(__DIR__ . '/codiware.json'),
    responseFactory: $psr17,
    streamFactory: $psr17,
    logger: $psrLogger,
    userContext: new UserContext($user->getName(), $user->getEmail(), $user->getId())
);
```

`CodiwareMiddleware` implements `Psr\Http\Server\MiddlewareInterface`. Any
request whose URI path is **not** under the configured base path is delegated
unchanged to the next handler.

### Workspace URL

`GET {basePath}/repo/{workspacePath...}` returns the SPA shell with a boot
payload describing the requested workspace, user, theme, locale, and enabled
extensions. All subsequent API calls go to other `{basePath}/...` routes.

Git branch and worktree selection also affects IDE URLs. See the
[Git panel guide](Docs/Panels/Git_panel.md) for URL options and Git workflows.

## Configuration

Defaults are shipped in `config/defaults.config.json`.

At runtime, `CodiwareConfig` behaves like ExFace config maps:

- keys are normalized to uppercase
- nested objects are flattened to dot keys (`CONSOLE.ENABLED`)
- arrays and arrays of objects stay as values (`CONSOLE.PRESETS`)

See `dev-server.config.json.example` for a documented sample.

Typical host override patterns:

```php
$config = CodiwareConfig::fromFile(__DIR__ . '/codiware.json')
  ->set('URL_TO_API', '/api/ide/codiware')
  ->merge([
    'THEME.DEFAULT' => 'dark',
    'CONSOLE.TIMEOUT_SECONDS' => 120,
  ]);
```

Key options:

| Key | Purpose |
| --- | --- |
| `URL_TO_API` | URL prefix the middleware listens on (default `/codiware`). |
| `BASE_FOLDER` | Folder whose direct children are valid workspace aliases. |
| `ALLOWED_ROOTS` | Explicit `[{alias, path, label}]` list overriding `BASE_FOLDER`. |
| `DENY_PATTERNS` | `fnmatch` patterns rejected by `PathGuard`. |
| `MAX_UPLOAD_BYTES` | Per-file upload limit. |
| `GIT.BINARY` | Path to the `git` executable. |
| `GIT.ALLOW_BRANCH_URL_PARAMETER` | Accept `?branch=` on IDE entry URLs (default `false`). |
| `GIT.ALLOW_WORKTREE_URL_PARAMETER` | Accept `?worktree=` on IDE entry URLs (default `false`). |
| `CONSOLE.ALLOW_PATTERNS` | Regex allowlist for raw console commands. |
| `CONSOLE.PRESETS` | `[{label, command}]` shortcuts always allowed. |
| `THEME.DEFAULT` | `light` or `dark`. |
| `TRANSLATIONS.DEFAULT_LOCALE` | Initial UI locale. |
| `EXTENSIONS.ENABLED` | Identifiers of front-end extensions to load. |

### Server upload limits

`MAX_UPLOAD_BYTES` (50 MiB by default) is an application limit, not an override
of PHP or web-server limits. PHP processes multipart uploads before Codiware runs.
The effective `upload_max_filesize` must allow each individual file, and
`post_max_size` must allow the complete batch plus multipart overhead. For example,
to support files up to the default application limit, configure the PHP web SAPI:

```ini
upload_max_filesize = 50M
post_max_size = 64M
```

Apply these settings to the PHP configuration used by the web application
(not just CLI PHP) and reload the relevant service. Reverse-proxy and web-server
request-size limits must also allow the request. Larger multi-file batches may
require a larger `post_max_size` or smaller batches. Codiware does not change
server limits at runtime.

Upload errors now identify PHP file-size, request-size, partial-upload and
temporary-directory failures instead of attempting to move failed uploads.
Requests rejected by a proxy or web server before reaching PHP must be diagnosed
in that server's logs.

## Development server

```bash
composer install
cp dev-server.config.json.example dev-server.config.json
php -S localhost:8080 -t public public/dev-server.php
```

Open <http://localhost:8080/codiware/repo/{workspace-alias}>.

## Extending the editor

The SPA exposes a small global API on `window.Codiware`:

```js
window.Codiware.registerEditor({
    id: 'my.editor',
    label: 'My editor',
    priority: 50,
    accepts: (entry) => /\.json$/i.test(entry.path),
    create: (host, ctx) => new MyEditor(host, ctx),
});
```

Each editor implements `load(content, meta)`, `getContent()`, `isDirty()`,
`markClean()`, `destroy()`, and an optional `on('change'|'save-request', fn)`.
An editor may also implement an optional async `beforeSave()` hook that runs
before the content is written to disk (the Markdown editor waits for pending
image-file creation before allowing a save).

Raster editing uses `npm-asset/cropperjs` 2.x and its prebuilt bundled ES module.
It shares compact toolbar sizing with Markian and saves applied image pixels
through the existing base64 file-write API. Applying the size commits the width
and height inputs; saving also applies an active crop. PNG, JPEG and WebP use
their corresponding browser encoders. As before, GIF/BMP editing exports a
static PNG rather than preserving the original encoding or GIF animation.
Text, shapes, filters and rotation are not currently provided.

Focused image and save-lifecycle tests run with:

```bash
node --test Tests/image-editor.test.mjs Tests/save-queue.test.mjs
```

Worktree tests use isolated temporary Git repositories and do not touch the
current checkout:

```bash
node --test Tests/worktrees.test.mjs
php Tests/worktrees.test.php
```

For a worktree without its own `vendor/` directory, pass the host Composer
autoload file as the first argument to the PHP test.

The Markdown editor uses Markian, installed through `axenox/markian`. Its built-in
Codiware theme matches the IDE's colors, square frame, document spacing, and
toolbar icons. `INCLUDES.PREVIEW_CSS` supplies rendered-document CSS;
`INCLUDES.THEME_CSS` appends host overrides after the bundled theme. Both accept
vendor-relative URLs. Content CSS classes apply only to rendered documents.

Code and Mermaid extensions load automatically. Set `MARKIAN.CODE` or
`MARKIAN.MERMAID` to `false` in the Markdown extension settings to opt out.
Mermaid-syntax rendering uses Pele and needs a host-provided `INCLUDES.PELE_JS` URL to `pele.global.js`. It is
passed as Markian's `source` string, with runtime API checks instead of a version
setting. The ExFace integration supplies its local renderer; standalone hosts
must configure one.

Adding another file-type editor library (for example Monaco or CodeMirror 6):

1. `composer require npm-asset/monaco-editor` (or similar)
2. Drop a small JS module under `public/js/extensions/` that imports the
   library from `/{basePath}/assets/monaco-editor/...` and calls
   `window.Codiware.registerEditor(...)`.
3. Add the extension id to `EXTENSIONS.ENABLED` in the config — the SPA boot
   payload exposes the list so your extension knows it is enabled.

## Security model

- All filesystem paths flow through `kabachello\Codiware\Workspace\PathGuard`, which
  resolves them via `realpath`, rejects `..` traversal and any path that ends
  up outside the workspace root, and matches the configured deny patterns
  against both the relative path and the basename.
- Uploaded ZIP archives are fully validated entry-by-entry (rejects absolute
  paths, `../`, and runs every resolved destination through `PathGuard`) to
  prevent zip-slip.
- Console commands are deny-by-default. A command runs only if it matches a
  preset label or a configured regex in `CONSOLE.ALLOW_PATTERNS`.
- The middleware never trusts the host with raw paths: workspace selection
  always goes through `WorkspaceResolver` which validates against
  `ALLOWED_ROOTS` / `BASE_FOLDER` first.

## License

MIT. See [LICENSE](LICENSE).