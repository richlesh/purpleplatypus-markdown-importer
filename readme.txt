=== PurplePlatypus Markdown Importer ===
Contributors: richlesh
Tags: markdown, import, mermaid, mathjax, gfm
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import PurplePlatypus and GitHub-flavored Markdown into posts, with images, math, Mermaid diagrams and code highlighting.

== Description ==

Write in [PurplePlatypus](https://www.glowingcat.com/PurplePlatypus.html), a Markdown editor for macOS, Windows and Linux (or in any editor that produces GitHub-flavored Markdown), then import the file into a post from the block editor.

* **Markdown is stored as is** in post meta, so you can edit it in WordPress, download it, or replace it with a newer version of the file. Post revisions keep earlier versions.
* **HTML is generated when you save**, from the Markdown, and stored in the post content. Visitors get the stored HTML. Nothing is converted on page views.
* **Preview before you save**, in the import dialog and while editing.
* **Images are uploaded to the Media Library**, in a folder named after the post slug (`uploads/my-post/`). PNG, JPG, GIF (including animated GIFs), WebP and SVG are supported. Each image is stored once: it is used wherever the Markdown refers to it, a file that is already in the Media Library from another import is reused instead of copied, and WordPress does not make resized copies. So a PNG and an SVG are two files, however many posts use them. The Markdown keeps its original image paths; only the generated HTML points at the uploaded copies.
* **The images follow the slug.** If the slug changes, the images move to the new folder and the page is generated again with their new addresses.
* **Import many files at once** under Tools → Markdown Bulk Import. Each Markdown file becomes a draft post or page. Before importing, a list shows each file, the slug it will get and the post it was imported as before, with a checkbox to replace that post or skip the file.
* **Links between Markdown files** such as `[Setup](docs/setup.md#install)` point at the page made from that file, and follow it when its slug changes. A link that matches no imported file stays as written and is flagged, and you can choose a post or page of the site for it.
* **Front matter** can fill the post's title, slug, excerpt, date, author, tags, categories and featured image. The featured image is a path relative to the Markdown file, set with `featured_image:` or `image:` (for example `featured_image: images/cover.png`); it is uploaded with the page's other images. The import dialog shows each value with a checkbox. Bulk imports set the featured image only on posts that have none.
* **A first `# Title` heading that repeats the post title is left out** of the page, because the theme shows the title already. A switch in the sidebar turns this off.

= Supported Markdown =

* CommonMark with GitHub-flavored tables, task lists, strikethrough, autolinks and footnotes
* YAML front matter (title, slug, description or excerpt, date, author, tags, categories, featured_image or image: a path relative to the Markdown file)
* `++inserted++`, `~subscript~`, `^superscript^`
* GitHub-style alerts: `> [!NOTE]`, `[!TIP]`, `[!IMPORTANT]`, `[!WARNING]`, `[!CAUTION]`
* Emoji shortcodes such as `:tada:`, using the gemoji names
* Math: `$inline$`, `\(inline\)`, `$$display$$`, `\[display\]`, with the Pandoc rule for `$` so prices stay text. Write `\$` for a literal dollar sign.
* Fenced code with syntax highlighting (highlight.js, including Codegen and CPUSim64)
* Mermaid diagrams in `mermaid` code blocks
* Images with `{width=50%}` or `{height=100}` attributes, captions from the alt text, and rows of images side by side
* Right-click (Control-click on a Mac) an image or Mermaid diagram on the page to enlarge it, with zoom, drag to pan, fit to window and a Download button

Example front matter:

```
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

= Where the buttons are =

Open a post or page in the block editor. The **Markdown** button in the top bar (the PurplePlatypus mascot) opens a sidebar with Import, Edit Markdown, Preview and Download. The import dialog is also in the editor's Options menu (⋮), under **Panels → Markdown Import…**.

= Giving it your images =

The browser cannot read files next to your Markdown file unless you hand them over. In the import dialog choose the Markdown file together with its images, or choose the folder that contains them, or a ZIP file or a TextPack (`.textpack`, which PurplePlatypus exports). Image paths such as `images/a.png` and `../shared/b.svg` are resolved relative to the Markdown file. Images linked from other websites are downloaded too, unless you untick that option.

= Importing many files and linking them =

Go to **Tools → Markdown Bulk Import** and drop the folder that holds the Markdown files and their images on the page, or choose that folder, several files, a ZIP file or a TextPack. Some browsers, such as DuckDuckGo, cannot choose a folder with the button; dropping it works in all of them. Each file is stored with a path that starts with the project folder's name: the folder you chose, the folder inside a ZIP file that holds everything, or else the ZIP file's name. So `project1/index.md` and `project2/index.md` are two posts. You can change the project folder name before importing, for example to the old name of a folder you renamed. In the block editor's import dialog, the same path is shown under "Path in the project" and can be edited there; a single file chosen on its own has just its name. A file whose path was imported before matches that post: tick "Replace its Markdown" to update it (it keeps its title, slug and status), or untick it to skip the file.

Once all files are in, links from one file to another are filled in with the address of the page made from that file. The report lists links that match no file, with a picker to choose a post or page for each. Importing the missing file later fills those links in on its own. In the block editor, the import dialog and the Markdown sidebar list the same links.

From the command line: `wp ppmd import ./notes --user=admin` (add `--prefix=<project folder name>`, `--post-type=page`, `--skip-existing`, `--no-remote` or `--dry-run`), and `wp ppmd links --broken` to list links that match no file.

== Installation ==

1. Copy the `purpleplatypus-markdown-importer` folder to `wp-content/plugins/`, or upload the zip under Plugins, Add New.
2. Activate the plugin.
3. Open a post and click the Markdown icon in the top bar.

== Frequently Asked Questions ==

= Who can import? =

Users who can edit the post and upload files (the `upload_files` capability: Author and above by default).

= Can I put raw HTML in the Markdown? =

Only users with the `unfiltered_html` capability (Administrators and Editors on a single site). For everyone else raw HTML is removed, and the generated HTML is filtered with the same allowed tags WordPress uses for post content.

= What happens if I edit the post content directly? =

The Markdown is the source of truth. Each time you save, the content is generated again from it, so changes made to the generated HTML are replaced. Change the Markdown instead (Edit Markdown in the sidebar).

= Why do shortcodes, curly quotes and smilies not work in imported posts? =

For posts that have imported Markdown, WordPress's text formatting filters (`wptexturize`, `wpautop`, smilies and shortcodes) are switched off, so the stored HTML is served as written and formulas and code are not altered. Other posts are not affected.

= Two posts use the same picture. Is it stored twice? =

No. Images are compared by content, not by name. When an import finds a file whose bytes match an image already imported for any post, it uses that image. A shared image stays in the folder of the post that first imported it, and it is not moved when either post's slug changes, because both pages point at it.

= Where do the images go if the post has no slug yet? =

A draft without a slug uses the slug chosen in the import dialog. When the post gets its final slug (when you set it or publish), the images move to a folder with that name. Old image addresses stop working after a move, so pages elsewhere that link to the old address need updating. Only images that were imported for the post, and that no other post uses, are moved.

= Why is there only one file per image? =

WordPress normally also writes 150, 300 and 768 pixel copies of every PNG and JPG. The generated page does not use them, so the plugin switches that off for its own uploads. To get them back, add `add_filter( 'ppmd_generate_image_sizes', '__return_true' );`.

= A heading at the top of my Markdown is missing from the page. =

A level-1 heading at the very start that has the same text as the post title is left out. Turn off "Leave out a first heading that repeats the title" in the Markdown sidebar to show it. The Markdown itself is never changed.

= How do I regenerate all pages after a plugin update? =

Pages made by an older version are marked in the sidebar. Run `wp ppmd rerender --outdated --user=<administrator>` to regenerate them all. Without `--user`, raw HTML is removed because no user is signed in.

= Does uninstalling remove my data? =

No. Deleting the plugin leaves posts, Markdown sources, image lists and Media Library files in place. To remove the plugin's post meta on deletion, add `define( 'PPMD_DELETE_DATA_ON_UNINSTALL', true );` to `wp-config.php` first. Uploaded images always stay in the Media Library.

= Filters =

* `ppmd_max_source_bytes` (default 5 MB), `ppmd_max_image_bytes` (default 20 MB or the server's upload limit)
* `ppmd_allow_remote_images` (default true)
* `ppmd_generate_image_sizes` (default false)
* `ppmd_post_types` (default `post`, `page`)

== Screenshots ==

1. A post made from imported Markdown in the block editor, with the Markdown sidebar: edit, re-import, preview or download the Markdown.
2. The import dialog: front matter values to copy into the post, and the images that will be uploaded to the Media Library.
3. Editing the stored Markdown with a live preview of the page.
4. The Preview dialog: the page as it will be saved, with math typeset by MathJax, a Mermaid diagram and highlighted code.
5. On the published page, right-click (Control-click on a Mac) an image or diagram to open it in the lightbox, with zoom and a Download button.

== External services ==

The plugin contacts other websites only in these two cases:

* **GitHub emoji images.** GitHub's own shortcodes that have no emoji character, such as `:shipit:` and `:octocat:`, are shown as images loaded from GitHub (`github.githubassets.com`). When a post uses one, each visitor's browser requests the image from GitHub, which receives the visitor's IP address and browser details. Posts without such shortcodes make no requests to GitHub. Standard emoji are characters and load nothing. GitHub [terms of service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) and [privacy statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).
* **Images linked from other websites.** When an editor imports Markdown that links an image by web address (`https://...`), the site downloads that image once, from the address in the Markdown, and stores it in the Media Library. This happens only during an import, only for addresses written in the imported Markdown, and only when "Download images linked from other websites" is ticked in the import dialog. Which site is contacted, and its terms, depend on the address. Turn this off for the whole site with `add_filter( 'ppmd_allow_remote_images', '__return_false' );`.

highlight.js, MathJax and Mermaid are included in the plugin and loaded from your own site, never from a CDN. This includes the parts of MathJax it loads only when needed: TeX extensions such as `\color`, `\cancel` and `\ce`, and the accessibility explorer with its speech data.

== Source code ==

The editor script `build/index.js` is compiled from the files in `src-js/`, which are included in the plugin. To rebuild it, run `npm install` and `npm run build` in the plugin folder (see `package.json`). The PHP libraries in `vendor-prefixed/` are readable PHP, copied from Composer packages with their namespaces changed by Strauss (see `composer.json`).

The bundled JavaScript libraries are the minified releases published by their projects; their source is available here:

* highlight.js: https://github.com/highlightjs/highlight.js
* MathJax: https://github.com/mathjax/MathJax-src
* Mermaid: https://github.com/mermaid-js/mermaid
* fflate (compiled into `build/index.js`): https://github.com/101arrowz/fflate

== Third-party software ==

Bundled in the plugin:

* league/commonmark 2.10 (BSD-3-Clause), with league/config, dflydev/dot-access-data, nette/schema, nette/utils, psr/event-dispatcher, symfony/yaml 7.4, symfony/polyfill-*, symfony/deprecation-contracts (MIT or BSD-3-Clause). Namespaced under `PPMD\Vendor\`.
* enshrined/svg-sanitize 1.1.1 (GPL-2.0-or-later)
* highlight.js 11.11.1 (BSD-3-Clause)
* Mermaid 11.16.1 (MIT)
* MathJax 3.2.2 (Apache-2.0), with its TeX extensions, MathML input, accessibility modules and speech-rule-engine data
* gemoji emoji names (MIT)
* fflate 0.8.4 (MIT), compiled into the editor script

== Changelog ==

= 1.0.9 =
* Front matter can set the post author: `author: jane`, matched to a user by login, then email address, then display name. The import dialog offers it as a value to copy into the post, and new posts from bulk imports, folder imports and WP-CLI get that author. It needs permission to edit other people's posts; a name that matches no single user is skipped with a note.

= 1.0.8 =
* Front matter can set the featured image: `featured_image: images/cover.png` (or `image:`), a path relative to the Markdown file. The image is uploaded with the page's other images. The import dialog offers it as a value to copy into the post. Bulk imports, folder imports and WP-CLI set it only on posts that have no featured image.

= 1.0.7 =
* Raw HTML in Markdown: the `href` of an `<a>` that points at another Markdown file now links to the page made from that file, and the `src` of an `<img>` is uploaded and points at the Media Library copy, as for Markdown links and images. This applies to users who may post unfiltered HTML. Pages are marked as made by an older version; save them, or run `wp ppmd rerender --outdated`, to regenerate them.

= 1.0.6 =
* Images are at most three quarters of the text width, as in PurplePlatypus (images in a row of figures still fill their share).
* Fixed: an image with only a height, such as `![tux](linux.svg){height=14}`, showed at its full size, because the stylesheet's `height: auto` overrode the height. The height is now set in the image's style as well. Pages are marked as made by an older version; save them, or run `wp ppmd rerender --outdated`, to regenerate them.
* Faster saving and deleting on sites with many imported posts: only posts with a link to the changed post's file are generated again, and deleting media or other content no longer regenerates imported posts.
* Fixed: SVG files exported by Adobe Illustrator, which declare their namespaces as entities in the DOCTYPE, were rejected with "The SVG could not be read safely." Plain-text entities are now expanded before the SVG is sanitized; any other entity declaration is still rejected.

= 1.0.5 =
* Bulk import: drop the project folder (or a ZIP file or files) on the page. Some browsers, such as DuckDuckGo, cannot choose a folder with the folder button.

= 1.0.4 =
* Tools → Markdown Bulk Import: import a folder, several files, a ZIP file or a TextPack at once. Each file becomes a draft post or page, stored under a path that starts with the project folder name; files imported before can be replaced or skipped, one by one.
* Links to other Markdown files point at the pages made from those files, and follow their slugs. Links that match no file are flagged in the import dialog, the sidebar and the bulk import report, where a post or page can be chosen for each.
* WP-CLI: `wp ppmd import` and `wp ppmd links`.

= 1.0.3 =
* Fixed: choosing several files at once with "Add image files…" (and the other file buttons) could do nothing, because the browser discarded the file picker while its dialog was open. All chosen files are now added.
* If adding files fails, the import dialog shows an error message instead of doing nothing.

= 1.0.2 =
* Import dialog: "Add image files…" can be used as often as needed. Each time, the image list shows which images now match and which file each will be uploaded from, a message says how many of the added files match, and added files that match no image are listed. Markdown files in the selection are ignored instead of replacing the import.

= 1.0.1 =
* GIF (including animated GIFs) and WebP images can be imported, in addition to PNG, JPG and SVG.

= 1.0.0 =
* First public release.
* Import Markdown files into posts and pages from the block editor, together with their images: chosen files, a folder, a ZIP file or a TextPack. Front matter can fill the title, slug, excerpt, date, tags and categories.
* The Markdown is stored as written and kept in post revisions. Edit it in WordPress with a live preview, re-import a new version, or download it. The page is generated when the post is saved and served as stored HTML.
* PurplePlatypus-flavored Markdown: GitHub tables, task lists, footnotes and alerts, `++insert++`, `~sub~` and `^sup^`, emoji shortcodes, math with MathJax, Mermaid diagrams, highlighted code (including Codegen and CPUSim64), image sizes, captions and rows of images.
* PNG, JPG, GIF, WebP and SVG images are uploaded once to a folder named after the post's slug, reused across posts, and moved when the slug changes. SVG files are sanitized.
* Right-click (Control-click on a Mac) an image or diagram to open it in a lightbox with zoom and a Download button.
* A first heading that repeats the post title is left out of the page (can be switched off).
* All libraries are bundled; nothing is loaded from a CDN.
* WP-CLI command `wp ppmd rerender` regenerates pages after an update.

== Upgrade Notice ==

= 1.0.9 =
Front matter can set the post author (`author: jane`, matched by login, email or display name) and, since 1.0.8, the featured image (`featured_image: images/cover.png`). No pages need to be regenerated.

= 1.0.8 =
Front matter can set the featured image (`featured_image: images/cover.png`, a path relative to the Markdown file). No pages need to be regenerated.

= 1.0.7 =
Links and images written as raw HTML (`<a href="other.md">`, `<img src="a.png">`) now point at the imported pages and uploaded images. Regenerate pages with `wp ppmd rerender --outdated` or by saving them.

= 1.0.6 =
Images with only a height and Adobe Illustrator SVGs import correctly; images are at most 75% of the text width, as in PurplePlatypus. Regenerate pages with `wp ppmd rerender --outdated` or by saving them.

= 1.0.5 =
Bulk import: drop the project folder on the page, for browsers whose folder button cannot choose a folder.

= 1.0.4 =
Adds bulk import of many Markdown files, links between imported files, and WP-CLI import.

= 1.0.3 =
Fixes adding several image files at once in the import dialog.

= 1.0.2 =
Clearer "Add image files…" in the import dialog.

= 1.0.1 =
Adds GIF and WebP images.

= 1.0.0 =
First public release.
