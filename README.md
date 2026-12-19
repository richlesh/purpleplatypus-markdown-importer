<img src="wporg-assets/icon-256x256.png" alt="" width="128" align="right">

# PurplePlatypus Markdown Importer

A WordPress plugin that imports PurplePlatypus and GitHub-flavored Markdown into posts and pages, with images, math, Mermaid diagrams and code highlighting.

Write in [PurplePlatypus](https://www.glowingcat.com/PurplePlatypus.html), a Markdown editor for macOS, Windows and Linux, or in any editor that produces GitHub-flavored Markdown. Then import the file from the block editor. The Markdown is kept as written, so you can edit it in WordPress or replace it with a new version of the file later.

<p align="center">
  <img src="wporg-assets/screenshot-1.png" alt="" width="80%"><br>
  <em>A post made from imported Markdown in the block<br>editor, with the Markdown sidebar</em>
</p>

## Features

- **Import from the block editor**, together with the images: choose the Markdown file and its images, the folder that holds them, a ZIP file or a TextPack (`.textpack`, which PurplePlatypus exports). Image paths such as `images/a.png` and `../shared/b.svg` are resolved relative to the Markdown file.
- **Import many files at once** under **Tools → Markdown Bulk Import**: drop the project folder on the page, or choose a folder, several files, a ZIP file or a TextPack. Some browsers, such as DuckDuckGo, can't choose a folder with the folder button; dropping the folder works instead. Each file is stored with a path that starts with the project folder's name, such as `project1/docs/setup.md`, so `project1/index.md` and `project2/index.md` become separate posts. The folder name can be changed before importing, for example to a folder's old name after renaming it. A list shows each Markdown file, the slug it will get, and the post or page it was imported as before, if any, with a checkbox to replace that post or skip the file. New files become drafts (posts by default, or pages).
- **Links between Markdown files**, such as `[Setup](docs/setup.md#install)`, point at the page made from that file, with the `#fragment` kept. They are resolved against the Markdown file's path and follow the target's slug when it changes. A link that matches no imported file stays as written and is flagged in the import dialog, the Markdown sidebar and the bulk import report, where you can choose a post or page of the site for it.
- **Front matter** can fill the post's title, slug, excerpt, date, author, tags, categories and featured image. The featured image is a path relative to the Markdown file, set with `featured_image:` or `image:` (for example `featured_image: images/cover.png`); it is uploaded with the page's other images. The import dialog shows each value with a checkbox. Bulk imports set the featured image only on posts that have none.
- **The Markdown is stored as written**, in post meta, and kept in post revisions. Edit it in WordPress with a live preview, re-import a new version, or download it.
- **The page is generated when you save** and stored in the post content. Visitors get the stored HTML; nothing is converted on page views.
- **Images go to the Media Library**, in a folder named after the post's slug (`uploads/my-post/`). PNG, JPG, GIF (including animated GIFs), WebP and SVG are supported; SVG files are sanitized. Each image is stored once and reused across posts, without resized copies, and moves with the post when its slug changes.
- **A lightbox**: right-click (Control-click on a Mac) an image or Mermaid diagram on the page to enlarge it, with zoom, drag to pan, fit to window and a Download button. Diagrams download as SVG files whose labels show in any SVG viewer.
- **No CDN**: highlight.js, MathJax and Mermaid are bundled and loaded from your own site.

### Supported Markdown

- CommonMark with GitHub-flavored tables, task lists, strikethrough, autolinks and footnotes
- YAML front matter (title, slug, description or excerpt, date, author, tags, categories, featured_image or image: a path relative to the Markdown file)
- `++inserted++`, `~subscript~`, `^superscript^`
- GitHub-style alerts: `> [!NOTE]`, `[!TIP]`, `[!IMPORTANT]`, `[!WARNING]`, `[!CAUTION]`
- Emoji shortcodes such as `:tada:`, using the gemoji names
- Math with MathJax: `$inline$`, `\(inline\)`, `$$display$$` and `\[display\]`. Inline `$` follows the Pandoc rule, so prices stay text; write `\$` for a literal dollar sign. TeX extensions such as `\color`, `\cancel` and `\ce` work.
- Fenced code highlighted with highlight.js, including the Codegen and CPUSim64 languages
- Mermaid diagrams in `mermaid` code blocks
- Image attributes such as `{width=50%}` or `{height=100}`, captions from the alt text, and rows of images side by side

Example front matter:

```yaml
---
title: My first post
slug: my-first-post
description: A short summary, used as the excerpt.
date: 2025-03-14 09:30
author: jane
tags: [php, wordpress]
categories: [Tutorials, News]
featured_image: images/cover.png
---
```

All fields are optional. `description` can also be written `excerpt`, `image` is an alias of `featured_image`, and `tag` and `category` are aliases of `tags` and `categories`. Tags and categories can be a list in either YAML notation (`[a, b]` on one line, or one `- item` per line) or a comma-separated string (`tags: php, wordpress`). Missing tags are created; categories must already exist. Without a `title`, the first `# Heading` is used. `author` is a user's login, email address or display name, tried in that order. It needs permission to edit other people's posts, and a name that matches no single user is skipped with a note. Existing posts keep their author on bulk re-import.

|   |   |
|---|---|
| <p align="center"><img src="wporg-assets/screenshot-2.png" alt="" width="100%"><br><em>Markdown Import Dialog</em></p> | <p align="center"><img src="wporg-assets/screenshot-3.png" alt="" width="100%"><br><em>Markdown Editor with Live Preview</em></p> |
| <p align="center"><img src="wporg-assets/screenshot-4.png" alt="" width="100%"><br><em>Post Preview Dialog</em></p> | <p align="center"><img src="wporg-assets/screenshot-5.png" alt="" width="100%"><br><em>Lightbox Image Viewer</em></p> |

## Requirements

- WordPress 7.2 or newer
- PHP 8.3 or newer

## Installation

1. Download `purpleplatypus-markdown-importer-<version>.zip` from the [latest release](https://github.com/richlesh/purpleplatypus-markdown-importer/releases/latest).
2. In WordPress, go to **Plugins → Add New Plugin → Upload Plugin**, choose the zip and activate the plugin. To update, upload the new zip the same way and choose **Replace current with uploaded**.
3. Open a post or page and click the **Markdown** button in the top bar (the PurplePlatypus mascot). The import dialog is also in the editor's Options menu (⋮), under **Panels → Markdown Import…**.

Use the zip attached to a release. GitHub's "Source code" downloads do not include the generated `vendor-prefixed/` and `build/` folders, so they do not run as a plugin.

## Usage notes

- **Who can import:** users who can edit the post and upload files (Author and above by default).
- **Raw HTML** in the Markdown is kept only for users with the `unfiltered_html` capability. For everyone else it is removed, and the generated HTML is filtered with the tags WordPress allows in post content.
- **The Markdown is the source of truth.** Each save generates the page again, so change the Markdown (Edit Markdown in the sidebar), not the generated HTML.
- **WordPress text formatting is off for imported posts** (curly quotes, automatic paragraphs, smilies and shortcodes), so formulas and code are served as written. Other posts are not affected.
- **A first `# Title` heading that repeats the post title** is left out of the page, because the theme already shows the title. A switch in the sidebar turns this off.
- **Import from the command line** with `wp ppmd import <folder|zip> --user=<administrator>` (options: `--prefix=<project folder name>`, `--post-type=page`, `--skip-existing`, `--no-remote`, `--dry-run`). `wp ppmd links --broken` lists links that match no file.
- **After a plugin update**, regenerate pages made by an older version with `wp ppmd rerender --outdated --user=<administrator>`.
- **Uninstalling keeps your data.** To remove the plugin's post meta when the plugin is deleted, add `define( 'PPMD_DELETE_DATA_ON_UNINSTALL', true );` to `wp-config.php` first. Uploaded images always stay in the Media Library.

### Filters

| Filter | Default |
| --- | --- |
| `ppmd_max_source_bytes` | 5 MB |
| `ppmd_max_image_bytes` | 20 MB, or the server's upload limit if lower |
| `ppmd_allow_remote_images` | `true`: download images linked from other websites during an import |
| `ppmd_generate_image_sizes` | `false`: no resized copies of imported images |
| `ppmd_post_types` | `post`, `page` |

### External services

The plugin contacts other websites in two cases only. GitHub-only emoji shortcodes such as `:shipit:` are shown as images from GitHub (`github.githubassets.com`), requested by each visitor's browser. Images that the Markdown links by web address are downloaded once during an import, when "Download images linked from other websites" is ticked. See the **External services** section of [`readme.txt`](readme.txt) for details.

## Development

### Project layout

| Path | Contents |
| --- | --- |
| `purpleplatypus-markdown-importer.php` | Plugin header and bootstrap |
| `src/` | PHP: Markdown renderer (`src/Markdown/`), saving, images, REST routes, front end, WP-CLI |
| `src-js/` | Block editor UI (sidebar, import and edit dialogs, preview, Markdown block) and the Tools screen for bulk import (`bulk.js`, `BulkApp.js`) |
| `assets/` | Front-end CSS and scripts, and the bundled highlight.js, MathJax and Mermaid |
| `data/` | Emoji shortcode data |
| `languages/` | Translation template |
| `tests/` | PHPUnit unit and integration tests, and Markdown fixtures |
| `src-js/test/` | Jest unit tests of the editor scripts (`npm run test:js`) |
| `e2e/` | Browser tests and the screenshot script (Playwright with system Chrome) |
| `wporg-assets/` | Icon and screenshots for the WordPress.org plugin page (not part of the plugin) |
| `bin/build-zip.sh` | Builds the release zip |

Two folders are generated and not in git: `vendor-prefixed/` holds the Composer libraries (league/commonmark, symfony/yaml, enshrined/svg-sanitize and their dependencies) with their namespaces changed to `PPMD\Vendor\` by [Strauss](https://github.com/BrianHenryIE/strauss), so they cannot clash with other plugins; `build/` holds the compiled editor script.

### Building

You need PHP 8.3+, Composer and Node.js with npm.

```sh
composer install
npm install
./bin/build-zip.sh
```

`bin/build-zip.sh` regenerates `vendor-prefixed/` and `build/`, then writes `dist/purpleplatypus-markdown-importer-<version>.zip` with only the files the plugin needs. During development, `npm run start` rebuilds the editor script on every change; run `vendor/bin/strauss` after changing Composer dependencies.

To work on a local site, symlink the project folder into its `wp-content/plugins/` folder as `purpleplatypus-markdown-importer`, build once, and activate the plugin.

### Tests

```sh
vendor/bin/phpunit                                    # unit tests: the Markdown renderer
vendor/bin/phpunit -c phpunit.integration.xml.dist    # integration tests against a real site
vendor/bin/phpcs                                      # WordPress coding standards
npx wp-scripts lint-js src-js e2e                     # JavaScript lint
```

The integration tests load a local WordPress site with the plugin active, given by `PPMD_WP_ROOT`. They create and delete their own posts, users and images, but use that site's database, so use a development site.

The browser tests drive the editor and the published pages through Chrome. They expect the site at `PPMD_SITE` (default `http://localhost:8765`) with an administrator account `admin` / `admin`, and Google Chrome in `/Applications` (macOS). With PHP's built-in server, use several workers, because remote-image tests download from the site itself:

```sh
PHP_CLI_SERVER_WORKERS=4 php -S localhost:8765 -t /path/to/wordpress
node e2e/run.mjs           # import, edit, preview, save, images, slug changes
node e2e/paths.mjs         # TextPack, ZIP, folder and remote images; sizes and captions
node e2e/bulk.mjs          # Tools > Markdown Bulk Import: drop, folder, links between files, replace or skip
npm run test:js            # unit tests of the editor scripts (reading dropped folders)
node e2e/links.mjs         # links to other files in the import dialog and the sidebar
node e2e/lightbox.mjs <id> # lightbox and downloads, for a post with an image and a diagram
```

`node e2e/screenshots/take.mjs` retakes the screenshots in `wporg-assets/`.

## License

GPL-2.0-or-later; see [`LICENSE`](LICENSE). Bundled libraries keep their own licenses: league/commonmark (BSD-3-Clause) with its dependencies (MIT or BSD-3-Clause), symfony/yaml (MIT), enshrined/svg-sanitize (GPL-2.0-or-later), highlight.js 11.11.1 (BSD-3-Clause), MathJax 3.2.2 (Apache-2.0), Mermaid 11.16.1 (MIT), fflate 0.8.4 (MIT) and the gemoji emoji names (MIT).
