# Webeasy

## Deploy the shared PHP site

Ask Copilot to deploy the shared PHP site; it will ask for any missing details
in chat. To deploy directly, install the locked PHP dependencies and package
the website assets:

```sh
composer install --working-dir=api --no-dev --no-interaction
npm run package:website
```

Use an SSH alias or `user@host` and a dedicated
absolute install directory outside any existing web document root. The SSH
client uses your local SSH config and agent and requires an already trusted host
key. The host needs Linux tools and PHP 8.3+ with `dom`, `intl`, `mbstring`, PDO,
and the chosen database driver. Composer runs locally; archives include its
dependencies and do not contain or execute a renderer binary. Use the same-host
Apache setup below for the public site and API. An API-only hostname can instead
use `<install-dir>/current/api/public` as its document root. Use the same
operating-system account for PHP and SSH,
or arrange equivalent restricted access. Nothing in this tool configures the
web server.

**Save and publish** validates and commits the edited project to the shared
database. Stale saves are rejected so one collaborator cannot overwrite another's
changes. Public requests use the saved database directly, including successful
customization imports and restores. Preview and Export do not change it.
HTML is rendered on demand and cached privately under `state/render-cache/`
(`var/render-cache/` for a manual archive by default). A cached page is reusable
after an edit if its content, navigation, and the templates it uses are unchanged.
There is no generated site tree or separate render-input snapshot.

For the standalone browser editor, serve `website/dist` on a trusted HTTPS
origin and open `editor.html`. For a separate API origin, set
`WEBEASY_EDITOR_ORIGIN` in the API's PHP environment to the exact editor origin
(for example `https://editor.example.com`, without a trailing slash). With
Apache CGI you can use `SetEnv WEBEASY_EDITOR_ORIGIN https://editor.example.com`
where `mod_env` is enabled. Enter the Webeasy API URL and sign in. Browser drafts
and tokens stay in the tab's memory; previews do not save or publish drafts.
Use the page selector above the preview to navigate between rendered pages.
Preview uses the bundled stylesheet and may display only already published
media from the selected server; scripts in templates do not run in the preview.

By default the deployment keeps SQLite in `<install-dir>/state`, preserved on
redeploy. To use another database, save its settings locally before deploying:

```sh
python3 scripts/deploy_php.py configure-db --project NAME \
  --db-dsn 'pgsql:host=db.example;port=5432;dbname=webeasy;sslmode=require' \
  --db-user webeasy --db-password-stdin < /path/to/private-password-file
```

Use `--db-dsn sqlite` for the default SQLite location, or `mysql:` for
MySQL/MariaDB. Saved database settings are private
per-project files (`0600`). The next SSH deploy sends them in its private
upload and tests them before activating the new release. The PHP API and CLI
then use the same settings. Changing databases does not migrate existing data;
back up and restore it separately. Older retained releases can still contain
their old credentials, so keep the install directory private and retire old
releases after credential rotation. Downloadable archives contain no database
secrets; for a manual deployment configure `WEBEASY_DSN`, `WEBEASY_DB_USER`,
and `WEBEASY_DB_PASSWORD` in the PHP environment instead.

Create the first administrator on the server with
`php <install-dir>/current/api/manage.php account USER admin` and supply the
password on stdin.

Save and deploy to an SSH target:

```sh
python3 scripts/deploy_php.py configure-ssh --project NAME \
  --host user@host --install-dir /home/user/webeasy
python3 scripts/deploy_php.py deploy --project NAME
```

Previously saved targets still work. Targets are stored per project under
`~/.config/webeasy-php/projects/` (or `$XDG_CONFIG_HOME`) without passwords or keys.
`configure-imap --project NAME --imap-host HOST --imap-user USER --imap-password-stdin`
saves mailbox credentials in a separate owner-only `NAME.imap.json` file in
that directory. Supply the password privately on stdin. The file is local only:
it is not uploaded, archived, or used by the PHP site.

Deployment does not set up or change S3 backups. For a manual installation,
create an archive without database credentials:

```sh
python3 scripts/deploy_php.py archive --project NAME --output webeasy-php.tar.gz
```

### Serve the site and `/api/` on Apache shared hosting

Use a dedicated site document root (such as `public_html`) with PHP enabled.
Apache 2.4 must permit `mod_rewrite`, `.htaccess` overrides for `FileInfo` and
the listed `Options`, and symlinks to your own files. No new hostname or
virtual-host configuration is needed.

After the SSH deploy, copy **only** `<install-dir>/current/deploy/apache/.htaccess`
and `index.php` into the existing document root. Back up any existing `.htaccess`
and `index.php` before replacing them; these rules reserve the root for Webeasy.
Set `$install` in `index.php` to the private install directory outside the document
root. For a manual archive install, set `$app = $install;` in the front controller.
When upgrading the old Apache setup, remove `webeasy-api.php` and the
`webeasy-published` symlink from the public directory after cutover. The PHP
front controller handles both pages and the API; no public symlink is needed.
The public site is at
`https://example.com/`; enter `https://example.com/api/` as the server address in
the app. To check routing before signing in, `/api/contact.json` should return
JSON and `/api/project` should return HTTP 401. Reserve `/api/` for the API
rather than a page slug.

### Update templates and assets from local files

Save the project's SSH target with `configure-ssh` and deploy the current PHP version
first. Edit a local folder with `webeasy_templates/templates/`,
`webeasy_templates/components/`, and `assets/`, using the same filenames as
the app's customization export. Then run:

```sh
python3 scripts/deploy_php.py customize --project NAME --directory ./customization
```

This replaces the complete shared override batch in one transaction. Both
`webeasy_templates/` and `assets/` must be present; files omitted from the
batch no longer override the bundled defaults. To clear all overrides, pass
both directories empty. The command does not redeploy the application or change
backup settings. Public requests use the committed overrides immediately.

### Manage users

Sign in as an admin and open **Users** to list accounts, change their roles, or
remove their access. To invite an editor or viewer, enter a username, select a role, and tap
**Create invitation**. Show the QR code in person or send the link with your
preferred messaging app. The recipient opens **Accept an invitation** in
Webeasy, scans the QR code (or selects its picture), or pastes the complete
link. The invitation supplies the HTTPS server address; the recipient chooses
their own password and is signed in. Each invitation works once and expires
after 24 hours. Anyone with an unused invitation can claim it, so share it
privately.

### Schedule S3 backups

After deploying over SSH, run `python3 scripts/deploy_php.py setup-backups --project NAME`.
Deploying or creating an archive does not create IAM resources or change the
backup schedule. Backup setup uses your active AWS CLI v2 profile
and region
(`us-east-1` if no region is set), creates or reuses a private Webeasy bucket
in that account and region, and assigns a prefix based only on the project name.
It schedules backups at **03:15 server time**. On the managed bucket, the
project's existing and future backups expire after **14 days**. Setup preserves
other lifecycle rules. If you enable bucket versioning, configure noncurrent
version expiration separately to remove old backup data.
To use a named profile, sign in with `aws sso login --profile PROFILE` and
run `AWS_PROFILE=PROFILE python3 scripts/deploy_php.py setup-backups --project NAME`.

To use your own bucket, pass `--bucket NAME` to `setup-backups`. The bucket must
already exist in the active account and region and have all four S3 Block
Public Access settings enabled.
The installer verifies the bucket (`s3:ListBucket` and
`s3:GetBucketPublicAccessBlock`) without changing its settings. Configure backup
expiration yourself on a bucket supplied with `--bucket`.

Use `--project NAME` to store backups under `webeasy/backups/NAME/`. The default
project is `webeasy_php`.
Moving servers does not change the prefix. Deployments of the same project to
the same bucket share that prefix; use different project names to separate them.
Older backups under SSH-derived prefixes are not moved or deleted.

The installer creates a dedicated IAM user under `/webeasy-backup/`, with
`s3:PutObject` only under the deployment's prefix
over HTTPS with SSE-S3. It installs the user's access key over SSH into a `0600`
file in `state/`. It does not copy your local AWS credentials to the server.
The local identity needs `s3:ListBucket`, `s3:CreateBucket`, and
`s3:PutBucketPublicAccessBlock`, `s3:GetLifecycleConfiguration`, and
`s3:PutLifecycleConfiguration` for the managed bucket, plus `iam:GetUser`,
`iam:ListUserTags`, `iam:CreateUser`,
`iam:TagUser`, `iam:PutUserPolicy`, `iam:ListAccessKeys`, `iam:CreateAccessKey`,
and `iam:DeleteAccessKey` (rollback), scoped to the deployment users. The
remote host needs PHP CLI with SimpleXML, the bundled AWS SDK, outbound HTTPS
to S3, and permission to edit the SSH user's crontab. AWS CLI v2 is only needed
on the local provisioning machine, not on the host.

Running `setup-backups` again for the same target reuses the installed
active key and replaces only this deployment's cron entry. No SSH or no local AWS session
means no new IAM user or cron entry; existing backups stay unchanged.
Changing the SSH target, project, bucket, AWS account, or region creates a new identity: revoke the
old key when the new schedule works. Test the job with
`/bin/sh <install-dir>/state/backup-job` and verify a restore before relying on
it. To disable backups, remove its marked `webeasy-backup` line with
`crontab -e` and revoke its IAM key.

## Shared PHP site: support and account deletion

Set a public support email and HTTPS privacy policy URL:

```sh
python3 scripts/deploy_php.py configure-contact --project NAME \
  --support-email support@example.com --privacy-url https://example.com/privacy
```

Omitted fields are cleared. Run `configure-contact` with neither option to clear both.
Settings are saved per project. SSH deployments and newly downloaded archives
include them. The support email appears in the native apps and on the API's
public `/contact` page; the optional site policy URL appears on that public page.
Use a public support address, not a private deployment contact or credentials.

The iOS and Android apps include a **Privacy policy** that can be read offline
before signing in and from Settings. It opens inside the app.

In either app, open **Settings > Shared site > Delete account** (the action is
beside **Sign out** on Android). Deletion removes the login and revokes every
session. Shared site content is managed by the site, not tied to individual user
accounts, and is not removed or unpublished. If the last admin deletes their
account, the operator can create a new admin with `php api/manage.php account
USERNAME admin` and supply the password on stdin.

## Shared PHP site: S3 backups

Run the backup on the PHP server against the initialized site, with the same
`WEBEASY_DSN`, `WEBEASY_DB_USER`, `WEBEASY_DB_PASSWORD`, and `WEBEASY_DATA_DIR`
settings as the API (as applicable). It requires PHP CLI with the matching PDO
driver, SimpleXML, and the bundled AWS SDK for PHP. Use the SDK credential
chain, preferably a short-lived workload role.

```sh
WEBEASY_S3_BUCKET=your-private-backup-bucket \
WEBEASY_S3_PREFIX=webeasy/backups \
AWS_DEFAULT_REGION=eu-north-1 \
php api/backup-s3.php
```

Set the region to the bucket's region. Each run uploads one checksummed JSON
snapshot under a unique UTC-dated key, encrypted with SSE-S3 over HTTPS. Use an
S3 general purpose bucket with Block Public Access on and grant the backup role
only `s3:PutObject` on the configured object prefix. A bucket policy that requires
SSE-KMS will reject these uploads. Use a separate restore role with `s3:GetObject`.
Keep the S3 access logs and CloudTrail data events in protected, encrypted
destinations and monitor S3 errors and job failures. Set a lifecycle expiration
policy based on how long you need to recover older versions. S3 storage,
requests, retrieval, transfer, and optional logging can incur charges.

Schedule the same command with cron or a systemd timer using absolute paths
and the same environment. It prints the object URI only on success and exits
nonzero on failure. A concurrent site edit aborts the snapshot; retry the job.
The snapshot contains site content, custom templates and assets, the saved
published snapshot, media, and user accounts (usernames, roles, and password
hashes, never plaintext passwords). It does **not** contain sessions or
invitations. Treat the snapshots as sensitive and restrict who can download
them. Backups are managed on the server, not in the app.
The CLI holds the JSON in memory and stages the upload in a temporary file;
size the PHP memory limit and local temporary storage accordingly.

To check or restore a backup, download it to a private directory and target an
initialized test database first. `restore-site` replaces the configured site's
content in one transaction; public requests immediately use the restored content. Add
`--accounts` to replace all existing accounts with the backed-up accounts in
the same transaction and revoke existing sessions and pending invitations.
Account restores skip deletions recorded in the target database or the backup.
Older backups can still contain deleted account data. For disaster recovery
onto a fresh database, restore account data only from a snapshot that includes
the latest deletion history; otherwise, restore content alone and recreate the
accounts you need. Pause API traffic during an account restore. Without that
flag, accounts are left alone. Existing backups that predate
account support can only restore content. For a local backup without AWS, use
`php api/backup-s3.php --stdout` and redirect to a private file.

```sh
umask 077
aws s3 cp --checksum-mode ENABLED 's3://your-private-backup-bucket/webeasy/backups/<key>' ./backup.json
php api/manage.php restore-site ./backup.json
```

One native iOS app and one native Android app for a phone-based webpage editor.
Both apps use native SwiftUI/Jetpack Compose navigation, lists, metadata fields,
date pickers, and section/aside/subpage controls. Only rich-text content fields
and website previews use WebView. Content editing opens a full-screen WebView
with persistent image/video actions and a horizontally scrollable formatting bar.
Select text to toggle inline marks, or set a mark at the caret before typing.
Pages and subpages have a native **Page layout** picker: Simple page, Landing page,
or Reading page. Layouts are defined in the Rsbuild catalog and bundled into the
apps after building. Both apps support phone photo/video pickers and static-site
export. Saving publishes through the shared server. Template and website asset
customization and backups are managed outside the apps.

**Settings** contains the Simple/Advanced mode selector.
The native apps and rich-text controls support English and Norwegian Bokmål,
following the device/app language with English fallback. Android also advertises
both choices in the system's per-app language settings. Interface translations
come from `shared/ui-nb.json`; `npm run package:website` generates native resources.
Project content and customized templates are never automatically translated.
Links use a native full-screen form like image details, with page selection,
URL and text fields, and Remove link inside the edit view.
Android uses a native bottom navigation bar on phones and a left navigation rail
on tablets (smallest window width at least 600dp), with matching outline symbols
for Pages, News, Settings, Changes, and the admin-only Users tab. Navigation stays out of pushed
editing screens; normal Back navigation and unsaved-change prompts are preserved.
Pages and News can be filtered by title and by **Created** or **Last updated**.
Use the calendar to match a day or an entire month, and optionally select a
time to match a specific minute in your device's local time. Existing items
have no creation timestamp; their last-updated timestamp starts with their first saved edit.
The editable publication date is separate and does not affect these filters.
The apps default to **Simple** mode and remember the choice on the device.
Simple hides sections and covers; asides and subpages remain available.
Switching modes never deletes hidden content. **Advanced** exposes every option.
Simple image dialogs default to a 400-pixel maximum width and JPEG quality 85%;
these are editable defaults, not forced values. Advanced starts with both unset.

News has separate **Short content** and **Long content** fields. Short content
supports only paragraphs, inline formatting, and links, with no headings, lists,
quotes, images, or videos. It supplies the latest-news summaries; long content
supplies the full story and supports normal rich text. Existing short-field
markup is copied into the new long field when migrating, preserving old media.
The rich-text toolbar bundles Prosango's actual SVG icons for bold, italic,
emphasis, strike, underline, lists, links, images, and video, with accessible labels; unmatched controls retain
text labels.

Advanced mode offers optional covers for pages, subpages, and news. Covers
appear below the title and on news summaries, require an original and final
width of at least 1200 pixels, and support optional resizing/JPEG quality.
Removing a cover clears its reference without deleting the imported media.

## Structure

```text
apps/ios/       SwiftUI app, generated with XcodeGen (iOS 17+)
apps/android/   Kotlin / Jetpack Compose app (Android 8+)
website/        Independently built website HTML, CSS, JavaScript, and media
scripts/        Packaging and integration tests
api/            Shared PHP API, renderer, and publication
shared/         SQLite schema and C reference renderer for the catalog build
```

The native tooling follows `../blakken-project`, without its backend dependencies
or restaurant-specific apps. The website uses Rsbuild and reuses
the reference project's Every Layout CSS primitives.

## Website build and preview

Requires Node.js 22+, npm, Emscripten 4.0.20 (`emcc`), a host C compiler (`cc`),
and Python 3 for the publisher tests. Set `EMCC` to the compiler path if it is not
on `PATH`. CI installs the pinned WebAssembly toolchain.

```sh
npm ci
npm test
npm run package:website
npm run dev --workspace website
```

Open `http://127.0.0.1:4173` for the template gallery and component showcase.
Open `/editor.html` for the browser editor preview, `/home.html` for the generated
example homepage, `/about/team/` for a subpage, and `/news/` for the latest news.
The standalone `/field.html` page is the full-screen rich-text editor opened from
native forms; it does not edit metadata or navigation. Browser edits are deliberately in-memory only; persistent storage is native SQLite
in the installed phone apps, not browser `localStorage`.
The Rsbuild development server also serves `/provision.html`, the hosting QR setup
tool. CSS/JS changes hot-reload; catalog/template/component/media changes reload
their generated examples.
`npm run build` builds only `website/dist`. `npm run package:website` also copies
the complete output into both apps. Generated output is ignored by Git.
Development example pages live separately in `website/.preview`, so building an
app does not remove the running development server's QR page.

## Define templates and components

Register each template in `website/src/catalog.json` with a unique ID, title,
description, `templates/<id>.html` source path, and `example` data. Its `blocks`
array names the components included in that example. Register each insertable
component in the same catalog with a `components/<id>.html` file and example data.
Every registered item automatically gets a web example page.
Builds fail for missing fields, files, example media, or unknown components.

Components are ready-made, specific content blocks (text sections, captioned
images, video players, callouts), not a generic layout builder. Every Layout
primitives are internal CSS implementation details: no stack/grid/cluster
components or CSS controls are exposed in the editor.

The C reference engine is Mustach 1.2.10 (0BSD) with cJSON 1.7.19 (MIT), Lexbor 2.5.0
(Apache-2.0 HTML5/URL parsing) and utf8proc 2.10.0 (MIT/Unicode normalization), vendored under
`shared/renderer/vendor/` with their original notices. Builds also package
`renderer-licenses.txt` with the website assets. The Node catalog build runs the
reference engine as WebAssembly. Live previews, export and publication use PHP,
with MensBeam's HTML5 parser and Rowbot's WHATWG URL parser. Neither engine
loads template files at render time or evaluates executable template code.
The pinned dependency sources and platform choices are recorded in
`shared/renderer/html-dependencies.json`. HTML parsing is limited to 2 MiB per
field, 100,000 tokens/nodes and depth 128; invalid UTF-8 or resource failures
return errors, never unsanitized fallback. Embedded NUL characters are rejected
rather than silently truncating cJSON strings. HTML attribute escaping may become
stricter while preserving the same parsed value.

Use `{{field}}` for escaped text/attributes, `{{#items}}...{{/items}}` for loops
or conditions, `{{^items}}...{{/items}}` for empty/false cases, and `{{>name}}` for
catalog partials. Dotted names access nested data. Raw interpolation is restricted
to `{{{html}}}` (sanitized rich text), `{{{content}}}` (composed content), and
`{{{navigation}}}` (composed navigation). Plain text such as titles cannot bypass
escaping. Unknown fields/partials, malformed sections, oversized output and
excessive nesting fail the whole render instead of producing a partial website.

Page/news layouts receive structured `sections`, `asides`, `cover`, `children`
(page links), and `html`, alongside their title/date metadata. Sections expose
`heading`, `headingId`, `subheading`, `html`, and `asides`. Covers expose `src`
and `alt`. News listings expose `items` (latest three) and `allItems` (all sorted
summaries), each with `href`, title, date, rich `html`, and an optional cover.
The master also receives `page` or `news` data, `menu`, `homeHref`, current/active
states, `title`, and `baseHref`.

The `site-header`, `navigation-item`, `breadcrumbs`, `subpage-navigation`,
`subpage-item`, `page-content`, `body`, `main-content`, `with-asides`, `section`,
`section-content`, `aside`, `aside-content`, `cover-image`, `rich-content`, `news-list`, `news-summary`, `news-empty`,
and `site-footer` partials own the published markup. Existing `{{{content}}}`
and `{{{navigation}}}` layouts continue working; new layouts can instead loop
over structured data and compose partials directly. A content slot is no longer
mandatory. The footer is empty until customized.

Templates are trusted code from your bundle or your own hosting. Keep the master
template's base URL, local stylesheet/script references and Content Security
Policy unless you deliberately want to change those behaviors.
Add your styles and scripts in `website/src/site.css` and `site.js`, and bundled
media in `website/src/assets/`. Example media paths are relative to the site root.
The video example deliberately has a poster but no clip; it is a placeholder
until a project supplies video media.

Owned sections have an optional plain-text subheading. Their header contains
the heading and optional paragraph together; `aria-labelledby` links the section
to the heading's generated ID. IDs follow Prosango's normalized 25-character
slugs, with per-document collisions numbered `-1`, `-2`, and so on.

The generated `catalog.json` includes HTML source, example data, and preview paths
for both native clients and future editing/generation code. All previews use the
same bundled CSS/JS and media, with no CDN dependencies.

Native save, preview and export send project JSON to the shared PHP API. The
server validates and normalizes the project, sanitizes rich HTML, prepares routes
and template contexts, renders HTML and collects media references. Publication
runs the same pipeline for validation before committing the edited project.
The helper WebView remains for utilities such as change comparisons and
invitation QR generation on Android; rich editing and website display also
still use WebViews.

The commented implementation is split by responsibility:

```text
api/Application.php: renderProject()
  -> ProjectRenderer.php: validate project, prepare routes and collect media
     -> RichText.php: HTML sanitization, link/media rules, Unicode heading IDs
     -> TemplateRenderer.php: expand compositions and render Mustache templates
  -> Publication.php (publish) or authenticated POST /render (preview/export)
```

`npm run build:renderer` rebuilds the ignored build-time WebAssembly module after
C changes. To compare the implementations, build the test reference with
`node scripts/build-php-renderer.mjs`, then run
`python3 -m unittest discover -s scripts -p 'test_php*.py'`.

## iOS

On macOS, install Xcode and XcodeGen, then:

```sh
npm ci
npm run package:website
cd apps/ios
xcodegen generate
open Webeasy.xcodeproj
```

Choose your development team for device signing. A pre-build phase rebuilds and
packages the website, so CSS/JS and catalog edits are included in the next app build.
Packaging before XcodeGen is required so the resource directory exists.
Xcode must be able to find `node`, `npm`, and Emscripten 4.0.20 (`emcc`) in its
build environment to generate the catalog and static examples. No C renderer is
compiled into the app.
Website resources are a folder reference, preserving relative media and page paths.

## Android

Requires JDK 17+ and Android SDK 35. The wrapper downloads Gradle 8.9.
Generating the catalog and static examples also requires Emscripten 4.0.20 (`emcc`).

```sh
npm ci
cd apps/android
./gradlew :app:assembleDebug :app:lintDebug :app:testDebugUnitTest
```

Set `ANDROID_HOME` or provide `local.properties` with your SDK location.
The Android `preBuild` task rebuilds and packages the website automatically.
Project normalization and HTML generation run on the connected PHP server,
without evaluating JavaScript in the helper WebView. A serialized draft
snapshot keeps an in-flight preview isolated from edits.
The APK is generated in `app/build/outputs/apk/debug/`.
Previews use AndroidX WebKit's local HTTPS asset loader, not unrestricted file URLs.

Android's invitation QR camera uses a full-resolution photo instead of a thumbnail.
The temporary capture file is deleted after loading the image or cancelling the camera.

## Current boundaries

The editor supports pages/subpages, dated news, ordered owned sections/asides,
rich text, phone media import, website export and publishing. Going back from a
changed page or news form asks to Save, Don't save, or Cancel. Discard restores
that item's owned content without discarding unrelated drafts. Save explicitly
before closing; export and publishing save their content snapshot first. Android exports a ZIP through the share
sheet, and iOS exports a website folder through Files. Only referenced media,
generated HTML and website assets are exported, never the editable SQLite
database, editor, catalog, or hosting credentials.

The native **Changes** tab has separate **Unsaved** and **Unpublished** views,
with before/after values for changed content, ordering, and homepage selection.
Added or removed pages and news show only their title and date, without their
content, sections, or asides. Page and news changes also show the record ID.
Unsaved compares against the last local save. Unpublished
compares against the last successful publish recorded on this device; saving,
exporting, or a failed upload does not advance that baseline. The published
snapshot survives app restarts. Older installations start tracking after their
first successful publish from a version that supports snapshots. These are local
content comparisons, not a check of server files or hosting settings.

Image/video details open in a full-screen native view. Image import optionally
accepts a maximum pixel width and JPEG quality percentage, with selectable common
presets and custom values. Advanced mode starts both presets at **None**;
Simple defaults to 400 pixels and 85% JPEG quality. Leave both blank for
the existing import behavior. Resizing changes the saved file, preserves aspect
ratio and orientation, and never enlarges smaller images. Resized JPEG defaults
to 85% quality; PNG remains lossless with transparency. Animated images must be
imported without optimization. Original photos are not modified.
Building blocks remain available to the renderer but are not a native menu tab.
Simple page inserts its header and content without a page wrapper. Other page
layouts use nonsemantic containers for layout; news and article templates retain
article wrappers. The document head, logo, and navigation are generated separately
from the selected content template.

## Content and phone media

`website/src/content.json` is the example/first-install seed. Pages have `title`,
`menuTitle`, `slug`, `content`, and an ISO `date`, plus optional ordered `children`,
`sections`, and `asides`. Subpages become `/parent/child/`. News has `title`, `slug`,
`date`, `shortContent`, and long `content`, plus optional sections/asides. The news index at
`/news/` contains the three newest items as articles; all news items have full
pages at `/news/YYYY-MM-DD/slug/`, including older items outside that listing.
Sections have heading/content and optional asides. Asides have content and an
optional heading. Internal IDs are stable; sections/asides belong to exactly one
owner and are deleted with it. Deleting the last item does not restore the seed
on the next launch.

New page slugs follow **Menu title** live; new news slugs follow **Title**.
Editing a slug stops title-based updates. Save gives conflicting new items
numbered suffixes (`-2`, `-3`), without renaming saved entries.

Choose **Use as homepage** in a native page/subpage form to select `index.html`.
Existing projects default to their first top-level page. The selected page
keeps its named URL and layout. Removing it falls back to the first remaining
top-level page. The chosen homepage is omitted from the menus. A home-linked logo
sits to the left of the main menu. The main menu lists other top-level pages, marking the current page
or its top-level ancestor with `class="active"`. News is active on its listing
and article pages. Pages with subpages have an
`<aside>` navigation shared by their descendants, with the current link marked
active and `aria-current="page"`.

The Rsbuild catalog at `/` is separate from its generated example site, whose
homepage is `/home.html`; example logos return there rather than to the catalog.

Content supports headings, paragraphs, bold, italic, strike, underline, emphasis,
bulleted/numbered lists, blockquotes, and links. **Link** accepts a URL or a
page/subpage choice; use **Link** while on an existing link to edit it or choose
**Remove link** inside its dialog. Phone images and videos are inserted
as `<figure>` containing `<img>` or `<video><source>`, with optional `<figcaption>`.
Text inside a figure is kept in one `<figcaption>`. Select a caption to edit it,
or select the picture/video and use Backspace or Delete to
remove the whole figure without deleting the stored media.
The figure dialog provides an optional file basename before opening the phone picker.
Leave it blank for an automatic name; extensions follow the imported format, and
duplicate names get numeric suffixes such as `coast-2.jpg`. Basenames accept up to
80 letters, numbers, hyphens, or underscores, starting with a letter or number.
The image dialog also provides alternative text. Imported files are copied into
app-owned media storage; content refers to portable `media/<filename>` paths,
never temporary picker URLs. HEIC/HEIF images are converted to JPEG where native
decoding supports them. Compatible files are otherwise preserved, including
metadata; check private photo metadata before publishing. Video codec support
depends on the viewer's browser, and MP4 is recommended.

Rich text is sanitized with DOMPurify, retaining only the supported tags and
controlled local media attributes. Scripts, events, styles, embedded frames,
remote URLs, data URLs, and parent-directory paths are removed. A page title
provides the main heading; content-level H1 is normalized to H2.

`shared/storage.sql` describes native pages, news, sections, asides, media, and
seed metadata. Android uses `SQLiteOpenHelper`; iOS uses SQLite3 in Application
Support, with the database outside the WebView's readable website/media folder.
Content saves are transactional, ownership uses cascading foreign keys, and
future unsupported database versions fail rather than deleting local work.

Run browser interaction/media/reflow tests with:

```sh
cd website
npx playwright install chromium
npm run test:editor
```

`npm test` covers reference rendering, sanitization, shared SQL constraints,
packaging, and the hosting/publisher tooling. When the PHP dependencies and
reference executable are built, it also compares PHP output against C.
Android's unit tests cover actual SQLite
seeding, reopening, rollback, media storage, and export. iOS compilation and
actual phone-picker testing require macOS/devices and have not been run on Linux.

## Hosting connection QR (development only)

Run `npm run dev --workspace website` and open
`http://127.0.0.1:4173/provision.html`. Create `website/hosting.local.json` using
`website/hosting.example.json` as the format, then fill in the dedicated hosting
account. The page loads this file and generates its QR automatically. Use
**Reload local connection JSON** after editing the file. There is no credential
editor or manual-entry form; the local JSON file is the only source.
Use `python3 run.py credentials` to configure it from the local console. Passwords
are entered without echo, confirmed when changed, and saved atomically with private
permissions. Blank entries retain current values. If you change the development
FTP login, restart `run.py server` so its account matches the new QR.

The local credentials file is gitignored. It is not imported into JavaScript or
copied to the website output. Rsbuild reads it at request time and embeds a
server-generated SVG QR directly in the private-LAN setup page. No browser
JavaScript or canvas is needed to display the QR. Nothing is sent
to an external backend, logged, or stored in browser storage. Reloading the page
generates a new QR from the file. Never share a credential
QR publicly. Prefer SFTP or explicit-TLS FTPS; plain FTP is unencrypted.
You can also open `/provision.svg` to view the QR image directly. Both routes
are private-LAN-only and no-cache; the generated image is never written to disk.

```text
version: 1
kind: "webeasy-publish"
connection:
  protocol: "sftp" | "ftps" | "ftp"
  host: hostname or IP address (not a URL)
  port: integer
  username: string
  password: string
  directory: absolute remote path
```

Current native apps accept invitation QR codes only. The provisioning page,
QR-generation library, and local credentials are excluded from production builds.

## Task runner and development hosting

Like the reference projects, `run.py` accepts a task followed by `KEY=VALUE`
environment settings and forwarded arguments:

```sh
python3 run.py setup
python3 run.py server HOST=192.168.1.2
python3 run.py ts
python3 run.py ftp
python3 run.py credentials
python3 run.py build
python3 run.py test
python3 run.py android
python3 run.py ios
python3 run.py publish --help
```

`server` (also named `parallel`) runs FTP and Rsbuild together and stops both on
Ctrl+C or if either service fails. It defaults to `192.168.1.2`, FTP port `2121`,
and HTTP port `4173`; change them with `HOST`, `FTP_PORT`, and `RSBUILD_PORT`.
`setup` installs npm dependencies and the development/publishing Python packages
in `.venv-dev-host`.

FTP is jailed to the gitignored `dev-host/` directory. The website destination is
`/public`, and only `dev-host/public/` is served at
`http://192.168.1.2:4173/host/`, including video range requests and APK/IPA downloads.
The app-store subdirectory is `/host/store/` (FTP `/public/store`).
Use `/backups` for private backups; `dev-host/backups/` and other siblings of
`public/` are not served over HTTP. Hidden staging files and symlinks
outside the public directory are not served. These development files are never copied
into production website/native bundles.

The FTP runner creates a random password in gitignored `website/hosting.local.json`
with restrictive permissions if the file does not exist. It never overwrites an
existing configuration for another host. Open `/provision.html` on this machine or
another private-LAN device
to scan its QR. Existing development configurations with destination `/` are
updated to `/public` without changing credentials. Move previously uploaded
public files into `dev-host/public/`. Anyone on that LAN can view the credential QR. Public-network
clients are rejected using the socket address, not forwarded headers; same-origin
and Host checks still apply. Plain FTP is only for trusted LAN testing; do not
expose this development server to the internet.
The development FTP server allows 16 control connections per client (64 total);
idle control sessions expire after
60 seconds. Files being actively transferred are not treated as idle.

To test app-store uploads against this development FTP host, use the publisher's
`--upload --allow-insecure-ftp --allow-http-development` flags and
`--public-url http://192.168.1.2:4173/host/store`. HTTP is only allowed for local/private
addresses with the explicit development flag; use HTTPS for real distribution.
Some iOS sideload tools may require HTTPS even during testing.

## Publish apps to your webhost

`scripts/publish_store.py` prepares an Android download page/metadata and an
iOS SideStore/AltStore source. It uses the same local hosting JSON as QR setup.
The default remote location is its `directory` plus `/store`; override this with
`--remote-directory`. Set `--public-url` to the matching public HTTPS directory.

After building the apps and supplying a PNG icon:

```sh
npm run build
python3 scripts/publish_store.py \
  --apk apps/android/app/build/outputs/apk/debug/app-debug.apk \
  --ipa /path/to/Webeasy.ipa \
  --icon /path/to/app-icon.png \
  --android-version 0.1.0 --android-build 1 \
  --public-url https://your-host.example/store
```

This only prepares `dist/store/`; it does not read credentials or connect.
Review the files, then repeat with `--upload` to publish. The script uploads
versioned APK/IPA filenames, the icon/CSS, `android.json`, a download page,
and finally `source.json`. Each file uses a temporary remote name followed by
rename. Existing release files are not deleted; the source advertises the current
iOS release only. SFTP updates require server support for atomic replacement.

For SFTP, install the optional upload dependency in a virtual environment:

```sh
python3 -m venv .venv-publish
.venv-publish/bin/pip install -r scripts/requirements-publish.txt
```

Use `.venv-publish/bin/python` to run the publisher. It verifies SSH keys using
trusted `known_hosts` entries (or `--known-hosts`); it never silently trusts a new
server. Verify the host fingerprint through your hosting provider first.
FTPS uses Python's standard library and verifies TLS certificates. Plain FTP is
disabled unless you explicitly pass `--allow-insecure-ftp`.

The **Build sideload apps** workflow produces a development APK and an unsigned
device IPA for SideStore/AltStore signing. Android's debug signing key on ephemeral
CI runners is not stable: for public Android updates, supply a release APK signed
with your persistent key. Pass its actual versionName/versionCode to the publisher.
New SideStore builds prefill the demo API at `https://webeasy.cavabonga.no/api/`
if no server has been saved. On an existing installation, replace the retired
`api-webeasy.cavabonga.no` address on the sign-in screen.
It does not include demo credentials, and local iOS builds do not get this default.
The publisher derives iOS version/build metadata from the IPA and checks its bundle
identifier. This is webhost sideload distribution, not Apple App Store/Google Play
submission. Verify the public URLs and source in SideStore/AltStore before sharing.

### Upload iOS to App Store Connect from GitHub

The **Upload iOS to App Store Connect** workflow builds a signed Webeasy IPA
and uploads it to Apple. It is separate from the unsigned SideStore workflow.
This workflow uses the existing App Store Connect listing's explicit bundle ID,
`no.webeasy.app.58H997449R`. The SideStore build continues to use `no.webeasy.app`.
App Store and TestFlight builds prefill `https://webeasy.cavabonga.no/api/` when
no server has been saved. The URL remains editable for other servers.

Add these repository Actions secrets. Enter them in GitHub or supply them to
`gh secret set` over stdin; do not commit them or paste them into chat.

| Secret | Value |
| --- | --- |
| `APPLE_TEAM_ID` | Apple Developer Team ID |
| `APPLE_DISTRIBUTION_P12_BASE64` | Base64-encoded password-protected Apple Distribution `.p12`, including the private key |
| `APPLE_DISTRIBUTION_P12_PASSWORD` | Password for the `.p12` |
| `APPLE_APP_STORE_PROFILE_BASE64` | Base64-encoded App Store Connect `.mobileprovision` for `no.webeasy.app.58H997449R`, using that distribution certificate |
| `APP_STORE_CONNECT_KEY_ID` | App Store Connect **team** API key ID |
| `APP_STORE_CONNECT_ISSUER_ID` | App Store Connect API issuer ID |
| `APP_STORE_CONNECT_KEY_BASE64` | Base64-encoded `AuthKey_*.p8` for the team key, with permission to upload builds |

Once the workflow is on the default branch and the release changes have been
committed and pushed, choose **Actions → Upload iOS to App Store Connect → Run
workflow**. Enter the marketing version and an unused build number. Wait for
Apple to process the upload, then test it in TestFlight. To submit for review,
select the processed build in App Store Connect, complete the listing and App
Privacy details, and supply reviewer credentials and the API URL for a dedicated
test site. Use [the privacy policy](https://webeasy.cavabonga.no/privacy/) and
[support page](https://webeasy.cavabonga.no/support/) in the listing. The
workflow neither submits to App Review nor releases publicly.
