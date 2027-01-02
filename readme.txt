=== ChurchWeb Connector ===
Requires at least: 7.2
Requires PHP: 8.5
Stable tag: 2.27.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One reusable WordPress plugin for GeneratePress AI, WP Rocket and protected
website configuration and tools through MCP. It protects PDFs from Imagify optimisation and adds PDF uploads, page/post/media metadata tools,
optional Redirection, SEO, Yoast Duplicate Post, snippet and form-design management and Used CSS clearing. Install the same ZIP on
each compatible website; no site-specific code or ZIP rebuild is needed.

== Manage reviewed plugins in 2.24.0 ==

Single-site administrators can inspect Health Check & Troubleshooting 1.7.1+, GenerateCloud 1.2.0+, MetaSlider Slideshow 3.116.0+, WordPress Importer 0.9.7+ and Migrate Guru 6.86+. Migrate Guru is inspection only because of external effects. Other targets are protected. No general activation, installation, updates or bulk operation is provided.

Both change controls default to off. Under ChurchWeb → Settings register only the public half of a separate Ed25519 operator key in lowercase hex. Keep the private key outside WordPress and MCP. Enabling a control makes the reviewed operation available to authorised administrator clients with the native capability. Resetting defaults turns off changes. Protect administrator and signing access independently.

Use the bound site URL, native endpoint and exact plugin path for each operation. Inspect local references and blockers with inspect-plugin. The scan cannot prove lack of use. Review custom code, integrations, scheduled work, public pages, retained data, uninstall hooks, backups and independent recovery. Stop on any unknown. Compare the whole directory to a trusted package. Hash each regular file with SHA-256. In bytewise relative path order hash the concatenation of each path, a null byte, lowercase hex file digest and newline. Include subdirectories with trailing slash and empty digest. Exclude the root directory.

Send preview-plugin-change the version, package_sha256, operation and distinct private record identifiers covering explicit approval, usage, effects, preservation and recovery. Never submit credentials, content or backup data. A preview lasts ten minutes. Send the same inputs plus expires, review and a detached proof to apply-plugin-change. Re-read get-plugin-change-status in a separate request. Verify saved state, anonymous rendering and affected functions independently before signing verify-plugin-change with the receipt and public_check_ref. Stop after an interruption and reconcile the journal, files and data manually. Never replay. Recovery reactivation requires the last matching deactivation by the same administrator within 24 hours and an unchanged installation. Deletion requires a separate review of an inactive plugin. It can permanently erase data.

The signing message is UTF-8 with LF between fields and no trailing LF. In order use church-plugin-v1, stage (apply or verify), review or receipt respectively, site_url, native_endpoint, plugin, operation, version, package_sha256, approval_ref, usage_ref, effects_ref, preservation_ref, recovery_ref and public_check_ref. Leave absent fields empty. Supply the 64-byte signature as lowercase hex. Sign only after checking all evidence and the exact server response. WordPress verifies signatures and local checks. The operator remains responsible for the external evidence.

== ChurchWeb menu and post attribution ==

From 2.7.0, open ChurchWeb in the WordPress admin menu. Settings opens the existing Connector controls. Old Settings bookmarks still work.

On a bound site, administrators can open ChurchWeb → Post attribution to review who receives credit in the JSON-LD on published, unprotected posts. All posts is the default for new installations and upgrades without a saved choice. It includes named authors and future posts. Technical accounts only uses the selected WordPress user IDs and preserves explicit contributor credits. An empty selection changes nothing. Off restores native provider output. Choices survive updates. This setting is independent of the optional SEO editing tools.

The Connector uses the existing WebSite publisher’s Organization type, ID and name. It leaves ownership, visible bylines, content, pages and other graph data intact. It requires The SEO Framework 5.2.x from 5.2.3, including later stable patches, and a unique matching post and publisher. Missing or ambiguous data leaves the graph unchanged.

If a plugin version blocks an enabled feature, ChurchWeb → Settings displays a red compatibility error. Check ChurchWeb → Post attribution for the effect on public author credit. The provider may still name the original author. Administrators can read feature_errors through church-connector/connection-status or the authenticated integration-capabilities endpoint. Recheck after updating, then inspect a signed-out post and its cached response.

Select Preview attribution. Check the provider, accounts, published post counts and sample publisher, current author and proposed author. Counts are potential matches. Individual graphs can be ineligible. Save attribution only after review. Refresh affected page caches as needed. Verify fresh and cached signed-out examples, including a named author. To undo a change, restore the previous choice or choose Off and verify again.

== Server Resources and OPcache ==

On a bound website, open ChurchWeb → Settings → Server Resources and OPcache. Refresh readings reloads the page. The same administrator-only, read-only church-connector/connection-status call with {} returns server_resources. No samples are stored. It never retrieves script names or changes PHP settings.

Each UTC sample separates server (Linux host-visible RAM and swap), opcache (potentially shared instance) and request (current PHP allocation and peak). Each contains metrics, state, health, unavailable field names and warnings keyed by code. Null means unavailable, including ratios without a denominator. A limit of -1 is unlimited. Memory fields ending in _bytes use bytes. Configured OPcache memory and strings use MiB. OPcache times are Unix seconds, with zero for no recorded restart.

Capacity warnings start at 85%, critical at 95%. A full cache or pending/active restart is critical. Hit rate below 90% after 1,000 lookups warrants review. Check actual key capacity separately from max_accelerated_files. Compare counter changes only on the same instance with unchanged start and restart history. These samples cannot attribute activity to a particular page.

== WP Rocket updates ==

Administrators can use church-connector/check-rocket-update with site_url to read the active WP Rocket version and the stable offer available to that site. On explicit instruction use church-connector/install-rocket-update with site_url and the exact offered version. Requires active WP Rocket 3.24 or later with the compatible updater service. When a reply is ambiguous, the Connector may request the latest plugin entry from the public wp-rocket.me changelog without sending licence details. An exact version match can confirm a current installation. Updates always require a fresh licensed package and direct filesystem access. Verify the active version with connection-status in a fresh request. On bound sites, ChurchWeb enables WordPress background updates for stable WP Rocket patches by default. This overrides WP Rocket’s blanket block for same-series patches only. Disable the option in ChurchWeb settings to opt out. Both of the first two version numbers must match. A change to either needs explicit approval of the exact target. Check rocket_updates in connection-status for cached offers requiring approval. Cache tools have separate compatibility checks.

== Original workbooks and replacement downloads in 2.13.0 ==

Use church-connector/upload-xlsx for approved original macro-free XLSX files
up to 10 MiB. Validation needs PHP XML, zlib and the data stream wrapper
with allow_url_fopen. Check public_verified before linking the returned attachment.
Use church-connector/preview-media-replacement and apply-post-edit for one
same-type File block. Review the new public links before separately retiring
the previous attachment with replacement_id and replacement_sha256.

== Customer-requested media removal in 2.13.0 ==

With REST-backed tools enabled, administrators with deletion permission can use
church-connector/preview-media-removal for one attachment, the bound site URL
and an opaque request reference. Review all files and possible references,
including outside sources. Resolve blockers and obtain separate approval for
permanent deletion before using church-connector/apply-media-removal within
15 minutes. No replacement is required. No automatic undo or cache purge.
Check every original and derivative URL signed out after local removal.

== GenerateBlocks section review in 2.12.0 ==

Inspect legacy.sections[].assessment for route, family, reason and fingerprint.
Use prepare-card-migration with operation sections, the selected section IDs in source
order, both state hashes, approved and the ordinary draft ID. List eligible empty
removals explicitly in remove. Keep shared definitions under separate review.
Use the matching isolated editor to save and reopen the complete proposal.
Submit stage_sections with the session, ordered edits and whole editor_sha256.
Review every change before authorising one apply-post-edit on the draft.
Resume the verified saved pair and use pair, validate and compare with section-aware
software. Keep blocked or partial checks incomplete. Review the exact evidence and
recovery plan before separate public approval. No automatic publication.
Resolve active editing locks and newer autosaves on both pages first.
Check supported post lists across the page and selected shared definitions.
If results change, resume the saved pair for a new comparison. Review other
query types separately. Require usable styling and matching heading positions.
After a refused draft save, reread both pages before starting a new preview.
Never retry a write whose outcome is uncertain.

== Reviewed changes in 2.11.0 ==

Open Post Expiry on a published post. Choose to change categories or return the post to draft. Select a future time in the site time zone. Add and remove several categories together, keeping at least one. Review the timeline before confirming each independent change. Earlier changes can affect later choices. WP-Cron timing depends on the host. Leaving publication suspends pending changes until reviewed and invalidates open confirmations. A change that depends on a failed or incomplete earlier step needs fresh review. Check Needs attention in the posts list. Record cleared leaves the post unchanged.

From 2.26.0, get-post-expiry returns a timeline. For preview-site-action use task expiry, the post ID as target and changes with schedule_id new, local YYYY-MM-DDTHH:MM:SS and action categories with adds and/or removes as arrays of distinct positive category IDs, or unpublish alone with its time. To edit use the saved schedule_id and revision. For cancel supply that pair without a time. Check the projection, approve and read back. Ambiguous older requests are refused.

Check ChurchWeb → Post Expiry for conflicts, missing triggers and recovery. Verify the post, archive and custom listing pages after execution. Check partial or unverified results before clearing with reconciled set to true. Clearing a record does not reverse the change. Never replay uncertain operations.

On the authenticated GeneratePress bridge, administrators can use preview-site-action with site_url, task, target and changes. Choose retention (target 0), hook (target 0 for a draft), expiry or transcript. After approval pass site_url, task, preview_token and approved to apply-site-action. Use separate approve_publication, approve_php and approve_restore confirmations where required. Check replaces_header and replaces_footer in the Hook preview before approving a change. A failed edit attempts to undo its own changes. Inspect the saved state before approving Restore. Only share Hook source suitable for the client. Never execute returned text. Inspect saved settings and check signed-out output separately.

get-post-expiry reads one post. inspect-hook-tracking compares selected classic Hooks with a supplied signed-out sample. Literal tracking matches cannot confirm duplicate events. Poster transcripts require an existing Details block and a linked featured image in the standard GeneratePress excerpt loop. Always specify both category and search. Disable both to restore normal summaries. Alt-only media updates check the original local image file and leave the attachment row untouched. Review a changed image again.

== Daily revision retention ==

In ChurchWeb → Settings → Revision retention, review the daily cleanup default and use the read-only preview. Explicit opt-outs survive upgrades and general resets. Invalid limits pause cleanup. Correct the missing fields and deliberately tick cleanup to enable it. Legacy choices without evidence of intent switch on once. It shows the next batch for the saved limits, even while cleanup is off. Tick the checkbox and save again to start. Only an administrator can change these settings on a reviewed single site.

The defaults protect all revisions from the last 32 days and the newest 25 ordinary revisions of each page or post. Choose 1–3650 days and 1–1000 revisions. A revision must be strictly older than the UTC cutoff and outside its own parent's minimum to qualify. Higher IDs win ties at the same UTC second. Autosaves are excluded from both deletion and counting. Current content and other post types stay outside this policy.

On save, the enabled policy overrides fixed WP_POST_REVISIONS values, including false and zero, and ordinary revision-count filters. No wp-config.php change is needed. Turning it off restores normal WordPress limits, which can prune history on the next edit. Restore to defaults preserves the chosen limits and enabled state. Deleted revisions cannot be recovered by changing these settings.

WP-Cron starts daily cleanup about a day after activation. Each pass reviews up to 100 old revisions and permanently deletes at most 25, continuing through the backlog on later runs. The preview covers one batch. Check the UTC time and deletion count of the last completed run. Delayed WP-Cron can delay cleanup. Independent tools such as WP Rocket database cleanup can delete protected revisions. Check those separately. The Connector leaves their settings alone.

== Classic footer copyright ==

Administrators with theme and Customiser permissions can use the enabled REST-backed tools and GeneratePress bridge on GeneratePress 3.6.x with GP Premium 2.5.x and its Copyright module. Use the exact bound site_url for each operation.

1. Use church-connector/get-footer-copyright. Inspect the stored source, placeholders, links and possible overrides. Check representative public pages. A Site Footer Element, child theme or other filter may control the visible footer.
2. Use church-connector/preview-footer-copyright-update with state_hash and operation update. Supply the full source, up to 4096 bytes, with plain text and simple anchors containing only a quoted HTTP, HTTPS or root-relative href. Preserve %copy%, %current_year% and unrelated links. Shortcodes are unsupported. For reset (theme default) or restore (previous value) omit source.
3. Review both sources and every link. Obtain explicit approval before church-connector/apply-footer-copyright-update with approved set to true and the preview_token. Use church-connector/discard-footer-copyright-update to cancel. The shared per-user review expires in 15 minutes and a new review replaces it.
4. Read the setting again in a fresh request. Refresh page caches as needed and verify signed-out pages. If the last recovery record matches the current website, stylesheet and theme settings, preview restore and obtain fresh approval. The website retains one previous credit locally. A conflicting save requires a fresh review.

== Administrator update tools ==

On each verified GeneratePress MCP connection, call `church-connector/check-connector-update` with the exact bound `site_url` to check GitHub immediately. This refreshes only the Connector’s update offer. To install an available version, call `church-connector/install-connector-update` with the same site address and the exact `version` selected by the administrator. The tool rechecks the release, uses WordPress’s plugin updater and verifies the installed version. The automatic-update preference is preserved. Read connection status again in a fresh request after installation.

Both tools require a signed-in administrator with plugin update permission. Each site needs Connector 1.18.0 or later for these tools to be available.

== Single-page cache clearing ==

Supply the bound website address and one canonical public URL to
`church-connector/clear-page-cache` on the verified GeneratePress MCP connection.
Use applicable project authorisation. WP Rocket 3.24 or later must allow the operation.
The tool removes public desktop and mobile page files, including same-page
query variants. It preserves child pages, siblings, other page identifiers and
signed-in caches. It sends selected addresses to enabled Varnish and Cloudflare
services and requests preload once when the page can be identified by path.
It skips general purge hooks and declines integrations requiring a wider
flush. Check the public page signed out after clearing. External purges
and regeneration require separate verification.

== Refresh optimised CSS and JavaScript ==

For a confirmed stale or faulty optimised file, first compare the original with the exact file loaded by a signed-out visitor. A page clear alone can leave the old file in place. This separate whole-site operation requires an administrator with manage_options, rocket_manage_options and rocket_purge_cache on the enabled GeneratePress connection.

1. Call `church-connector/preview-optimised-files-clear` with the verified site_url. Review the counts and workload, including unrelated CSS and JavaScript, shared third-party files and possible preload. Confirm that the server is ready.
2. Within five minutes, call `church-connector/apply-optimised-files-clear` as the same administrator with site_url, preview_token, confirm_site=true and authority. Use "standing" only if existing authorisation covers this particular fault and scope. Otherwise obtain approval and use "explicit". These values acknowledge the client's review. They do not grant WordPress permissions.
3. Verify the linked files and affected behaviour signed out, then confirm a later cache hit. Local removal does not establish regeneration, preload completion or upstream delivery. Check for partial results before any retry. A five-minute cooldown applies even after a partial clear.

The tools support stable WP Rocket 3.24 or later on a single root site with standard isolated cache paths. They refuse ambiguous directories, links, additional domains, active imports or preload and scans over 25,000 entries. They use WP Rocket to remove minified and cache-busting files before the domain page purge. Connected integrations may also purge upstream caches. Optimisation settings and exclusions stay unchanged. Page and Used CSS clears remain separate.

== Public discussion ==

In ChurchWeb → Settings, “Disable comments, pingbacks and trackbacks sitewide” is on by default. It closes new public discussion on existing and future content while keeping published comments visible. Uncheck it to resume the site’s own discussion settings.

== Website configuration: Imagify PDF protection ==

In ChurchWeb → Settings, select “Prevent Imagify from optimising PDFs” to help preserve each PDF’s own language declaration and accessibility information. Only the pdf entry is removed through Imagify’s documented imagify_get_mime_types filter. Images and other code’s exclusions are preserved. Applies to automatic uploads, bulk/manual optimisation and background workers without an MCP connection.

On for new installations and once on upgrade when the setting is missing. Explicit disabled/enabled choices are retained on later upgrades, reactivation and site rebinding. On an upgrade from older settings, the local PDF exclusion remains active when both saved website addresses still match. Connection tools keep their separate address review. A changed address pauses protection until an administrator reviews and saves the settings. The module uses the existing settings form, permissions and nonce.

Supported from Imagify 2.3.6. The preventive filter stays registered on earlier versions and status checks the returned formats independently. Harmless when Imagify is absent/inactive. Settings, connection status, diagnostic report and Site Health Info show the saved and effective states, including an unsupported version or conflicting filter. No external request is made by this feature.

Prevention only: existing PDFs keep their current contents until separately restored or replaced. No language is assigned and no document is rewritten. PDF support exclusion also affects Imagify’s displays, statistics and restore controls; native recovery may need protection temporarily off as a separate controlled task. Already running remote jobs and other PDF processors are outside this setting.

The separate configuration module broadens ChurchWeb Connector beyond MCP/REST connectivity while retaining its name, identity and update mechanism.

Official reference: https://imagify.io/documentation/imagify-optimization-filter-hooks/

== Connection options ==

With the optional GeneratePress OAuth bridge enabled, use the native GeneratePress
AI MCP server as a single primary connection for GeneratePress authoring, enabled
ChurchWeb Connector tools and the allowlisted WP Rocket tools. Complete the
native GeneratePress sign-in and consent. A separate WP Rocket OAuth sign-in is
not needed for those tools through this connection.

The bridge supports GeneratePress AI >=1.0.0 <1.1.0. Fresh administrator activation
enables it immediately, matching the selected checkbox. Review existing authorised
GeneratePress clients; native sign-in and consent still apply. Updates and reactivation preserve
existing choices; older installations without this choice remain off. Only the fixed list of
registered, MCP-public abilities is added. Native account permissions, feature
switches and each tool's operation checks still apply.

Without the bridge, Codex needs the alternative WP Rocket sign-in option enabled
to establish a new separate WP Rocket MCP connection. GeneratePress supplies its authoring tools; the WP Rocket gateway
supplies its native cache tools and the enabled connector tools. This remains an
alternative setup. With both connection options off, Status warns in yellow that
no route is enabled for new Codex access to the additional WordPress and plugin
tools. GeneratePress’s own authoring remains independent. Existing authorised
connections are not revoked by these switches.

ChurchWeb > Settings supplies both native MCP addresses and the
GeneratePress authorisation-server metadata address. Its copyable setup message
gives the next step for the installation. It asks for address confirmation or
missing setup when needed. Once ready, it gives the selected connection and
identity check. Codex desktop is the tested client. ChatGPT web support is
unverified. Readiness checks do not prove
that sign-in, client discovery or an upload has completed successfully.

== Installation and updates ==

1. Open Plugins > Add Plugin > Upload Plugin in WordPress. Upload the ZIP and
   activate it as an administrator, or replace the installed version when updating.
2. Open ChurchWeb > Settings. Resolve any missing or inactive dependencies
   shown there, including GeneratePress AI setup and licence activation.
3. Open the connector settings to complete setup. New setups automatically
   install or activate the separate official MCP Adapter when needed. Review the
   selected features and authorised GeneratePress clients. Save only changes.
   The single GeneratePress connection is already enabled for a fresh installation.
4. Copy the setup message from that page into your website project chat. Reuse an
   existing connection for this exact website where available. A new connection
   needs native website sign-in and consent. Keep passwords, tokens and licence
   keys out of chat and project files.
5. Ask the assistant to verify the exact website with
   church-connector/connection-status, then discover the tools needed for the task.
   After updating, refresh the connection or restart an already-open client if it
   retains an old tool list. Verify again after restarting.

Opening the setup page or reading status does not edit content, upload files or
clear caches. Those actions require their own authorised task. Where compatible
Used CSS services are available, saving settings can grant only the current
eligible administrator the connector's separate Used CSS clearing permission.

Activation enables the selected connector features on the saved website addresses.
New setups keep discovery compatibility on, leave alternative WP Rocket Codex
sign-in off, and select all three plugin integrations and Redirection.
The single GeneratePress connection is enabled immediately on a fresh installation. Settings can disable individual features. Reactivation on the same installation preserves
saved choices. The plugin binds to WordPress's saved HTTPS Site Address and
WordPress Address, not the request Host header or a client-supplied URL. A copied
database or changed address pauses the helpers until an administrator re-enables
them for the new installation.

This is an independent GPL plugin, not an official GeneratePress or WP Rocket
product. Its public source and releases are at:
https://github.com/krystoflp/church-website-connector
Changes in vendor interfaces may need a connector update.

== Setup defaults and MCP Adapter ==

The plugin's normal activation/deactivation controls replace the former master
"Enable the helpers on this website" checkbox. Reactivation resumes the selected
features and preserves individual choices. Existing paused configurations and
moved/copied websites stay paused until an administrator reviews and saves the
settings for that address. Deactivation does not revoke native provider keys.
The internal enabled/address binding remains a safeguard, not a checkbox.

For a new setup, the single GeneratePress method and its extended tool scope are
enabled during administrator activation. Review authorised GeneratePress clients: every authorised client gets the enabled
connector and allowlisted WP Rocket tools. Individual permissions and approval
requirements remain. Existing sites are not silently switched during upgrades.
Discovery compatibility remains on; alternative direct WP Rocket Codex sign-in
starts off. It can be enabled if a separately configured fallback is wanted.

The separate preferred dependency is the official WordPress.org MCP Adapter:
https://wordpress.org/plugins/mcp-adapter/ (slug mcp-adapter).
No adapter code or other vendor plugin is bundled in the connector ZIP.

On the Installed Plugins confirmation after single or bulk activation, or on the
ChurchWeb Connector administrator setup screen, a new setup makes one
automatic nonce-protected POST to install/activate that adapter if no compatible
loaded adapter is available. It reuses a compatible adapter supplied elsewhere,
or activates an already-installed compatible preferred adapter without downloading
another copy. Active outdated adapters are reported for update, not replaced.
Saving website settings or restoring defaults does not cancel a pending adapter
attempt. The automatic setup window expires after seven days; explicit setup remains
available. Ordinary page visits, REST/MCP requests and automatic connector updates
do not trigger installation. A deliberately deactivated adapter is not repeatedly
reactivated after setup completes. The administrator can explicitly retry later.

Only the activating administrator can see the welcome during the first day of a
new installation while setup is incomplete. Dismiss it without saving settings.
Dismissal leaves WP Rocket, Redirection and other dependency checks intact.
Upgrades and reactivation do not create a new welcome.

The missing-WP-Rocket setup warning is dismissible for each administrator on the
current website. Dismissal hides only that warning; other warnings and readiness
checks remain. WP Rocket is not required for the primary GeneratePress connection
or for MCP Adapter installation. If setup JavaScript is unavailable, use Installed
Plugins to install and activate the official MCP Adapter.

Setup requires native plugin installation and activation permissions, allowed
file modifications and the exact bound website. It uses WordPress's repository
API, upgrader and activation checks, accepts only the exact versioned official
MCP Adapter download address, and never accepts an arbitrary plugin or ZIP URL.
Automatic installation requires WordPress's direct filesystem method. Where
filesystem credentials are needed, use the native manual WordPress installation
link. No filesystem credentials are collected or stored by this connector.
Failures show a bounded explanation with retry/manual installation options;
uncertain/interrupted results require inspecting Plugins before retrying.

The adapter remains independent and has its own WordPress update controls. The
connector enables its native auto-update preference once only when newly installed
from connector 1.7.3 onward. It does not delete the adapter on uninstall or install
The SEO Framework, Code Snippets, WS Form Pro or commercial licences.

== Automatic updates ==

From 1.7.3, a newly installed connector selects WordPress’s normal automatic-update
preference once on first administrator activation. A separate MCP Adapter newly
installed by the connector receives the same default after its package is
validated. Existing connectors, existing adapters, upgrades, reactivation and
later administrator changes keep their saved preference. You can disable updates
on Installed Plugins at any time; the connector does not switch them back on.
Website policy and plugin-update permissions can prevent the initial default;
review the status panel and Installed Plugins if it could not be enabled.


From 1.7.1, ChurchWeb → Settings → Automatic updates includes Check for
updates now. This makes a fresh GitHub check, bypassing the success/failure cache,
and refreshes only this plugin’s WordPress update information. It does not install
an update. Use Update now on Installed Plugins when you want to install it.
A failed check reports an error and preserves the previous WordPress update offer.
The button requires settings and plugin-update permissions and a valid form nonce.
From 1.7.2, the result appears at the top of the settings page after the refresh.


Install version 1.5.0 or newer once, then open Plugins > Installed Plugins and
review the auto-update setting for ChurchWeb Connector. Enable it if desired on an existing installation. WordPress handles later
updates on its normal schedule, subject to hosting policy and working scheduled
tasks. The site's administrator can disable auto-updates using the same control.
Existing connector settings, connections and feature choices are retained.

The connector checks published stable GitHub releases; drafts, prereleases,
unpublished tags and development branches are not update sources. Each release
must include its versioned plugin ZIP and matching JSON metadata with compatibility
requirements and a SHA-256 checksum. Incomplete or malformed releases are rejected,
and the downloaded ZIP is checked before WordPress installs it. Update checks are
cached for 12 hours after success and 15 minutes after failure. If GitHub is unavailable,
the currently installed connector continues running.

Checks use GitHub's public HTTPS endpoints without GitHub credentials or a
WordPress sign-in. Ordinary web requests reveal the server IP and the connector's
User-Agent version; no website address, content or connection credentials are sent.
No WordPress roles, provider grants or auto-update preferences are changed by the
updater. Vendor plugin updates remain managed by their own update systems.

== Dependencies and compatibility ==

* PHP 8.5 or newer and single-site WordPress 7.2 or newer with the Abilities API.
* HTTPS Site Address and WordPress Address on the same DNS host, without custom
  ports. Different paths on that host, including subdirectory sites, are supported.
* GeneratePress AI, an active GeneratePress One licence and GenerateBlocks 2.5.2 or
  newer. Pro authoring needs the corresponding licensed plugins.
* MCP Adapter 0.7.4 or newer, or any higher minimum required by GeneratePress AI.
  A bundled adapter can satisfy this when its loaded version is verifiable.
  On an older adapter, connection status remains available for diagnosis.
* WP Rocket is optional for the primary GeneratePress connection. An active
  licensed release is required for its cache tools and alternative gateway.
  The connector also checks for WP Rocket's
  native MCP OAuth library. That library supports the separate WP Rocket gateway;
  its presence does not mean the primary GeneratePress connection uses WP Rocket
  sign-in. No additional third-party OAuth plugin is bundled or required.
* The optional GeneratePress bridge supports GeneratePress AI 1.0.x and its native
  OAuth/MCP classes. Unsupported versions pause that bridge.
* Used CSS clearing supports stable WP Rocket 3.24 or later with Remove Unused CSS enabled.
  Other versions pause that operation pending compatibility review.
* Optional Redirection tools support stable Redirection 5.11.0 or later with its
  native REST and matching interfaces. Tested on 5.11.0.

Missing dependencies and identifiable outdated adapters produce administrator
warnings. Dependencies, commercial licences and vendor MCP servers are not bundled
or replaced. Local readiness, the client’s OAuth support, native sign-in and the
connected account's permissions must all be checked on the intended website.

== Optional SEO, snippet and form integrations (1.6.0) ==

New setups select all three integrations in ChurchWeb > Settings. Existing
websites keep their saved choices, including off choices; missing integration
flags in older configurations remain off. Each switch remains independent. Refresh the
connected client's tools after saving. Both the existing MCP connection and six
fixed authenticated REST endpoints expose the same protected operations. All
require an administrator on this connector's bound website plus native plugin
permissions. No new role, licence or OAuth grant is created.

Supported and locally tested native plugins:
* The SEO Framework >=5.2.3 <5.3. Category robots, page/post titles, descriptions,
  canonical URLs, robots flags, social metadata and search/archive exclusions;
  selected site-wide homepage/title/social/indexing and sitemap settings.
* Code Snippets 4.2.0 or later. Tested with Free 4.2.0. List/read, create inactive, edit,
  activate, deactivate and move site snippets to Trash. Locked/trashed/network
  snippets and permanent deletion are excluded. PHP syntax is checked during
  preview; native validation during apply can execute code. Activation and edits
  to active snippets require explicit code-execution approval and
  acknowledge_code_execution=true. Syntax validation cannot establish safety.
* WS Form PRO >=1.12.28 <1.13. List/read form designs, create
  drafts, edit labels, fields and layouts, add/update/remove fields, sections and
  tabs, and publish/unpublish. Selected per-form settings are label_render_off,
  submit_on_enter and invalid_field_focus. Use update with configuration alone to edit one existing
  email, message or database action or per-form spam protection. Read configuration
  and audit privately. Conditional routes are inspection only. Expiry mode can
  affect previously dated entries even before publication. Review before saving.
  Use update_field for autocomplete, min_length, max_length and feedback.
  Native deletion repairs references to removed design items. Submission responses, exports, resend actions,
  notification credentials, licence settings and global WS Form options are not
  exposed. An explicit publication preview names the form and links to its WS Form
  editor. Review the actions, notification destinations, conditional rules and other
  native settings there before approving publication of the complete saved draft.
  Each design preview explains whether applying it saves a draft or
  publishes a change to the current public form. Automatic edits stop if the form already has unpublished changes. Save draft edits with automatic publication off, or review and explicitly publish the pending draft first. A change
  to automatic publication requires a fresh preview for a published form. Editing it
  with automatic publication enabled requires native publish_form permission.
  New-form previews include WS Form’s standard consent checkbox and Submit
  button. The connector verifies the saved draft against the reviewed layout.
  If creation stops after a form has been allocated, inspect the returned form
  ID in WS Form before starting another creation.

Version ranges are guards, not claims that every version in a range was tested.
Unsupported/missing native interfaces pause the integration. A selected helper
for an absent plugin displays "Not active—helper waiting"; absence is not a setup
error. Selecting a helper does not install or activate its vendor plugin.
Activating a compatible vendor plugin later makes its selected helper available
to existing authorised connections, still subject to native permissions and
preview/approval requirements. Only the documented
editable subset is available; use integration-capabilities for exact schemas.
WS Form field metadata follows its native AI schema (for example required='on'
or ''), and preserves existing IDs/types in full-design updates. Use structural
operations for adding/removing items. Creation accepts up to 20 tabs, 100 sections and 100 requested fields. Whole-design edits accept the existing structure, including native controls. The 256 KiB payload limit applies; lists return at most 50 items per request.

MCP ability names (prefix church-connector/):
* integration-capabilities
* list-integration-items
* get-integration-item
* preview-integration-change
* apply-integration-change
* discard-integration-change

REST paths use /wp-json/church-connector/v1/integrations/<ability-name>.
Capabilities/list/get use GET; preview/apply/discard use POST. Use standard
WordPress authentication over HTTPS: existing cookie sign-in with a REST nonce,
or an authorised account's Application Password where an external REST client
needs it. MCP clients continue using the existing native connection; they do not
need a new REST credential. Anonymous access is denied. Raw Abilities REST
execution is hidden, so it cannot bypass the preview workflow.

Every request identifies the exact saved site_url. Item requests include
integration (seo-framework, code-snippets, ws-form), kind (post,
category, settings, snippet, form) and integer id. SEO settings use id=0. Read the current state_hash,
preview one operation with changes, review its returned diff and effects, then
apply preview_token with approved=true only after the user's approval. Creating
snippets/forms uses id=0 and operation=create. Publishing and snippet activation
need separate previews; a new form is a draft and a new snippet is inactive.

For The SEO Framework from Connector 2.7.0, use kind=category and the exact
category ID without a section, or kind=post for a post or page. Read the
current values and preview only the fields you intend to change. Native
noindex, nofollow and noarchive use 1 to restrict, 0 to inherit and -1 to
request the opposite. Category reads include predictions for both the first
and later pages. Native protections and frontend filters can affect output.

Set nosnippet or noimageindex to true to add that directive to the same
robots tag. False clears the selected override. The Connector keeps these
two choices in protected post or term metadata. Nosnippet replaces the native
snippet length while active. Image preview settings are preserved. Public
output requires an active, bound Connector and The SEO Framework as the only
supported SEO provider. Disabling editing alone preserves the directives.
Verify the signed-out HTML after clearing relevant caches. Archive choices
cover pagination. Check individual posts, pages, feeds and PDF headers separately.

One integration preview per account expires after 15 minutes. Tokens are bound
to the account, website, installed plugin version and current item/settings state;
replacement, expiry, site moves, disabled switches or changed state prevent use.
Native permissions are rechecked before execution. Only token hashes are stored.
A per-item connector lock and single-use consumption prevent duplicate connector
writes; native editors are not locked. Saved results are read back. A failure may
follow a partial native change: inspect the item before retrying. The bounded
50-entry audit stores field names and outcomes, without code, values or tokens.
Uninstall removes connector previews/audit and preserves native plugin data.
Approval is an acknowledgement supplied by the client, not a separate human
confirmation screen in WordPress. Assistants must obtain actual user approval.

== Authentication and access ==

The primary connection uses GeneratePress AI's native OAuth flow. GeneratePress AI
1.0.x issues a non-expiring, individually revocable key for its MCP endpoint. Keep
it in macOS Keychain or the client's secure credential store. Revoke unused access
in Settings > GeneratePress AI. Enabling the bridge extends the tool list for
EVERY authorised GeneratePress AI client on that website, including existing
connections. It does not grant new WordPress roles or bypass target permissions.

The alternative WP Rocket connection uses WP Rocket's own sign-in, consent,
token and renewal handling. Its credentials are separate from GeneratePress's.
The optional Codex helper adds only the exact official client identity through
WP Rocket's native trust filter:
https://chatgpt.com/oauth/codex/client.json

This identity represents the shared Codex application, not a person, device,
project or chat. Trust permits sign-in requests, not automatic website access.
Each connection still requires an authorised WordPress account and native consent.
Other chats with access to an authorised connection can use its permissions; this
plugin does not enforce project isolation. It does not store WordPress passwords
or copy provider credentials into project files.

The discovery compatibility helper yields only the two exact root discovery
documents already handled by WP Rocket, with or without trailing slash. It leaves
GeneratePress's namespaced discovery and both native authentication providers
intact. The bridge uses GeneratePress's supported ability-list filter; it does not
replace OAuth, re-register vendor callbacks or expose arbitrary abilities.

The tested client is native Codex desktop. ChatGPT web and other clients must
support the relevant provider's OAuth flow; browser ChatGPT sign-in is not claimed
verified. Codex trust does not automatically trust a different client. Do not
weaken client verification to work around an authentication error.

Disabling the bridge removes its extra tools; it does not revoke native keys.
Deactivating or uninstalling the connector does not revoke access previously
issued by either provider. Use each provider's own connection controls to revoke
its authorisations.

== PDF uploads ==

church-connector/upload-pdf uploads an actual local PDF to the Media Library
through the selected website connection. Enable the checkbox labelled
"Enable page, post and media details and PDF uploads through this website connection".
The connected user needs the native upload_files capability. No separate REST
password, role change or additional sign-in is needed.

The settings page shows PDF upload readiness for the current administrator and
the effective website size limit. This is a local permission/readiness check,
not proof that a client has discovered the tool or completed an upload.

Supply the exact bound site_url, a PDF filename and canonical data_base64 read
from the file itself. Do not supply a local path, data URL or remote download URL.
The maximum decoded size is 10 MiB (10,485,760 bytes), or the website's upload limit
if lower. Hosting and client request limits may be lower still.

Checks cover safe filenames, canonical base64, the PDF header/end marker, fileinfo
MIME where available and the WordPress MIME allowlist. One fixed internal POST to
/wp/v2/media preserves native core REST permissions and upload policy filters.
Saved bytes are verified against the original using byte count and SHA-256.
These are file-type/integrity checks, not a full PDF parser or malware scan.

Optional title, caption and description are plain text. attach_to must identify
an existing non-attachment/non-revision post the account can edit; this can be a
page or post. The result includes attachment_id, the public file URL, saved
filename, MIME type, byte count and SHA-256. Existing image upload tools are
unchanged.

An authorised new PDF upload creates a public Media Library attachment directly;
it does not use an existing-item metadata preview token. Later edits to supported
attachment details use the metadata read/preview/apply workflow below. Repeating
an upload creates a new attachment, so inspect the Media Library before retrying
an uncertain result.
The tool does not publish pages, change account grants or clear caches. Uploaded
PDFs remain in the Media Library if the connector is uninstalled.

== Page, post and media metadata ==

The metadata tools are church-connector/rest-capabilities, get-item-details,
preview-item-update, apply-item-update and discard-item-update. All tool names
use the church-connector/ prefix. They are available through the primary
GeneratePress connection when the bridge is enabled, or the alternative native
WP Rocket gateway. These tools are enabled by default on an enabled installation,
including updates from 1.0.0. The settings checkbox for page, post and media details
and PDF uploads controls both metadata tools and PDF uploads.

Supported page/post details include title, excerpt where supported, slug, featured
image, comments/pings, categories/tags for posts and parent/order for pages.
Existing media supports plain-text title, alt text, caption and description.
The fields returned by get-item-details are authoritative for that item's core
REST controller. Use GeneratePress for block content and draft authoring.

Read the item and use its current state_hash when creating a preview. Preview
returns a normalised before/after diff without updating the item. Review it before
applying that account's preview_token with approved=true. The token expires after
15 minutes; a changed item requires a fresh read and preview. One pending metadata
preview is retained per account, separately from Redirection previews.

Apply rechecks native permissions, exact website identity, expiry and the latest
item state. Only the token hash is stored; a conditional claim consumes the exact
preview before writing. A new preview replaces the previous one. Previews can be
discarded, and WordPress cron removes expired records. Per-item locks serialise
connector writes; unrelated WordPress editors are checked optimistically.

Internal rest_do_request calls retain the signed-in WordPress user, native REST
validation, sanitisation, permission callbacks and relevant policy filters. Only
fixed core routes and declared metadata fields are used. Content, publication
status, scheduling, author, arbitrary meta, users, plugins and settings are outside
this metadata write allowlist. No arbitrary URL/route proxy is provided.

Native filters can normalise values, and an error may follow a partial change.
Inspect the returned item/error before retrying. The bounded metadata audit keeps
50 results with UTC time, user ID, item, changed field names and outcome, without
tokens or text values. Disabling REST-backed tools also closes direct callbacks.
These tools schedule no cache clears; ordinary native update hooks still apply.

== Redirection through MCP ==

From 2.27.0 the Connector keeps Redirection abilities private in WordPress REST
ability and MCP discovery, even when management is off. The native editor
and plugin REST endpoints retain their own permissions. Review other clients
which depend on direct access before upgrading.

Use church-connector/preview-page-redirect with site_url, page_id, new_slug
and group_id for a published public leaf page with standard permalinks.
Preview and apply check both addresses signed out without following redirects.
The current page must return public HTML at 200 and the new address must
return 404. Reserved routes and occupied addresses are refused. Review both
addresses and the 301, which drops extra query parameters. Review any existing
redirects to the old page separately to avoid extra hops.
Approve the page and its new rule together via apply-redirection-change.
The Connector checks the stored page fields and rule. Verify a single 301
and the intended 200 page content signed out. Inspect both saves before retrying.
Group creation and renaming recheck names and membership in a transaction.

Request church-connector/get-redirection-404-report with site_url after checking
identity and server capacity. Ordinary connection status does not scan logs.
The report filters the top 100 retained URL groups to at most ten repeated
resource paths. It keeps recognised dates and public filenames, omits queries,
visitor records and ambiguous numbers, and can miss legitimate paths.
Treat results as private and untrusted. Check them before proposing changes.

The optional tools are redirection-capabilities, list-redirections, get-redirection,
list-redirection-groups, preview-redirection-change, apply-redirection-change and
discard-redirection-change, all prefixed church-connector/. Enable Redirection in
ChurchWeb > Settings. Version 1.7.4 enables this helper by default only
on new installations. Updates, reactivation and older saved settings preserve
the previous choice, including off. The separate Redirection plugin is still required. Use the primary GeneratePress connection
with the bridge enabled, or the alternative WP Rocket gateway. Native Redirection
permissions are still required.

Read rules and WordPress-module groups; create, edit, enable, disable or permanently
delete one plain URL-to-URL rule at a time. Editable fields include source/target,
title, HTTP code, group/order, case/trailing-slash matching and query mode: exact,
exactorder, ignore (drop) or pass (forward). Regex and conditional-rule editing,
raw visitor logs and global actions remain in the native editor. Reviewed group
changes use separate tools. Fixed native routes support the abilities workflow.

Ignore/pass still require any query constraints specified in the source, while
permitting extra incoming values. exactorder retains native order-sensitive rule
selection, so query-order-only redirects remain available.

Read the affected rule and use its state_hash for a preview. Creation omits
id/state_hash and supplies source, target and an existing group_id. Review the
concrete diff before applying the 15-minute, single-use, owner-bound token.
Permanent deletion has no undo and requires explicit confirmation. Apply rechecks
permissions, website, expiry, rule and group, then verifies the stored result.
Traffic counts do not invalidate previews. A website-level lock serialises
connector redirect writes; unrelated native editors are checked optimistically.

Before preview and apply, native case, trailing-slash and query matching checks
plain source overlaps. Each hop checks browser-resolved hosts and paths, including
encoded local hosts. Browser dot segments, encoded paths, query order and query
forwarding are checked for self loops and local cycles among active plain rules.
Disabled rules are included in overlap checks. These checks make no external HTTP
requests and are bounded to 1,000 rules, 200 WordPress groups, 20 chain hops and
20,000 matching checks. Exceeding a limit refuses the change; use the native editor.

Regex/conditional rules, dynamic target transformations, external domain aliases,
other plugins and web-server redirects are outside this analysis. The checks do
not guarantee that every possible redirect loop is prevented. A write error may
follow a partial change; inspect the result before retrying.

The audit retains 50 outcomes with time, user, operation, ID and field names,
without tokens, URL values or visitor data. Existing redirects survive uninstall.
These tools clear neither page cache nor Used CSS. Use the website's WP Rocket
tools separately when needed. No automatic timed redirect or front-end layout
change is introduced.

== Used CSS ==

church-connector/used-css-status is read-only; church-connector/clear-used-css
changes generated CSS and associated page cache. Both use the primary GeneratePress
connection with the bridge enabled, or the alternative native WP Rocket gateway.
Reading connection-status or used-css-status does not clear anything.

An eligible administrator can receive church_connector_clear_used_css when the
helper is enabled with compatible native services. Clearing also requires both
manage_options and rocket_remove_unused_css. Other administrators are not granted
access automatically; an eligible administrator can save settings to obtain their
own grant. Execution rechecks permissions and readiness.

Prefer the smallest effective scope. Supply a published page or post ID
without a password and the exact verified website address. A page clear
checks generated desktop and mobile records and the associated public page
files, including same-page query variants. The two page tools distinguish
plain WordPress permalinks such as ?p=123 and ?p=456. Ambiguous selections
stop before clearing. Large selections and unavailable services may also
prevent a clear. Neither page tool refreshes minified assets.

If a substantial visitor display issue is likely to be fixed by clearing
Used CSS and page isolation fails with shared_cache_path, follow applicable
standing approval unless explicitly restricted. Recheck the website, readiness,
permissions, lock and cooldown. Send a separate authorised request with
scope=site and confirm_site=true and omit post_id. Never automatically widen
a page request. The confirmation acknowledges scope. Native permissions and
client authorisation remain required.

The operation uses an atomic lock, a 60-second cooldown and a local audit of the
last 50 executions: UTC time, user ID, scope, URL and result. This connector sends
no telemetry. Failure may follow partial clearing; inspect before retrying. Used
CSS regeneration is asynchronous and must be verified separately. Clearing page
cache alone does not clear Used CSS.

The manual operation is under Tools > Church Website Used CSS. The connector does
not schedule clearing or trigger it automatically after content edits.

== Existing helpers, rollback and uninstall ==

When an older all-saints-used-css or church-toolkit-used-css helper is active,
the connector waits before advertising replacement Used CSS abilities. Keep an
administrator browser session open, deactivate the older CSS helper, then save
ChurchWeb Connector settings and verify the replacement's read-only status through
the intended connection. Retain the original ZIP and plugin until verified.
A clearing test requires separate authorisation.

The old discovery/trusted-client helper can be deactivated after the replacement
and native sign-in discovery are verified. Preserve a working recovery session
and sign-in path during migration. Before changing between connection providers,
verify the replacement connection and required tools before retiring the old one.

To roll back an update, use the previous connector ZIP from an administrator
session, then verify the configured connection. If reverting to the older separate
helpers, review which bridge tools will disappear before deactivating this plugin.
Uninstall removes only connector settings, recorded Used CSS grants, previews,
locks, cooldowns, audits and expiry events. It preserves uploaded PDFs, other media,
page/post content, redirects, legacy-helper data, native licences and provider
credentials. Native authorisations must be revoked through their own providers.

== Review several block edits on a draft ==

Use church-connector/get-details-blocks on the ordinary draft post or page,
then request source_blocks for the intended numbered blocks. Each replacement
keeps its registered type and nesting. Run assets/validate-draft-blocks.js
with the site's WordPress editor registry. Its validateDraftBlocks(edits,
version) function accepts block numbers and replacement markup. Pass the
result and current state_hash to church-connector/preview-draft-block-edit.
Review every before and after, then confirm the single preview with
church-connector/apply-post-edit. A concurrent edit requires a fresh review.

Inspect the saved draft preview to verify the requested visible result. For a
recording check the video ID in the selected player's iframe. Saving the draft
and verifying its player are separate checks.

== Review and replace legacy GenerateBlocks ==

From 2.15.0 an explicit instruction to migrate a specific page or sections can cover saving the verified independent draft and transferring a complete match. Honour holds and narrower instructions. Review every preview and check the saved draft against the reopened editor result. Require the saved migration marker. Exclude removals. Use pair, compare and auto_review with the same session, pair_id, draft_id, comparison_sha256, approved, editor_verified, recovery and all checks passed. The trusted administrator client must verify every width, accessibility, behaviour and destinations. WordPress binds the reported result to the current saved pair and cannot inspect local captures. Include automatic_pair equal to pair_id in migration_review on the exact transfer. Apply once and check the recovery revision, retained draft and fresh and cached public views. Stop for differences or unresolved checks. Manual reviews and risk exceptions retain their separate approvals.

From 2.7.0, church-connector/get-details-blocks groups legacy GenerateBlocks under legacy.sections. Use the bound site_url, kind, id and root block number with church-connector/get-legacy-block-migration. Inspect the exact source, dependencies, possible CSS selectors and blockers. Check shared styles and external uses independently. Unknown or unsupported blocks need manual review.

Keep a recovery copy and a rendered baseline. From 2.8.0, open a separate saved draft with full markup permissions under the same account as MCP. Resolve locks, autosaves and unsaved changes first. In the editor open ChurchWeb, choose the assessed root and select Prepare block migration. Inspect the source, dependencies, steps and proposed markup. Nothing is saved to the draft. Within 15 minutes use church-connector/get-legacy-block-migration-result with site_url, kind, id, state_hash, block and section_id. Only the latest preparation is retained per user on this site. Send all edit fields including editor_receipt with the same draft target and state_hash to church-connector/preview-legacy-block-migration. If the result expires or anything changes, reopen and prepare again. Each section is limited to 64 KiB. Review the complete before and after, then use church-connector/apply-post-edit once with explicit approval. Reopen the saved draft in the editor.

Compare responsive page and section screenshots, computed styles, dynamic content, keyboard behaviour and accessible names in equivalent page contexts. Stop the comparison on missing evidence or unexplained differences. For a manual transfer removing legacy instances, preview-page-body-transfer requires migration_review with comparison_sha256 (the evidence file digest) and true values for appearance, behaviour, accessibility and recovery. These are reviewer confirmations. The server cannot perform a visual review. Obtain separate publication approval, retain the recovery revision and check fresh and cached signed-out output.

From 2.10.2, status reports only the requested page. Resolve differences for the saved pair with a full matching comparison. Retrying or letting the session expire cannot clear a known difference. Resume and reassess if a decision no longer has a matching recent activity record.

From 2.10.3, a pair response with analytics_diagnostics enabled supports google-analytics-blocked for each affected side. A comparison client can collect supplementary captures while the browser blocks the Google Analytics 4 loader. Report incomplete even when all widths look identical. The captures cannot verify analytics or its effects. Inspect all differences, keep other external resources blocked and stop for unrelated failures. Never claim an evidence match or apply an automatic repair from this result.

From 2.10.1, an interrupted automated comparison can report incomplete through prepare-card-migration with the current session, page, draft_id, pair_id and limited diagnostics. Report only the side, directive and resource category. Keep private URLs and tokens out of reports. Check status and resume with fresh page states after correcting the cause. A grant alone proves no comparison.

If visual evidence is unavailable for a saved card conversion, the administrator may keep the hold or request assess_exception. Verify the saved editor result first. Show the exact body change, both pages, public URL, passed, failed and unavailable checks, consequences and recovery plan. Only after explicit acceptance use accept_exception for that assessment. Pass the returned migration_exception alone in place of migration_review for the transfer preview. Never attest to missing evidence. Reassess after expiry or changed states. Obtain separate publication approval, retain the recovery revision and check fresh and cached public results.

Only when requested, an administrator may call church-connector/get-legacy-block-inventory with site_url and requested set to true. Resume on that site and account with next_cursor as cursor. Each read examines up to ten items and 1 MiB of saved content in the reported editor types. Check batch_issues, total_skipped, unknown blocks and complete. This scan never converts or schedules anything.

== Weekly posts with PDFs ==

Use the native GeneratePress connection with the connector bridge and REST-backed
tools enabled. Upload or locate the PDF in the site's Media Library and copy the
previous post as a draft with its category. Use church-connector/get-post-workflow
to read the exact post, numbered File blocks and state_hash. Review and apply the
PDF replacement preview with the attachment ID and a descriptive plain-text label.
Use the next state_hash to preview and save the site-local date. A date-only value
means midnight. Saving a date keeps the post a draft.

When ready, preview publication separately. Review the title, ID, date and File
block links. Before publishing or scheduling, show the complete wording of a short
draft and any saved excerpt. For a long or complex draft, give the signed-in
WordPress preview link and identify what to check. The editor also displays the
saved excerpt. Obtain explicit approval for this review. An explicit current or past date
is required for immediate publication. Use the separate scheduling workflow
for future dates.
Read back the published status, date, category and permalink. Connector previews
expire in 15 minutes and are tied to the signed-in account, exact website and
reviewed saved state. One post, metadata, editorial or menu preview per account can be pending.

== Editorial and navigation tools ==

Search editable media by filename, title, MIME type or upload dates. Find posts
by category, date, status or text. Use a reviewed preview to schedule, reschedule
or cancel a post or page, or to publish a draft page immediately. The apply tools
verify the saved date and native WordPress publication event where applicable.
Date-only searches include midnight on the first day. A repeated-hour schedule
can be cancelled using its saved UTC instant. If a page move affects more than
100 descendants under pretty permalinks, use the native editor to review it.
Compare and restore a saved revision's title, content and excerpt. Preview
adding, relabelling, retargeting or moving a link in an existing classic menu.
Inspect locations, exclusions and audiences for GeneratePress Premium Elements.

Use preview-unpublish with the current get-publication-workflow state_hash to
review taking one published post or page out of public view. Show its former
public URL and any dependencies. Obtain explicit confirmation before calling
apply-unpublish with the token and confirm_unpublish set to true. Check the
saved draft, then check the former URL and affected public listings signed out.
Review existing links separately. Media Library files can still be served at
their direct URLs. Review assigned home and posts pages, pages with published or
scheduled descendants, and custom permalinks WordPress cannot match to the item
in WordPress administration.

== Reviewed design and Redirection administration ==

Use the native GeneratePress connection to preview design changes for Block
Elements and GenerateBlocks Pro forms, overlays and conditions. Review the
current item and its known usage before approving. Redirection administration
adds filtered rule search, exact-path log counts, group management, selected
batches, reviewed matching defaults and portable plain-rule import/export.

== Privacy & Cookies ==

Use Overview to check the current site and independent scripts. In Set up, inspect selected sources, choose services, edit the notice details and try the local visitor simulation. Open a detected source in a new WordPress editor tab. Check again after any approved changes. A Google tag warning lists the accessible sources, including shared content. A successful repeat check opens a comparison without applying it. Saving a private draft cannot enable a service. Confirm deletion separately to remove a saved draft. Rejecting analytics alone leaves one-off items open on the current page. Compare each current and proposed value and apply a current review within ten minutes. If a review changes, return to Overview and compare again. Verify public pages separately in Checks and history.

Temporarily suspend managed services keeps the configuration and blocks new managed loads. Independent code and pages already open may still run. Review and reinstate services prepares a fresh comparison. Check signed-out behaviour after applying it.

Off by default. Review external sources, replace automatic embeds with ordinary links, disable original trackers and verify anonymous output before enabling. Configure ChurchWeb > Privacy & Cookies on a bound HTTPS site. Save a local published information page and a permanent footer link as fallbacks. Use a normal link with class cwc-video and URL https://www.youtube.com/watch?v=VIDEO_ID or class cwc-map with a Google Maps directions link and visible address. Register each allowed item in settings. Links remain usable without this plugin. No provider is contacted by the module until an applicable choice. Confirm disclosures, evidence, removal arrangements, retention and provider behaviour separately. Independent scripts remain outside these controls. Never infer legal compliance from a successful settings check.

== Changelog ==

= 2.27.0 =
Redirection 5.11.0 or later provides native abilities for reviewed redirects, page moves and filtered 404 reports.

= 2.26.0 =
Post Expiry adds a timeline, simultaneous category changes, independent scheduling and review of dependent changes after an interruption.
Guided Privacy & Cookies setup, private drafts, local visitor previews, explicit check outcomes and reviewed reinstatement.

= 2.25.0 =
Optional site-specific privacy controls for analytics, maps and videos.

= 2.24.0 =
* Inspect selected plugins, preview and apply individual deactivations, recovery and permanent removal. Both change controls default to off. Require a trusted administrator, separate approval, verified recovery evidence and fresh checks after changes.

= 2.23.0 =
* Condition rows in the full inventory include condition_usage. Values are in_use for references from active snippets, inactive_only for links from inactive snippets alone and unreferenced for no links outside the trash. Activation and trash state remain separate. This reports references, not whether a condition evaluated to true.
* Reuse local dependency diagnostics within a status report and refresh them for every new report.
* Combined a compact connection report with active or full inventory in one call. Inventory pauses under resource pressure unless an administrator explicitly overrides it for that request.
* Added a read-only site inventory of installed plugins, themes and Code Snippets metadata. The active plugin list remains available. Plugin lists refresh without triggering update checks. Snippet reads verify site metadata without fetching source.

= 2.22.0 =
* Stop repeated search failures, distinguish empty and excluded documents from missing entries, and invalidate approvals after indexing settings change. Refuse a reset of a working index without evidence of usable first-batch text.
* Keep existing crawler restrictions on verified The SEO Framework 5.2.1 and 5.2.2 output. Editing requires 5.2.3. Report unavailable directives independently of editing and attribution.
* Check GenerateBlocks before conversion, reject unstable integration releases and distinguish effective PDF exclusion from Imagify version support. Report inactive and missing cache plugins with a loaded drop-in.
* Memcached status requires Object Cache 4 everyone 2.4.0 or later with a matching active drop-in. The Connector never rewrites the drop-in.
* The SEO Framework is now the only supported SEO integration. Retired the provider comparison tool and the legacy provider switch. Existing third-party data is preserved.
* Support compatible stable Relevanssi Standard 4.28.x releases from 4.28.13. Recheck interfaces, site, permissions and index state before changes. Explain blocked operations without logging search terms.
* Require GenerateBlocks 2.5.2, Imagify 2.3.6, The SEO Framework 5.2.3 and WS Form PRO 1.12.28 for their integrations. WP Rocket stays at stable 3.24 or later.

= 2.21.0 =

* Recognise native single-field comparison and validity defaults. Mark incomplete rules for review.
* Allow one validated email field as the sole To recipient. Identify To and Reply-To fields separately during private review. Require draft-only routing edits.

= 2.20.0 =

* Accept blank optional Reply-To settings and identify notification mapping and trigger warnings by action.
* Review form access, supported comparisons, validation resets, conditional actions, readiness and configuration fingerprints privately.
* Compare both saved copies before publishing. Unsupported rules or unresolved action references require native review.
* Preview a draft-only rule change or choose a published WS Form style for one form. No change to the shared style.
* Compare stored SEO overrides and inspect duplicate public metadata.
* Review a measured spacing correction for leading empty headings in a separate GenerateBlocks draft.

= 2.19.0 =
* Review generated WS Form actions and create drafts without email.
* Schedule and cancel removal of one category from a published post.
* Audit crawler directives, download headers and sitemap exposure.
* Inspect saved Page Hero and Layout title suppression.

= 2.18.0 =
* Record which page failed a comparison and why, using fixed diagnostic codes without private response data.
* Recognise supplementary recording layout checks from the private runner. These checks leave the comparison incomplete and grant no approval.

= 2.17.0 =

* Diagnose a refused discard_existing preview with diagnose-yoast-discard, id and draft_id. Reports checks and safe next steps without exposing post contents, staging a preview or changing either post. A separate preview and approval remain required.

= 2.16.0 =
* Review specific empty heading removals and aligned layout differences separately from automatic migration matches. Diagnose differences and preview isolated draft corrections.
* Preview recoverable discard of an existing unmanaged Yoast rewrite with action discard_existing. Inspect both contents, then approve once through apply-yoast-republish. Verify Trash, links, original and assets. No adoption for publication.
* Explain missing and inconsistent rewrite records.

= 2.15.0 =

* Automatically review matching authorised migrations of sections and card grids before transfer. Preserve manual and exception safeguards.

= 2.14.2 =

* Verify conflicting WP Rocket version metadata against the public plugin changelog. Recognise current installations without a download package.

= 2.14.1 =

* Report why a fresh WP Rocket offer failed verification without exposing vendor data. Cached versions never authorise a download.

= 2.14.0 =
* Check WP Rocket capabilities on stable versions from 3.24 onwards without an upper version limit. New series still require approval to install.
* Automatically install WP Rocket patches within the same series. Hold changes to either of the first two numbers for explicit approval. Check the licensed WP Rocket offer and install a selected stable version through the administrator connection.

= 2.13.0 =

* Upload and verify Excel workbooks and replace individual File block downloads.
* Preview and separately confirm permanent customer-requested removal of individual media files without a replacement.

= 2.12.0 =

* Recheck editing conflicts, query results and comparison evidence. Release a new review marker only after a verified draft save refusal.

* Assess legacy sections, validate one combined editor conversion in an ordinary draft, compare the saved result and review it before separate publication approval.

= 2.11.0 =
* Guard header and footer replacements, recover interrupted edits and schedules, and check the image before saving alternative text.
* Enable daily revision cleanup with protected minimum and age limits and administrator review.
* Preview, create, edit, place, publish, disable and restore classic GeneratePress Hooks. Inspect tracking and legacy code.
* Reuse selected poster transcripts in category and search excerpts.
* Schedule optional post withdrawal or category changes and review their history.
* Save alternative text separately when it is the only attachment change.

= 2.10.4 =
* Administrators can request the saved source of one editable classic GP Premium Hook as untrusted text. The reader checks for common secret markers and never executes the source. Review only hooks suitable for sharing with your client.

= 2.10.3 =

* Allow an isolated comparison client to report a blocked Google Analytics loader while collecting supplementary visual and interaction evidence. Keep the comparison incomplete, retain differences and require separate decisions for outstanding risk and publication.

= 2.10.2 =

* Require MCP Adapter 0.7.4 or later. Keep connection status available on older running adapters for recovery.
* Keep known card differences on hold across retries until a matching comparison is recorded. Keep status specific to the requested page.
* Verify saved risk decisions before recording completion. Require the corresponding activity entry when using a decision.

= 2.10.1 =

* Record incomplete card comparisons against the current pair with limited diagnostics. Resume with fresh checks.
* Let an administrator review and explicitly accept missing visual evidence for one saved card conversion. Keep a separate transfer preview, publication approval, recovery revision and public checks.

= 2.10.0 =

* Support automated private comparison with a bound page pair, dynamic destinations and revalidation.
* Preview restoration of a converted grid's original row gap on an authorised draft. Require fresh comparison and separate publication approval.

= 2.9.1 =

* Verify ordinary Yoast duplicate relationships during card comparison. Explain blocked reviews and retain unrelated sessions.
* Compare migration in ChurchWeb with protected paired views and private operator evidence before separate approval.

= 2.9.0 =
* Prepare, validate and review independent dynamic card drafts with an isolated editor and a protected comparison. Keep publication separate.

= 2.8.0 =
* Prepare a single legacy section inside the draft editor and retrieve it for separate MCP review. No automatic edits or publication.

= 2.7.0 =
* Review and restore category robots settings in The SEO Framework. Control nosnippet and noimageindex independently on posts, pages and category archives.
* Report version-blocked features in ChurchWeb, REST and MCP, including an explicit warning if the original author may remain in structured data.
* Move administrator settings to ChurchWeb and preserve old bookmarks.
* Credit the existing WebSite organisation on posts by default for supported The SEO Framework versions. Preview the change, restrict it to selected technical accounts or switch it off.
* Identify legacy GenerateBlocks, inspect a single section and preview an editor-validated draft replacement. Require a comparison review for page transfers removing legacy blocks. Add an optional read-only inventory.
* Administrators can use church-connector/lookup-css-selector to check a class in the active child stylesheet and published Additional CSS independently of cache optimisation. The same lookup reports installed child and parent theme names and versions. With a child theme it reads the signed-out homepage once for the stylesheet ver parameter. Unconfirmed versions return null.

= 2.6.0 =
* Added category robots controls for a previously supported provider.

= 2.5.1 =
* Require Relevanssi Standard 4.28.12 for detailed search checks and index management. Report minimum_version even when the plugin is absent or unsupported. Later versions require review. Other Connector tools work without Relevanssi.

= 2.5.0 =
* Add administrator-only search coverage, settings, storage and optional search probes for Relevanssi Standard 4.28.10 and 4.28.11 on bound single sites.
* Preview and confirm count refreshes, missing or selected documents and resumable full builds in batches of ten. Initial and rebuild clear the index. Search can be incomplete until all batches finish. No automatic indexing jobs.

= 2.4.0 =

* Review WS Form routing, storage, expiry, spam and confirmation settings. Check configuration separately from delivery. Update accessible field feedback, lengths, autofill and responsive widths.

= 2.3.2 =
* Limit the dismissible welcome to new installations with unfinished setup. Keep all plugin warnings unchanged.

= 2.3.1 =
* Refresh readings requests a new sample on every click, including when already viewing the resource panel.

= 2.3.0 =
* Added administrator and MCP resource diagnostics with shared warnings and manual refresh.

= 2.2.0 =
* Preview and clear site-wide WP Rocket optimised CSS and JavaScript through GeneratePress with separate authority, permission checks and local verification.
* Add optional daily page and post revision retention with configurable age and minimum history, a read-only preview and last cleanup results.

= 2.1.1 =
* Include matching desktop and mobile query variants in single-page cache and Used CSS clears. Check local files and generated records and refuse ambiguous selections.
* Clarify the separate authorisation and confirmation required for a whole-site Used CSS clear.
* Request only the fields needed for metadata checks through the existing WordPress REST controller.
* Load editorial helpers on demand on public requests. Reduce repeated address parsing and settings reads while checking the current website and permissions on every operation.

= 2.1.0 =
* Review and apply a single existing Custom HTML block’s inner source, including scripts and styles, with unfiltered_html and item edit permissions.
* Review, save and restore the classic GeneratePress Premium footer copyright through the native connection.

= 2.0.0 =
* Check OAuth discovery paths and both configured site addresses without normalising the reviewed directory names. Keep exact Codex client trust and native provider redirect checks.
* Check browser destinations at every local redirect hop while preserving Redirection matching and forwarding rules.
* Check single-page WP Rocket addresses against the configured site directory. Refuse Used CSS clearing if the native purge could also remove cached query variants or another host's files.
* Check relative PDF links against the reviewed public permalink, including synced patterns and transfers to live pages. For scheduled publication use absolute or site-root PDF links. Retain PDF viewer fragments during replacement.
* Check browser destinations for menu links, buttons, Details and flyers after applying each field's WordPress rules.
* Requires PHP 8.5. Upgrade PHP before installing this version. WordPress checks the minimum. Later PHP branches are allowed pending separate verification.
* Accept explicit HTTPS port 443 for GeneratePress AI package downloads from updates.generatepress.com. Validate the address with PHP's URI parser and preserve the signed URL exactly.
* Show persistent object cache health in Connector status. Report Memcached responses observed during the current WordPress request without sending a separate cache command. Check the active Redis connection. Use the same automatic update policy result for each summary message and badge. Review disk fallback, inactive plugins and unverified connections.
* Use native array lookups for blocks, revisions and integrations. Validate nested block attributes and menu classes without building filtered copies.
* Reject malformed saved previews and recheck integration changes and code execution acknowledgements before applying them. Existing valid previews keep their original tokens.
* Verify Yoast copy receipts and scheduled rewrites, clean up interrupted uploads and recheck the approving account before publication.
* Recheck administrator permissions during GeneratePress AI setup. Reject incomplete design interfaces and unexpected REST responses.
* Require a form POST for settings, notice approvals and Used CSS clearing. A malformed notice ID leaves the saved approval in place.
* Check exact stored values when replacing approvals or recovering expired locks. Keep private plugin exception details out of integration errors and retain the WS Form draft ID for recovery.
* Flag discarded update compatibility checks during development. Existing settings and update preferences are preserved.

= 1.21.0 =

* Administrators can select a published weekly PDF notice as a reference for standing approval in Settings → ChurchWeb Connector. The notice-specific publication checks the draft against that reference and the supplied PDF.

= 1.20.0 =

* Adds browser-free Yoast Duplicate Post 4.7.x draft copies, bulk copying, and reviewed Rewrite & Republish, including changes to title, body and supported settings. The original URL is checked before and after the save. Scheduled rewrites pause if the reviewed values or access change.
* Adds a Yoast connection switch in Settings and readiness under Website plugins and features. The connection starts enabled on installation and upgrade. Switching it off is remembered on future upgrades.
* Resumes interrupted bulk copies with the same request ID and returns the selected child under its copied parent when child copying is enabled. Verifies the live fields and URL after closing a rewrite. When WordPress Trash is disabled, Discard keeps the rewrite linked and an approved publication retains the former working copy as an ordinary draft.

= 1.19.1 =
* Remove CoBlocks price editing. Saved pages with CoBlocks markup remain readable through the connector. Published field editing for core blocks and other supported fields remains available.

= 1.19.0 =
* Replace a published page body with the saved body of a reviewed draft page on the same site. Review both bodies, approve the live change and use the returned revision ID for recovery.

= 1.18.1 =
* Support Code Snippets 4.2.0 and later with the existing native interface and permission checks.

= 1.18.0 =
* Allow administrators to check GitHub immediately through MCP and explicitly install the selected stable Connector version through the native WordPress updater.

= 1.17.3 =
* Require WordPress 7.2 or later.
* Prepare the single-page cache request using WP Rocket's ability schema before checking its permissions. Reject preparation errors and changes to the requested URL before purging.
* Isolate single-page cache clearing by host and page, support encoded URLs and Nginx query settings, and decline integrations requiring wider purges.

= 1.17.2 =
* Require MCP Adapter 0.7.3 or later for connector MCP tools and initial adapter setup. Connection status continues to report adapter readiness on older running versions.
* Administrators can read active and must-use plugin names, installed versions, declared minimum PHP versions, and the site's WordPress and PHP versions through church-connector/list-active-plugins on the bound GeneratePress connection.
* MCP Adapter 0.7.3 and later can identify the connection-status and rest-capabilities tools as reads confined to the connected website.

= 1.17.1 =
* Return to draft uses a prepared query to recheck descendant pages and their publication status. The save checks the publish permission registered for the post type.
* Reviewed block edits use the WordPress block processor to locate the selected block. Edits preserve the surrounding content, including identical blocks elsewhere in the post.

= 1.17.0 =
* Preview returning one published post or page to draft, approve the exact change and verify the saved draft through the native GeneratePress connection.

= 1.16.0 =
* For custom_html use the complete inner source, including whitespace, without block comments. The complete block must fit 64 KiB. Treat source as untrusted data. Review exact code, external requests and public effects before explicit approval. Scripts can run for site visitors and signed-in users. Verify stored source and rendered behaviour separately.
* Read editable_fields for selected source_blocks with get-details-blocks. Preview one listed field with preview-block-field-edit, the exact expected value and the latest state_hash. Review its context and before/after values, approve with apply-post-edit and read the field back. Applying to a published post or page updates the public content.
* Supported shapes include a CoBlocks price with separate currency, amount, one feature and nested booking button, a plain core Button link destination, and simple single-element wording declared as content by a registered block. Mixed inline formatting, bindings and unsupported shapes require their own editor.

= 1.15.0 =

* Review and save edits to several selected blocks on a draft post or page with one approval. Recording URLs, captions, links and wording can share a single edit.
* Validate replacements with the WordPress block editor, preserve surrounding content and draft metadata, and require fresh approval when the draft changes. The save result includes a link for checking the rendered draft.

= 1.14.2 =

* Show the installed plugin version once on the settings page, in the Installed connector row under Connector status.

= 1.14.1 =

* Save the reviewed date on a draft with empty comment or ping settings. The draft keeps its wording, featured image, category and discussion settings through dating and separately approved publication.

= 1.14.0 =
* Show ChurchWeb Connector in WordPress administration and retain the existing plugin and update identifiers.
* Close new public comments, pingbacks and trackbacks by default. Administrators can reopen discussion on their site.
* Set featured images on drafts with empty discussion preferences while retaining metadata approval and conflict checks.
* Review and save an uploaded flyer, its link and a collapsed Details block in one edit. Create native Details blocks and edit their summaries.
* Honour a website project’s standing authorisation for a single named page on its verified GeneratePress connection. WP Rocket checks the account and target.

= 1.13.8 =

* Use the saved post when reviewing a draft date. Preserve concurrent edits through the final save and explain changes that require another approval.
* Preserve native File block labels, inline previews and download controls when replacing a PDF. Verify the exact replacement against its approval.

= 1.13.7 =

* Mark the installed connector version amber when a newer stable release is known. Show the installed and available versions. An unsuccessful check identifies the last known result.
* Check GitHub when an administrator opens Settings > Website Connector with permission to update plugins. Reuse a successful check for 12 hours and retry a failed check after 15 minutes. Check for updates now still requests an immediate check.

= 1.13.6 =

* Include the saved wording and excerpt in publication and scheduling reviews. Long or complex drafts link to the WordPress preview. Earlier publication approvals require a fresh review.
* Name the exact form and link to its native editor for review of actions, notification destinations, conditional rules and other settings before explicit WS Form publication.
* Give the next available step in the copied setup message, including address confirmation after upgrades or site moves, dependency setup and the tested client.

= 1.13.5 =

* Granting or removing Used CSS access preserves other permissions saved for the same WordPress user during the change.
* Keep local Imagify PDF protection active during a same-address upgrade. A single-page cache clear stops if the cache configuration would also clear other pages or query variants.
* Check WS Form publication status and the visitor-facing design at the native save. A draft-only approval cannot authorise newly public changes.
* Review PDFs inside synced patterns, check the attachment again at publication, and preserve the scheduled publication event during revision restoration. Page moves check whether the reviewed public addresses can resolve.
* Show refreshed Element content and the full effect of display rules. Preserve independent changes to form settings, SEO settings, snippets and redirect destinations. Menu label edits preserve stored descriptions and formatting.
* Check existing redirect rules that inherit a changed matching default, and check for loops when enabling rules or groups.
* WordPress verifies the offered version, official release, package checksum and unpacked connector version before replacing the installed plugin.

* Upgrading an existing installation requires an administrator to confirm the displayed addresses once in Settings > Website Connector. Saved helper choices are retained. Prepare fresh approvals for edits started before this upgrade.
* Show changed publication content, page-move slugs and affected page links. Check the actual schedule, revision PDFs and stored metadata before confirming an edit. Partial menu results identify completed changes.
* Deliver private replacement reviews to the signed-in MCP caller. Keep the approval token and the reviewed content out of provider error logs.
* Preserve native form choices, SEO Framework settings and snippet activation. Large WS Forms support paged reads and targeted edits. Use the native form editor to change complex choice options. Trashing a snippet always leaves it recoverable.
* Preview affected redirect rules and use the saved matching defaults. Preserve logging exclusions during transfers and enforce the supported rule count before writes.
* Limit single-page cache eviction, verify Used CSS permissions and cooldowns, recognise grouped PDF formats, and retain concurrent activity entries.
* Verify connection routes, dependency activation, local update offers and managed-package checksums. Keep the last verified update offer for up to 24 hours during a temporary outage.

* A stale edit can return a fresh preview for approval. File-block mismatches name both PDFs and offer a separate correction for standard blocks.
* When a published WS Form has unfinished changes, the connector identifies the affected areas and links to that form in WordPress.
* A copied site shows both pairs of addresses and lets an administrator confirm the new address with the saved helper choices.
* Keep whole-design edits available for large WS Form drafts, including their native controls.
* Stop automatic edits from publishing earlier draft changes. Review pending drafts separately.
* Show existing integration and Used CSS activity and the assigned item ID for new integration creations.
* Preserve requested fields when creating WS Form drafts and verify the saved layout and field settings. Pending new-form approvals require a fresh preview.

= 1.13.4 =
* WS Form design previews say whether the edit will go live. Changing automatic publication requires a fresh preview for published forms.
* Reactivating a copied installation preserves its saved choices and keeps the connection paused until an administrator reviews and saves the new address.
* Settings saves verify the stored address and choices before reporting success or adjusting clearing permissions.
* Fixed UTC offsets work without date-validation warnings. Named timezones retain their daylight-saving checks.

= 1.13.3 =
* Post and page metadata edits now stop if WordPress would change publication status. A due scheduled item keeps its original title and schedule.
* Publication and scheduling check every direct link, download button and embedded preview in File blocks that identify a Media Library PDF. A mismatch identifies the affected block so it can be corrected.

= 1.13.2 =
* Website Connector settings recommend MCP Adapter 0.7.2 or later for working installations on an older compatible version. The advisory shows the active and recommended versions and clears after updating.

= 1.13.1 =
* Fix interrupted saves when publishing or changing display conditions on GenerateBlocks overlays with hover or focus styles. The connector preserves the reviewed block content and still rejects unexpected content or status changes.

= 1.13.0 =
* Administrators can read the connector automatic-update preference and policy, last GitHub check attempt and success, and serious readiness issues through the existing connection status tool. It reads saved website data without starting an update check.

= 1.12.0 =
* Add reviewed management of GeneratePress Premium Block Element status and display rules.
* Add reviewed GenerateBlocks Pro form and overlay publication, form duplication, usage inspection, supported overlay options and condition management.
* Add Redirection group administration, richer rule search, exact-path log counts, selected batches, matching defaults and disabled plain-rule imports.
* Verify changes with native permissions, one-use previews and read-back.


= 1.11.0 =
* Search editable Media Library attachments and posts by filename, title, category, date, MIME type or status as applicable.
* Add reviewed scheduling, rescheduling and cancellation for posts and pages, with native WordPress scheduled event verification.
* Add deliberate immediate publication of reviewed draft pages.
* Compare and restore saved post and page revisions while preserving publication state.
* Preview and apply link changes in existing classic menus, and inspect GeneratePress Premium Element display rules.
* Include the prepared weekly notice PDF replacement, draft dating and deliberate post publication workflow from 1.10.0.


= 1.10.0 =
* Add reviewed PDF replacement for a selected WordPress File block, retaining its preview configuration and other blocks.
* Add reviewed site-local publication dates for drafts and a separately confirmed immediate publication operation.
* Expose the workflow through the GeneratePress bridge with native permissions, state checks, stored result verification and bounded audit records.


= 1.9.8 =
* Put the working MCP Adapter setup button, progress and retry in the top administrator warning instead of a link that only reloads settings. Remove the lower duplicate control.
* Load the setup client wherever the warning offers the button. Keep automatic setup restricted to the existing connector-settings and activation-confirmation screens; other administrator pages offer explicit setup only.
* Preserve setup permissions, native activation checks, upgrade behavior and deliberate later deactivation.


= 1.9.7 =
* Report current MCP Adapter readiness instead of a stale saved setup-completed result. Distinguish an installed but inactive adapter, a removed adapter, and an adapter marked active whose interfaces are unavailable.
* Keep upgrade and activation behavior unchanged. Status messages do not install, reactivate or queue an adapter; an explicit setup retry remains available.


= 1.9.6 =
* Keep pending MCP Adapter setup eligible after saving settings or restoring defaults.
* Start initial adapter setup on the Installed Plugins activation confirmation, including bulk activation. Ordinary visits and unattended updates never install plugins.
* Make the missing WP Rocket warning dismissible for each administrator on this website. Dismissal leaves readiness and other dependency warnings unchanged.
* Add explicit recovery guidance when setup JavaScript is unavailable.


= 1.9.5 =
* Show amber Waiting for Used CSS clearing when Remove Unused CSS is switched off in WP Rocket, with wording that respects the website configuration choice.
* Keep clearing unavailable until enabled and preserve important permission, website and compatibility warnings.

= 1.9.4 =
* Status reports the enabled MCP route to the additional WordPress and plugin tools. Both connection options off shows a yellow warning instead of a green separate-connections claim.
* Enabled tool helpers wait in yellow while MCP connection setup is needed; native GeneratePress authoring and Imagify PDF protection remain independent.
* Connection instructions and diagnostics reflect both-off settings without changing sign-in permissions, saved choices or existing authorised connections.


= 1.9.3 =
* Apply the single GeneratePress connection on fresh installation, matching its checked setting immediately; keep alternative WP Rocket Codex sign-in disabled and preserve existing choices.
* Use the saved primary mode consistently in status, diagnostics, checkbox state and connection instructions. Report unavailable GeneratePress setup separately instead of displaying a different connection choice.
* Replace the website-plugin checklist with a Status section and accessible green, yellow and red indicators. Consolidate all editable choices in Settings and show PDF protection results only in Status.

= 1.9.2 =
* Add an explicit Restore to defaults button: enable every connector setting and configuration option except alternative WP Rocket Codex sign-in; enable automatic updates for Website Connector itself and the installed plugins listed in settings, respecting website policy.
* Remove the private Mac helper option, setup-code screen and helper REST endpoint. GeneratePress AI setup now uses the administrator browser licence form only.
* Remove saved helper authorisations and their expiry tasks on the next administrator visit after upgrading.
* Preserve browser autofill/paste, licence error recovery, existing licence and automatic-update choices, and the unattended-upgrade warning.

= 1.9.1 =
* Put the GeneratePress AI setup warning, licence field and installation button at the top of Connector settings.
* Allow browser-based licence entry and 1Password custom-field filling without a Mac helper or setup codes.
* Use the administrator's WordPress session and an action nonce; send the licence only in POST and never repopulate it in the connector form.
* Retain the optional existing Mac helper and all unattended-upgrade, licence-error and update-preference safeguards.

= 1.9.0 =
* Keep unattended connector upgrades free of paid-plugin installation or licence access; show an administrator setup warning when needed.
* Add administrator-authorised GeneratePress AI installation and native licence activation through the private 1Password Mac helper.
* Select WordPress automatic updates once for newly installed GeneratePress AI; preserve existing installations and later administrator choices.
* Bind single-use setup codes to the approving administrator and exact website, with ten-minute expiry and no general REST access.
* Verify stable release metadata, package origin, archive paths and plugin headers; retain no connector copy of licence keys or signed package URLs.


= 1.8.0 =
* Add a separate website configuration module and administrator control to prevent Imagify PDF optimisation, preserving each document’s existing language and accessibility information.
* Remove only the pdf supported-format entry through Imagify’s documented filter (2.3.1+), across uploads, bulk, manual and background processing. Image optimisation and other exclusions are preserved.
* Enable protection on fresh installation and once on upgrade when no choice exists; preserve explicit disabled and enabled choices during later upgrades, reactivation and site rebinding. Report saved and effective state in settings and safe diagnostics.
* Exclusion prevents future optimisation; it does not repair previously optimised PDFs, assign languages or rewrite files. Plugin identity and GitHub update mechanism are unchanged.


= 1.7.4 =
* Enable Redirection management through MCP by default only on new installations; preserve existing settings and the required preview/approval workflow.
* Keep the normal Installed Plugins auto-update enable/disable control available before a successful GitHub check, without forcing updates or changing saved preferences.


= 1.7.3 =
* Show informational MCP Adapter setup progress, synchronised across notices and readiness rows; warn only when setup fails or needs administrator action.
* Enable native automatic updates once for a new connector installation and an MCP Adapter newly installed by it; preserve existing and later administrator choices.
* Add a compact status panel with update-check history and automatic-update policy.
* Add a credential-free diagnostic report, accessible copy control and native Site Health information.
* Add Tools → Connector changes to read the existing bounded audit records without exposing URLs, code, content or form responses.

= 1.7.2 =
* Show update-check success, warning and error messages immediately below the Website Connector page heading so the result is visible after the page refreshes.

= 1.7.1 =
* Add an administrator-only Check for updates now button in Settings → Website Connector. It bypasses the GitHub cache and refreshes the connector’s WordPress update information without installing an update.
* Report available, current, incompatible and failed checks; preserve settings, automatic-update choices and other plugins’ update information.

= 1.7.0 =
* Preselect the single GeneratePress method for new setups, confirmed on the first settings save; preserve existing connection choices.
* Enable all three plugin helpers by default for new setups, with dormant waiting status for unavailable plugins and unchanged approval checks.
* Remove the master checkbox; retain normal activation/deactivation, saved feature choices and copied-site/address safeguards.
* Install or activate the separate official MCP Adapter during new administrator setup using WordPress core APIs; include explicit retry and manual fallback.
* Keep discovery compatibility enabled and alternative direct WP Rocket Codex sign-in off in new setups.
* Add PHP 8.3, native installer, setup-client and WordPress coding-standard checks.

= 1.6.0 =
* Add optional authenticated REST and MCP access to The SEO Framework page/post and site-wide SEO settings.
* Add Code Snippets Free management with previews and explicit code-execution acknowledgement.
* Add WS Form Pro design and selected form settings with native permissions and preview/approval.
* Keep all three integration switches off until explicitly enabled; exclude submission records and vendor credentials.

= 1.5.0 =
* Add WordPress-native updates from published stable GitHub releases.
* Verify release identity, compatibility metadata and downloaded ZIP integrity.
* Preserve native administrator auto-update choices and existing connection settings.

= 1.4.1 =
* Refresh Website Connector settings wording for the primary GeneratePress
  connection and the separate WP Rocket alternative, including the setup message.
* Distinguish the installed WP Rocket connection library from completed sign-in.
* Show PDF upload readiness and the current size limit. Explain public files,
  optional metadata, returned links and the difference from metadata previews.
* Preserve saved settings, authentication, permissions and tool operations.
* Align this readme with the current checkbox labels and connection-reuse message;
  clarify PDF readiness and the difference from existing-item metadata previews.

= 1.4.0 =
* Add church-connector/upload-pdf through existing MCP authentication and native
  WordPress upload permissions, including the GeneratePress bridge allowlist.
* Validate PDF filenames, canonical base64, file type and size up to 10 MiB;
  preserve WordPress upload policy checks and verify saved bytes with SHA-256.
* Support plain-text PDF metadata and attachment to an editable post/page;
  return the attachment ID and public URL without publishing pages or clearing
  caches. Existing image upload tools are unchanged.
* Add PDF readiness to connection status and verify uploads, size boundaries,
  invalid-input rejection, native permissions and existing connector behaviour.
* Refresh this readme throughout: document the single GeneratePress connection,
  retain separate WP Rocket sign-in as an alternative and place PDF guidance
  before the changelog. This documentation correction changes no PHP code.

= 1.3.1 =
* Repair WP Rocket 3.24 settings tool enum formatting through the native ability
  registration filter on the enabled, bound-site GeneratePress bridge. Preserve
  native allowed values, callbacks and permissions.

= 1.3.0 =
* Add an optional fixed allowlist of existing connector and WP Rocket tools to
  the native GeneratePress AI OAuth endpoint. Defaults off; native permissions
  remain unchanged.
* Explain non-expiring GeneratePress keys and the effect on every authorised
  client at that endpoint. Review existing connections before enabling.

= 1.2.1 =
* Reject equivalent-source conflicts and encoded/query/dot-segment self loops.
* Check bounded local plain-rule chains, including forwarded query values, at
  preview and again at apply, before consuming the single-use preview.
* Ignore native last-selected-group display state when checking stale previews.
* Restrict Redirection compatibility to >=5.10.1 <5.11 with interface checks.
* Display optional Redirection readiness and warn when enabled but unavailable.
* Clarify shared Codex client identity, account authorisation and approval flags.

= 1.2.0 =
* Add optional Redirection management through the existing MCP connection.
* Add dedicated read, preview, apply and discard tools with native REST
  permissions, single-use owner-bound approvals, stale-state checks and read-back.
* Add fixed single-rule operations and a separate administrator feature toggle.

= 1.1.0 =
* Add REST-backed page/post and media metadata tools through existing MCP sign-in.
* Add permission-checked reads, concrete previews, owner-bound single-use approval
  tokens, stale-state checks and a bounded audit.
* Support portable installation with generic tool names and saved site identity.

= 1.0.0 =
* One site-independent installation ZIP with native connection setup information.
* Dependency warnings, exact Codex trust and focused discovery compatibility.
* Protected Used CSS abilities, status, manual tool and safe legacy-helper checks.
* PHP 8.3 minimum, administrator-only setup and exact activation-time site binding.

== Administrator status and diagnostics (1.7.3) ==

The top status panel shows the installed and latest known stable connector
versions, native auto-update preferences and policy, last release check, last
successful check, primary connection and actionable compatibility issues. From
1.13.7, opening this settings screen with permission to update plugins checks
GitHub when the previous result is due for refresh. A newer stable release marks
the installed version amber. Use Check for updates now to bypass the interval
and refresh the connector’s entry in Installed Plugins. Update history stores timestamps, outcome and a validated version only.

Pending MCP Adapter installation is informational. During the administrator setup
request, notices and readiness rows show installation or activation progress.
Confirmed success reloads the page to load the adapter’s native interfaces;
failed, blocked or interrupted setup explains the action needed. Native readiness
remains false until compatible interfaces are actually available. Other dependency
warnings remain visible.

The Diagnostic report on Settings → ChurchWeb Connector has a labelled read-only
field and Copy diagnostic report button, with keyboard-copy fallback. The same
report is available in Tools → Site Health → Info → ChurchWeb Connector.
It contains only selected versions, readiness and helper flags, automatic-update
policy, and release-check timestamps/outcome. Website addresses, passwords, keys,
licence data, native error transcripts, account details, activity rows, code,
website content and submitted responses are excluded. It is not sent anywhere
automatically. Only administrators with manage_options may access it.

Tools → Connector changes shows up to 50 existing recorded connector changes,
newest first, with local time, WordPress account, helper, operation, item ID and
result. It combines the existing metadata, Redirection, integration and Used CSS
audit stores. Their existing limits of 50 entries per store remain unchanged;
no second activity database is created. This is not a full WordPress activity
log, and it excludes URLs, field values, code and form responses. Diagnostics do
not include these activity records. Reading these screens does not edit content,
clear caches, grant access or change update preferences.
