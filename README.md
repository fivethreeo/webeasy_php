# Webeasy

## Deploy the shared PHP site

From this checkout, build the server renderer for the host and package the
website assets, then start the local configuration UI:

```sh
node scripts/build-php-renderer.mjs
npm run package:website
python3 scripts/deploy_php.py
```

Open **http://127.0.0.1:8765/**. Enter an SSH alias or `user@host` and a dedicated
absolute install directory outside any existing web document root. The SSH
client uses your local SSH config and agent and requires an already trusted host
key. The host needs Linux tools, a compatible native renderer, and PHP CLI with
PDO and the chosen database driver. Configure the web server for HTTPS with
`<install-dir>/current/api/public` as its **only** document root and route API
requests to `index.php`. Use the same operating-system account for PHP and SSH,
or arrange equivalent restricted access. Nothing in this tool configures the
web server or makes the local UI available remotely.

Serve `<install-dir>/site/current` from a separate **static-only** site on the
same server, with script execution and directory listing disabled. Use a separate
hostname from the PHP API; do not expose the install directory or `state`.
`site/current` appears after the first successful save. For a manual archive
install, use a writable `site/` directory beside `api/`; if you swap versioned
application directories, symlink each release's `site` to the same persistent directory.

**Save and publish** in the app sends only the edited project. The server builds
the HTML, gathers static assets and referenced media, and replaces the live site
only after a successful build. It does not need FTP/SFTP credentials from the
phone. Preview and Export do not change the live site, and restoring a backup or
updating templates requires a subsequent save to publish those changes.

By default the deployment keeps SQLite in `<install-dir>/state`, preserved on
redeploy. Set another database in the UI and click **Save database settings**,
or save it locally from the CLI:

```sh
python3 scripts/deploy_php.py configure-db --project NAME \
  --db-dsn 'pgsql:host=db.example;port=5432;dbname=webeasy;sslmode=require' \
  --db-user webeasy --db-password-stdin < /path/to/private-password-file
```

Use `--db-dsn sqlite` for the default SQLite location, or `mysql:` for
MySQL/MariaDB. Database settings saved from the UI or CLI are private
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
password on stdin. Leave SSH blank to
download the application archive for manual deployment instead.

The UI remembers the SSH host and install directory after a successful deploy,
or when you click **Save SSH target**. Targets are stored locally per project
under `~/.config/webeasy-php/projects/` (or `$XDG_CONFIG_HOME`) without passwords
or keys. Launch with `--project NAME` to load that project's target. To deploy
directly to a saved target without opening the UI:

```sh
python3 scripts/deploy_php.py deploy --project NAME
```

Direct deployment does not set up or change S3 backups.

### Update templates and assets from local files

Save the project's SSH target in the UI and deploy the current PHP version
first. Edit a local folder with `webeasy_templates/templates/`,
`webeasy_templates/components/`, and `assets/`, using the same filenames as
the app's customization export. Then run:

```sh
python3 scripts/deploy_php.py customize --project NAME --directory ./customization
```

This replaces the complete shared override batch in one transaction. Both
`webeasy_templates/` and `assets/` must be present; files omitted from the
batch no longer override the bundled defaults. To clear all overrides, pass
both directories empty. The command does not redeploy the application,
republish the public website, or change backup settings.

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

After deploying over SSH, click **Set up S3 backups** with the same target.
Opening the UI, deploying, or downloading the app does not create IAM resources
or change the backup schedule. Backup setup uses your active AWS CLI v2 profile
and region
(`us-east-1` if no region is set), creates or reuses a private Webeasy bucket
in that account and region, and assigns a prefix based only on the project name.
It schedules backups at **03:15 server time**.
To use a named profile, sign in with `aws sso login --profile PROFILE` and
start the UI with `AWS_PROFILE=PROFILE python3 scripts/deploy_php.py`.

To use your own bucket, start the UI with `--bucket NAME`. The bucket must
already exist in the active account and region and have all four S3 Block
Public Access settings enabled. The UI displays the selected bucket read-only.
The installer verifies the bucket (`s3:ListBucket` and
`s3:GetBucketPublicAccessBlock`) without changing its settings.

Use `--project NAME` to store backups under `webeasy/backups/NAME/`. The default
project is `webeasy_php`. The UI shows the prefix before you enter an SSH target.
Moving servers does not change the prefix. Deployments of the same project to
the same bucket share that prefix; use different project names to separate them.
Older backups under SSH-derived prefixes are not moved or deleted.

The installer creates a dedicated IAM user under `/webeasy-backup/`, with
`s3:PutObject` only under the deployment's prefix
over HTTPS with SSE-S3. It installs the user's access key over SSH into a `0600`
file in `state/`. It does not copy your local AWS credentials to the server.
The local identity needs `s3:ListBucket`, `s3:CreateBucket`, and
`s3:PutBucketPublicAccessBlock` for the managed bucket, plus `iam:GetUser`,
`iam:ListUserTags`, `iam:CreateUser`,
`iam:TagUser`, `iam:PutUserPolicy`, `iam:ListAccessKeys`, `iam:CreateAccessKey`,
and `iam:DeleteAccessKey` (rollback), scoped to the deployment users. The
remote host needs AWS CLI v2 and permission to edit the SSH user's crontab.

Running **Set up S3 backups** again for the same target reuses the installed
active key and replaces only this deployment's cron entry. No SSH or no local AWS session
means no new IAM user or cron entry; existing backups stay unchanged.
Changing the SSH target, project, bucket, AWS account, or region creates a new identity: revoke the
old key when the new schedule works. Test the job with
`/bin/sh <install-dir>/state/backup-job` and verify a restore before relying on
it. To disable backups, remove its marked `webeasy-backup` line with
`crontab -e` and revoke its IAM key.

## Shared PHP site: support and account deletion

In the local deployment UI, enter a public support email and HTTPS privacy
policy URL under **Support and privacy**, then **Save contact details**.
Settings are saved per project. SSH deployments and newly downloaded archives
include them; they appear in the native apps and on the API's public `/contact`
page. Clear both fields and save to remove them on the next deploy. Use a public
support address, not a private deployment contact or credentials.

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
driver, plus AWS CLI v2 on `PATH` with `s3api put-object --if-none-match` support.
Use the AWS CLI credential chain, preferably a short-lived workload role.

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
them. In-app backups remain content-only.
The CLI is not subject to the in-app transfer limits, but it holds the JSON in
memory and stages the upload in a temporary file; size the PHP memory limit and
local temporary storage accordingly.

To check or restore a backup, download it to a private directory and target an
initialized test database first. `restore-site` replaces the configured site's
content in one transaction and does not publish files to the web host. Add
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
apps after building; existing SQLite projects migrate without losing content.
They have native local SQLite storage,
phone photo/video pickers, and static-site export. Template
examples and the building-block showcase are also bundled. Hosting setup QR codes
can be read from saved pictures/screenshots or a camera photo under **Settings → Hosting tools**
in Advanced mode. Saving publishes through the shared server, not through the optional hosting connection.
Advanced customization and backups use the configured hosting connection directly,
not a device-local folder picker. Direct Dropbox integration is not implemented.

**Settings** contains the Simple/Advanced mode selector and **Templates**.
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
Pages and News can be filtered by title and by month (`YYYY-MM`) or exact date (`YYYY-MM-DD`).
The apps default to **Simple** mode and remember the choice on the device.
Simple hides sections, covers, template loading, and the public URL prefix;
asides and subpages remain available. Switching modes never deletes hidden
content or resets saved publishing settings. **Advanced** exposes every option.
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
shared/         SQLite schema and shared C/Mustach renderer
```

The native tooling follows `../blakken-project`, without its backend dependencies
or restaurant-specific apps. The website uses Rsbuild and reuses
the reference project's Every Layout CSS primitives. There is no backend.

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
Every registered item automatically gets an example page and a native app entry.
Builds fail for missing fields, files, example media, or unknown components.

Components are ready-made, specific content blocks (text sections, captioned
images, video players, callouts), not a generic layout builder. Every Layout
primitives are internal CSS implementation details: no stack/grid/cluster
components, CSS controls, or HTML source panels are exposed in the app showcase.

In Advanced mode, **Settings > Templates and website assets** explicitly exports
`webeasy_templates/templates/*.html` (including `master.html`) and
`webeasy_templates/components/*.html` together with public `assets/` files to a
configured hosting destination and upload subfolder. Edit its HTML, CSS,
JavaScript, images, or fonts on the server, then **Load templates and assets from
hosting**. All expected template files and required
assets must load and validate before either local collection is replaced.
Unrelated destination files are kept; hidden platform metadata is ignored on import.
Trusted native editor/generator resources cannot be overridden. Loaded sources and assets are
saved in SQLite and survive restarts and app updates; previews, exports, and the
next publish use them. Ordinary website export/publishing includes required
assets but never automatically copies editable template sources.
For the existing **Settings > Templates > Load templates from server** action,
explicitly export and upload `webeasy_templates` to your hosting first.
This loads existing registered templates, not new catalog
entries. Each file is limited to 256 KiB. Loading templates does not save or
replace your page/news content.

The Templates screen lists **Page templates** and **Reusable partials** in both
editor modes. Every catalog entry can be opened to read/select its current source
and preview its example, including loaded server overrides. Loading server
templates remains an Advanced-mode action.

The engine is Mustach 1.2.10 (0BSD) with cJSON 1.7.19 (MIT), Lexbor 2.5.0
(Apache-2.0 HTML5/URL parsing) and utf8proc 2.10.0 (MIT/Unicode normalization), vendored under
`shared/renderer/vendor/` with their original notices. Builds also package
`renderer-licenses.txt` into both apps. The same C implementation runs through
JNI on Android, directly from Swift on iOS, and as WebAssembly in the browser and
Node build. There is no filesystem lookup or executable template code.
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

Native save, preview, export and publishing send project JSON directly to shared
C on a worker thread. C validates and normalizes the project, sanitizes rich HTML,
prepares routes/navigation/template contexts, renders HTML and collects media
references. No JavaScript or WebView participates in that generation path.
The helper WebView remains for other utilities such as change comparisons,
connection/settings parsing and template examples; rich editing and website
display also still use WebViews.

The commented implementation is split by responsibility:

```text
NativeRenderer.generate()
  -> webeasy_normalize() [save] / webeasy_compile() [preview/export/publish]
     -> site.c: normalize() -> prepare()
        -> html.c: HTML sanitization, link/media rules, Unicode heading IDs
        -> renderer.c: expand() -> render() -> Mustach callbacks
     -> site.c: referenced_media()
  -> native SQLite save / preview / ZIP export / hosting upload
```

`webeasy_render()` is the lower-level template API; `webeasy_prepare()` exposes
the intermediate render request for tests. All public APIs return owned UTF-8
JSON (including `{error}` on failure), released with `webeasy_free()`. The same
full pipeline is exported to WASM for the browser generator. The browser editor's
existing JS model remains as a parity reference and for its editing operations.
`npm run build:renderer` rebuilds the ignored WebAssembly module after C changes.
The editor/helper CSP allows WebAssembly compilation without allowing JavaScript
`eval`; published pages retain their existing stricter CSP.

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
build environment for the bundled browser assets. The app itself compiles the
shared C renderer directly through its Swift bridging header.
Website resources are a folder reference, preserving relative media and page paths.

## Android

Requires JDK 17+, Android SDK 35, NDK 27.0.12077973, and CMake 3.22.1.
The wrapper downloads Gradle 8.9; Gradle can install the pinned native tools when
their Android SDK licenses are accepted. Bundling browser assets also requires
Emscripten 4.0.20 (`emcc`).

```sh
npm ci
cd apps/android
./gradlew :app:assembleDebug :app:lintDebug :app:testDebugUnitTest
```

Set `ANDROID_HOME` or provide `local.properties` with your SDK location.
The Android `preBuild` task rebuilds and packages the website automatically.
Project normalization and complete website generation run in the shared C
library through JNI on a worker, without evaluating JavaScript in the helper
WebView. A serialized draft snapshot keeps worker execution isolated from edits.
The APK is generated in `app/build/outputs/apk/debug/`.
Previews use AndroidX WebKit's local HTTPS asset loader, not unrestricted file URLs.

Android's hosting QR camera uses a full-resolution photo instead of a thumbnail.
The temporary capture file is deleted after loading the image or cancelling the camera.
Uninstalling Android removes its Keystore key, so restoring app files alone does
not restore hosting credentials. Import the hosting setup QR again to re-pair.

## Current boundaries

The editor supports pages/subpages, dated news, ordered owned sections/asides,
rich text, phone media import, website export and publishing. Going back from a
changed page or news form asks to Save, Don't save, or Cancel. Discard restores
that item's owned content without discarding unrelated drafts. Save explicitly
before closing; export and publishing save their content snapshot first. Android exports a ZIP through the share
sheet, and iOS exports a website folder through Files. Only referenced media,
generated HTML and website assets are exported, never the editable SQLite
database, editor, catalog, or hosting credentials.

Advanced **Settings > Database and media backups** remembers an absolute private
server directory and uses the same FTP/FTPS/SFTP hosting credentials. The directory
must already exist outside the configured website directory, including its upload
subfolders. Both server paths must be absolute. Configure the web server so this
private directory is not publicly served; the app cannot verify access rules or
server path aliases. Backups are created only when **Back up now** is pressed. Each UTC
`yyyy-MM-dd_HH-mm-ss-SSSZ` folder contains a consistent `webeasy.sqlite`
snapshot, all `media/` files, and a final `webeasy-backup.json` checksum manifest.
Sources/assets stored in SQLite and the published-content baseline are included;
unsaved drafts and hosting credentials are not. Select any completed backup to
restore after confirmation. Files, database integrity, schema, and media are
validated before replacement; private recovery storage protects interrupted restores.
After each successful backup, only verified app-owned directories strictly older
than 14 days are removed. Modified, incomplete, and unrelated directories are kept.
No local folder picker is used for customization or backup/restore. Previous local
backups are left untouched. Hosting credentials remain separate and must never go
in the website bundle.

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

**Templates** opens selectable template source code, with a **Preview** action.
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

Publishing validates FTPS certificates and asks you to compare and trust a new
SFTP server's SHA-256 host-key fingerprint before sending the password. Changed
trusted keys stop publishing. Plain FTP requires confirmation and is unencrypted.
Matching generated files are overwritten and `index.html` is uploaded last.
Unrelated remote files, previously published pages, and unused remote media are
not deleted automatically. A failed upload can leave a partially updated website;
retry after correcting the connection or permissions.

In Hosting, set **Public URL prefix** and **Upload subfolder** separately, then
choose **Save publishing settings**. Use `/` for a domain-root website and leave
the upload subfolder blank to publish directly into the QR's saved destination.
For a nested deployment, the public prefix is its full public path (for example
`/site/`), while the upload subfolder is relative to the saved FTP/SFTP directory
(for example `site`). Homepage links show and store `/`; publishing resolves them
and older `index.html` links to the configured prefix. A blank public prefix uses
relative home links. Publishing uses these settings; exports and previews stay portable. Settings are kept with
secured hosting credentials, not in the content database or exported website.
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

`npm test` covers rendering, sanitization, shared SQL constraints, packaging, and
the existing hosting/publisher tooling. A hidden local rendering engine shares the
website generator/sanitizer; it is not editor UI. Android's unit tests cover actual SQLite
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

In **Settings → Hosting tools** (Advanced mode), choose **Read QR from picture** to import a saved
QR or screenshot, or **Take a QR picture** to use the camera. Pictures are decoded
on-device and never added to website media or uploaded. Credentials are stored in
iOS Keychain or encrypted with Android Keystore, never in the content database.
Importing a QR does not connect to the server. **Enter hosting manually** offers the
same fields (protocol, host, port, username, password, destination folder) and runs them
through the same validation. The upload subfolder and public URL prefix are shown only
in Advanced mode. The QR's versioned JSON contract is:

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

The apps validate this schema and reject other QR formats or future versions.
Future publishing must verify SSH host keys or TLS certificates. The provisioning
page, QR-generation library, and local credentials are excluded from production
website and native bundles; only the shared QR validator is packaged.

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
public files into `dev-host/public/`, then reimport the QR in existing apps to
update their saved destination. Anyone on that LAN can view the credential QR. Public-network
clients are rejected using the socket address, not forwarded headers; same-origin
and Host checks still apply. Plain FTP is only for trusted LAN testing; do not
expose this development server to the internet.
The development FTP server allows 16 control connections per client (64 total)
to accommodate iOS connection pooling; idle control sessions expire after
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
The SideStore IPA prefills the public demo API URL if no server has been saved.
It does not include demo credentials, and ordinary iOS builds do not get this default.
The publisher derives iOS version/build metadata from the IPA and checks its bundle
identifier. This is webhost sideload distribution, not Apple App Store/Google Play
submission. Verify the public URLs and source in SideStore/AltStore before sharing.
