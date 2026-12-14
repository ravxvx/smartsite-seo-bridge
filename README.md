# SmartSite SEO Bridge 1.12.1

## What's new in 1.12.1: bulk SEO fixes

- `alt-plan` / `alt-apply` / `alt-undo`: alt text for featured and product gallery images that have none (item title, plus site name for products). Existing alt texts are never changed.
- `h1-plan` / `h1-apply`: H1 headings inside post and page content become H2 (the theme already prints the title as H1). Elementor items are skipped; changes are normal revisions.
- `set-options` may change `WPLANG` (site language, e.g. en_IE for og:locale).


Full control of Rank Math SEO for administrators and connected tools (Jetpack / WordPress.com MCP, REST, Abilities API). Works on any WordPress site with Rank Math: the plugin ships no site-specific content.

## What's new in 1.12.0: speed tools

| Ability | What it does | Works on |
|---|---|---|
| `performance-report` | Read-only: PHP, OPcache, object cache drop-in and whether Redis (6379) / Memcached (11211) answer on localhost, autoloaded options size and largest entries, revisions, Action Scheduler backlog, key LiteSpeed settings, development-mode flags (constants, LiteSpeed debug, admin bar entries). `probe=true` times a few uncached pages from the server itself | any |
| `litespeed-get` / `litespeed-set` | LiteSpeed Cache settings: `cache*`, `object` / `object-*` (object cache), `crawler*`, `optm-*` (CSS/JS/HTML), `media-*` (lazy load), `guest`, `esi`, `debug*`. Saved through LiteSpeed's own settings API (drop-in and .htaccess update as in wp-admin), logged for `control-undo`, `dry_run` supported. Credentials and CDN/QUIC.cloud keys are never shown or written | LiteSpeed Cache |
| `search-options` | Find option names by text with size, autoload and a short value (secrets hidden) | any |

`set-options` can now also change `googlesitekit_active_modules` (turn Site Kit modules such as Sign in with Google on or off), Site Kit Sign in with Google settings, and a few WooCommerce front-end switches (order attribution, AJAX add to cart). Extra filters: `ssb_litespeed_writable_prefixes`, `ssb_control_writable_prefixes`, `ssb_control_option_allowed`.

## What's new in 1.11.0: site control

General-purpose site control for connected tools. Every module switches itself on only when the site has what it needs, so the same ZIP works on every site. Every write is administrator-only, stores the previous value in a change log (last 100) and can be undone; most writes accept `dry_run`.

| Ability | What it does | Works on |
|---|---|---|
| `theme-get-mods` / `theme-set-mods` | Customizer settings of the active theme (`custom_logo` = Media Library ID, colours, header/footer options) | any theme |
| `porto-get-options` / `porto-set-options` | Porto Theme Options: logo, retina/sticky/overlay/footer logo, favicon and Apple icons from a Media Library ID; `logo-width*`, `share-*`, social keys. Porto CSS is rebuilt | Porto |
| `elementor-outline` / `elementor-update-element` | Read the element tree of a page, post, product or Porto/Elementor template; change one element's settings (text, link, image, list). Elementor CSS is cleared | Elementor |
| `purge-cache` | Purge everything or one URL: LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, Elementor CSS, object cache | any |
| `get-options` / `set-options` | Allow-listed WordPress and WooCommerce options: site title, tagline, icon, logo, reading, store address, currency format, store notice, email sender, shop pages, catalogue layout | any / WooCommerce |
| `control-history` / `control-undo` | List changes made through these abilities and undo one | any |

Deliberately not possible: running code, writing files, SQL, users and roles, installing or switching plugins and themes, site URLs, admin email, registration, and any option whose name looks like a key, secret, token, password or licence. Allow-lists can be extended with the filters `ssb_porto_writable_keys`, `ssb_porto_writable_prefixes`, `ssb_control_writable_options`, `ssb_theme_mod_media_keys` and `ssb_elementor_post_types`.

## What's new in 1.10.3

- Export CSV/JSON and the Audit list no longer fail with "reading 'post_id'" when one page of results is broken (a PHP notice from another plugin, or a timeout). Broken pages are retried item by item and skipped items are listed (fix from 1.9.1-1.9.2, ported onto 1.10).
- The item list swallows stray PHP output and one failing item no longer breaks the whole list.

## What's new in 1.8.2

- Fixed Mail check and Site check tables failing with an appendChild error.

## 1.8.1

- Removed the bundled smartsite.ie library: no site-specific content or domain checks remain; existing saved libraries are kept.

## 1.8.0

- Site check tab: read-only reports for site health, plugins and security, WooCommerce shop and indexing, with JSON download.

## 1.7.0

- Mail check tab: read-only check of Fluent Forms notifications, FluentSMTP settings and the latest mail log, with a JSON report.

## 1.6.0

- **Generate from Rank Math** (Content snippets tab, or `POST /wp-json/smartsite-seo/v1/snippets/generate`, `{"dry_run": true}` to only report). Works on any site with no JSON file: for each published page or post with a Rank Math focus keyword and a plain description, where the keyword is not yet in the first 10% of the text (at least 60 words), it saves an intro `<p><strong>Keyword:</strong> description</p>` to the library. Noindex content and pages that already have an intro are skipped. Regenerating replaces only earlier generated items. Pages change only after Preview → Apply, and Remove takes the intros out again.
- The site-specific `shamanic-reiki-healing.com` file from 1.5.2 was removed again; that site uses Generate instead.

## What's new in 1.5.2

- Bundled per-site libraries were removed in 1.8.1: the plugin ships no site-specific content and works the same on every domain. Use Generate from Rank Math, or load your own JSON.

## What's new in 1.5.0

- **Works on any site.** Content snippets are no longer bundled in the plugin. Each site keeps its own snippet library (option `smartsite_seo_bridge_snippets`), loaded from a JSON file in Tools > SmartSite SEO Bridge > Content snippets.
- Snippets can target a page by `slug` (portable between sites) or `id`. The admin table shows which page each snippet will go to before anything is applied.
- A snippet file can name its site (`{"site": "example.com", "items": [...]}`); it is then refused on any other host.
- The previous SmartSite IT intros moved to `examples/smartsite-seo-intros.json` (not part of the plugin ZIP). Load that file only on the site it was written for.

### Snippet file format
```json
{"site": "example.com", "items": [
  {"slug": "about", "key": "seo-intro", "position": "start", "keyword": "grounding sheets",
   "html": "<h2>Grounding sheets: the short version</h2><p>…</p>"}
]}
```
A plain list of items (without `site`) is also accepted. `position` is `start` or `end`.

## 1.4.0

- Content snippets tab: add or remove marked SEO intros (bundled in snippets/seo-intros.json) at the start of posts.

## 1.3.1

- Audit tab: Export PDF (print view), CSV and JSON of every item with score, keyword, words and each failed check with a fix tip.

## 1.3.0
- **SEO audit with estimated score** (target 81+, Rank Math shows green above 80): focus keyword in title / description / URL / first 10% / content / subheading / image alt, content length, density, links, unique keyword, title and description length. Every failed check has a tip.
  The score is an estimate; Rank Math computes its own score only in the editor.
- **Fixed:** `sanitize_text_field` removed `%date%`, `%category%` and similar Rank Math variables. A safe sanitizer keeps them.
- **Fixed:** correct permission checks for post and term meta; character limits counted with `mb_strlen`.
- **More fields:** Facebook image, Twitter card type / image / use-Facebook, primary category, advanced robots (max-snippet, max-video-preview, max-image-preview).
- **Schema:** FAQPage, Service, ProfessionalService, SoftwareApplication (REST `schema` field).
- **History + undo** of every per-item SEO change (last 200).
- **Global settings** (titles, general, sitemap, instant-indexing, modules read-only) with **dry-run preview**, automatic **backups** and **restore**.
- **Redirects** through the Rank Math Redirections module (module must be enabled).
- **Term SEO** routes for categories, tags and other public taxonomies.
- **Dashboard** (Tools > SmartSite SEO Bridge): audit table with filters and pagination, full edit form, history, settings and redirects tabs.
- Activation hook, `uninstall.php` (removes only this plugin's own data), Rank Math missing notice.

## REST (namespace `smartsite-seo/v1`, administrators only)
| Route | Purpose |
|---|---|
| `GET /items?post_type=page&audit=1&search=&page=1` | list with estimated score |
| `GET/POST /pages/{id}` | read / update SEO fields, robots, advanced_robots, schema |
| `GET /pages/{id}/audit` | audit one item |
| `GET/POST /terms/{taxonomy}/{id}` | term SEO |
| `GET /history`, `POST /history/{id}/undo` | change history |
| `GET/POST /settings/{group}` | `{"values": {...}, "dry_run": true}` |
| `GET /settings-backups`, `POST /settings-backups/{id}/restore` | backups |
| `GET /snippets` | this site's snippet library with the page each item resolves to |
| `POST /snippets` | `{"dry_run": true}` apply the library; `{"remove": true}` remove it; optional `items` for a one-off list |
| `POST /snippets/library` | save the library: `{"library": [...]}` or `{"library": {"site": "...", "items": [...]}}`; `[]` clears |
| `GET/POST /redirects` | `{"from":"/old/","to":"/new/","code":301}` |
| `GET /status` | versions and capabilities |

Example update:
```json
{"title":"Product name | Your Site","description":"...","focus_keyword":"product name",
 "schema":{"FAQPage":{"questions":[{"question":"Is it free?","answer":"Yes."}]}}}
```
An empty string (or `null` for a schema) removes a field.

## Security
Administrators only (`manage_options`), REST nonce, no tokens stored. Settings changes are validated, backed up and reversible.

## Install
Plugins > Add New > Upload Plugin > choose `dist/smartsite-seo-bridge.zip` (replace the installed version) > activate.

Build the ZIP: `./build.sh` (packs the plugin files only; `examples/` and this README stay out).

### 1.9.0
- New "Images" tab: inserts the featured image into the content (alt text with the focus keyword) for published, indexable items whose content has no image. Preview first, apply on confirmation, normal WordPress revisions.

### 1.10.0
- Site tools (administrator only, no code execution, no file writes): read the active theme's files, read/replace Additional CSS with an undoable history, read the tail of the PHP error log. Also exposed as WordPress Abilities (`smartsite-seo/list-theme-files`, `read-theme-file`, `get-additional-css`, `set-additional-css`, `undo-additional-css`, `read-php-log`).

### 1.10.1
- Abilities `smartsite-seo/plan-content-images` (read-only) and `apply-content-images` for the Images tab.

### 1.10.2
- Audit scores what visitors see for pages whose content comes from a theme template (shop, blog, theme-built pages): when the stored content is under ~400 characters, the published page is fetched (10 s timeout, cached 10 minutes) and its `<main>` is analysed. The result carries `source` ("stored content" or "rendered page"). Falls back to stored content if the page cannot be fetched.
