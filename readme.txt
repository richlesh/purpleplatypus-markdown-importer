=== PurplePlatypus Markdown Importer ===
Contributors: glowingcat
Tags: markdown, import, mermaid, mathjax, gfm
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import PurplePlatypus-flavored Markdown files into posts and pages. The Markdown is kept as written, converted to HTML when you save, and served from the stored HTML.

== Description ==

Write in PurplePlatypus (or any editor that produces GitHub-flavored Markdown), then import the file into a post from the block editor.

* **Markdown is stored as is** in post meta, so you can edit it in WordPress, download it, or replace it with a newer version of the file. Post revisions keep earlier versions.
* **HTML is generated when you save**, from the Markdown, and stored in the post content. Visitors get the stored HTML. Nothing is converted on page views.
* **Preview before you save**, in the import dialog and while editing.
* **Images are uploaded to the Media Library**, in a folder named after the post slug (`uploads/my-post/`). PNG, JPG and SVG are supported. Each image is stored once: it is used wherever the Markdown refers to it, a file that is already in the Media Library from another import is reused instead of copied, and WordPress does not make resized copies. So a PNG and an SVG are two files, however many posts use them. The Markdown keeps its original image paths; only the generated HTML points at the uploaded copies.
* **The images follow the slug.** If the slug changes, the images move to the new folder and the page is generated again with their new addresses.
* **A first `# Title` heading that repeats the post title is left out** of the page, because the theme shows the title already. A switch in the sidebar turns this off.

= Supported Markdown =

* CommonMark with GitHub-flavored tables, task lists, strikethrough, autolinks and footnotes
* YAML front matter (title, slug, description or excerpt, date, tags, categories)
* `++inserted++`, `~subscript~`, `^superscript^`
* GitHub-style alerts: `> [!NOTE]`, `[!TIP]`, `[!IMPORTANT]`, `[!WARNING]`, `[!CAUTION]`
* Emoji shortcodes such as `:tada:`, using the gemoji names
* Math: `$inline$`, `\(inline\)`, `$$display$$`, `\[display\]`, with the Pandoc rule for `$` so prices stay text. Write `\$` for a literal dollar sign.
* Fenced code with syntax highlighting (highlight.js, including Codegen and CPUSim64)
* Mermaid diagrams in `mermaid` code blocks
* Images with `{width=50%}` or `{height=100}` attributes, captions from the alt text, and rows of images side by side
* Right-click (Control-click on a Mac) an image or Mermaid diagram on the page to enlarge it, with zoom, drag to pan and fit to window

= Where the buttons are =

Open a post or page in the block editor. The **Markdown** icon in the top bar opens a sidebar with Import, Edit Markdown, Preview and Download. The same import dialog is under the three-dot menu as **Markdown Import…**.

= Giving it your images =

The browser cannot read files next to your Markdown file unless you hand them over. In the import dialog choose the Markdown file together with its images, or choose the folder that contains them, or a ZIP file or a TextPack (`.textpack`, which PurplePlatypus exports). Image paths such as `images/a.png` and `../shared/b.svg` are resolved relative to the Markdown file. Images linked from other websites are downloaded too, unless you untick that option.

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

== Third-party software ==

Bundled in the plugin:

* league/commonmark 2.10 (BSD-3-Clause), with league/config, dflydev/dot-access-data, nette/schema, nette/utils, psr/event-dispatcher, symfony/yaml 7.4, symfony/polyfill-*, symfony/deprecation-contracts (MIT or BSD-3-Clause). Namespaced under `PPMD\Vendor\`.
* enshrined/svg-sanitize 1.1.1 (GPL-2.0-or-later)
* highlight.js 11.11.1 (BSD-3-Clause)
* Mermaid 11.16.1 (MIT)
* MathJax 4.0.6 (Apache-2.0)
* gemoji emoji names (MIT)
* fflate (MIT), compiled into the editor script

== Changelog ==

= 0.1.2 =
* Lightbox: right-click (Control-click on a Mac) an image or Mermaid diagram on the page or in the Preview dialog to enlarge it, as in PurplePlatypus.

= 0.1.1 =
* Images in a row with percentage widths were shrunk twice; they now get their width once and the row stays on one line.
* Images with alt text shown wider than 128px get a caption anywhere in the page (in text, lists and tables), as in PurplePlatypus. Captions of small images in a row are hidden.
* The preview in the block editor fills the editor width and shows the whole page; the Preview dialog has one scrollbar.
* Saving right after editing the Markdown no longer leaves the post marked as unsaved.
* Each image is stored once and reused across posts; images move with the post's slug; a first heading that repeats the title is left out.

= 0.1.0 =
* First version.
