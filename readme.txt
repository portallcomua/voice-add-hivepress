=== Voice ADD for HivePress ===
Contributors: portallcomua
Tags: hivepress, voice, listings, csv, microphone
Requires at least: 5.8
Requires PHP: 7.4
Stable tag: 3.5.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create HivePress listings by voice, photos, attributes and chunked CSV import/export.

== Description ==

Voice ADD for HivePress helps site owners and managers create and update HivePress listings without typing every field by hand.

Features:

* Create HivePress listings by speaking field beacons and values into the browser microphone.
* Capture photos from the camera or upload from the device gallery into listing attachments.
* Dynamically map HivePress listing attributes and categories.
* Chunked CSV import and export without hard row or file-size limits, with live percentage progress bar and stop button.
* Pre-import CSV column analyzer with UTF-8 / Windows-1251 detection, `;` / `,` separator detection, sample preview and browser-persisted column mapping.
* Add new listings or update existing ones by ID or SKU (`hp_sku` / SKU attribute), with separate User (`__author`) binding independently from attributes like Book Author.
* Automatic Ukrainian (`uk`) and English (all other WordPress locales) interface with manual override in Settings.
* Role-based permissions (`vahp_manager` created automatically).

The free version does not impose a listing creation quota.
HivePress must be installed and active.

== Installation ==

1. Install and activate HivePress.
2. Upload the `voice-add-hivepress` folder to `/wp-content/plugins/`, or upload the ZIP via Plugins > Add New Plugin > Upload Plugin.
3. Activate **Voice ADD for HivePress**.
4. Open **Voice ADD HP** in the WordPress dashboard.
5. Grant microphone/camera permission when requested by your browser and speak field values or use the chunked CSV import/export section.
6. Visit **Voice ADD HP > Settings** to choose default status, language and allowed roles.

== Frequently Asked Questions ==

= Does it work without HivePress? =
No. HivePress (`hp_listing`) must be installed and active.

= Is there a listing limit in the free version? =
No. The WordPress.org version does not enforce a listing quota.

= Can I import large CSV files with custom headers and assign WordPress users? =
Yes. Choose a CSV file to analyze headers and sample row 1 values, map columns (for example, “Price” -> “Attribute Price”), pick “Add as new”, “Update by ID”, or “Update by SKU”, and map “User” (`__author`) cleanly to existing WordPress users.

= How can I contact support? =
Email: support@uaserver.pp.ua

== Screenshots ==

1. Voice listing workspace with HivePress attribute beacons, photo gallery and dictation button.
2. Chunked CSV import/export panel with interactive column analyzer, ID/SKU update modes and live progress bar.
3. Settings screen for listing draft mode, 2-language selector (`uk` / all other locales English) and user roles.

== External services ==

The plugin makes no background requests to developer, licensing or payment servers. External destinations are used only after explicit user actions: browser speech recognition, image URLs supplied in a CSV import, or clicking optional outbound links in the administration footer.

Browser speech recognition:
* What it is: Browser Web Speech API or vendor speech recognition implementation.
* When it runs: Only when the user clicks Dictate and allows microphone access.
* Data sent: Audio may be processed by the browser vendor speech service; the plugin only receives text transcripts.

Remote listing images:
* What it is: Image URLs provided by an administrator in a CSV import.
* When it runs: Only during CSV import when image URLs are mapped.
* Data sent: WordPress downloads the referenced public image URL into the Media Library.

UAServer links:
* What it is: Optional links to https://uaserver.pp.ua/ and https://uaserver.pp.ua/voice-add-hivepress-pro/.
* When it runs: Only when an administrator clicks the button in the administration interface.

== Privacy ==

Plugin settings are stored in WordPress options. Listings, attributes and images are stored locally in your WordPress database and Media Library.

== Changelog ==

= 3.5.11 =
* Replace sunsetted remove.bg API (API Sunset on Dec 1, 2026) with selectable background-removal providers: Poof.bg, Cutout Labs, Photoroom, Clipdrop, or Custom HTTPS remove.bg-compatible endpoint.
* Send images via pure-PHP multipart/form-data over wp_safe_remote_post() with SSRF protection and clear migration/error notices.

= 3.5.10 =
* Redesign background selector into a clear vertical column on mobile (Original, Transparent, White) with visual swatches and active highlight.
* Add live photo preview stage with checkerboard transparency grid and immediate background removal before publishing.
* Cache transparent PNG per photo and composite White background locally on Canvas (saves API credits and makes mode switching instant).
* Harden remove_bg AJAX handler (PRO license check, bg allowlist, base64/image validation, PNG header check).
* Forward img_folder and no_thumbs options in vahpp_import_mapped_rows() / vahp_import_batch and align default no_thumbs behavior in app.js.
* Harden JS image/AJAX/microphone error handling, add #va_created counter parity, and trigger auto-release on CSS changes.

= 3.5.7 =
* Fixed footer config lookup to support both -pro and base project slugs and clear stale footer caches on upgrade.

= 3.5.6 =
* Prioritized the selected uploads subfolder on disk before general Media Library filename searches.
* Improved admin footer banner/link caching and streamlined plugin settings code.

= 3.5.5 =
* Added optional uploads subfolder selector and zero-duplicate/no-thumbnail image registration (keeps a single original file on disk).
* Removed manual CSV batch-size control in favor of automatic server-speed batch adaptation.

= 3.5.4 =
* Resolve existing Media Library / uploads photos cleanly by ID, URL, path, or filename without HTTP loops and bind HivePress hp_images gallery metadata.
* Keep CSV import progress bar permanently visible at 100% directly under Import controls and add a button to open only the newly imported listings.

= 3.5.3 =
* Hardened WP.org Free cleanup and settings compatibility.

= 3.5.2 =
* Loaded optional PRO module before core fallback stubs to prevent duplicate function declarations.

= 3.5.1 =
* Fixed automatic language switching to use Ukrainian for `uk*` locales and English for all other WordPress languages.
* Isolated commercial extension logic so WordPress.org Free packages build automatically without monetization or external update endpoints.
* Added website product template (`product-page.html`) and WordPress.org directory icons, banners and screenshots.
* Added bilingual plugin activation notices and improved admin footer link formatting.

= 3.5.0 =
* Added chunked CSV import/export (`vahp_import_batch` / `vahp_export_batch`) with live progress bar and stop button.
* Added interactive CSV analyzer, column mapping persistence and User (`__author`) binding separate from Book Author attribute.
