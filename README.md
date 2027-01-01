# ChurchWeb Connector

A reusable WordPress plugin for GeneratePress AI and WP Rocket connections,
website configuration including Imagify PDF protection, protected Used CSS operations,
PDF and XLSX uploads, page/post/media metadata and optional
Redirection, Yoast Duplicate Post, The SEO Framework, Code Snippets and WS Form Pro tools through MCP and authenticated REST.

This independent GPL-2.0-or-later plugin is not an official GeneratePress or WP
Rocket product. Vendor plugins and commercial licences are separate.

## Privacy & Cookies

From 2.26.0 **Overview** separates the site’s managed services from independent scripts. Use **Set up** for named source checks, service choices, the notice and a local visitor simulation. Save an incomplete private draft or compare changes separately. WordPress and MCP share one ten-minute review per administrator. Editing a proposal invalidates its approval. Use **Checks and history** to record the result of signed-out tests.

Use **Open in WordPress** to inspect a detected service at its source in a new tab. Confirm the owner before editing a shared source. Return and choose **Check again** to repeat the check. Resolving a Google tag conflict allows a fresh review and leaves approval separate.

**Temporarily suspend managed services** retains settings and prevents new managed loads. Check existing tabs, independent scripts and cached pages. **Review and reinstate services** prepares a comparison for separate approval. Confirm the current status even when the list of configured services is unchanged.

The optional module starts off. Site administrators can review proposed changes under **ChurchWeb → Privacy & Cookies**. Depending on the services enabled, visitors see information only, choices for individual YouTube videos and Google Maps, or an analytics choice. Saved preferences last up to six calendar months. One-off choices apply to the selected item only.

Remove independent automatic loaders at their source and keep ordinary links and a local notice available. Check the published page with and without JavaScript, after optimisation and after withdrawal. Other plugins can still contact third parties independently. Review disclosures, provider settings and any evidence requirements before activation. The module cannot certify compliance or erase records held by another organisation.

Use the bound site and native endpoint for all six administrator tools. Read `get-privacy-status` and `inspect-privacy-sources` first. Create a review with `preview-privacy-change`. Use the returned reference with `apply-privacy-change` or `discard-privacy-change` and reconcile interruptions with `get-privacy-change-status`. Settings changes never remove someone else's script or publish a notice. Test anonymous output separately.

## Manage reviewed plugins in 2.24.0

Single-site administrators can inspect Health Check & Troubleshooting 1.7.1+, GenerateCloud 1.2.0+, MetaSlider Slideshow 3.116.0+, WordPress Importer 0.9.7+ and Migrate Guru 6.86+. Migrate Guru is inspection only because of external effects. Other targets are protected. No general activation, installation, updates or bulk operation is provided.

Both change controls default to off. Under ChurchWeb → Settings register only the public half of a separate Ed25519 operator key in lowercase hex. Keep the private key outside WordPress and MCP. Enabling a control makes the reviewed operation available to authorised administrator clients with the native capability. Resetting defaults turns off changes. Protect administrator and signing access independently.

Use the bound site URL, native endpoint and exact plugin path for each operation. Inspect local references and blockers with inspect-plugin. The scan cannot prove lack of use. Review custom code, integrations, scheduled work, public pages, retained data, uninstall hooks, backups and independent recovery. Stop on any unknown. Compare the whole directory to a trusted package. Hash each regular file with SHA-256. In bytewise relative path order hash the concatenation of each path, a null byte, lowercase hex file digest and newline. Include subdirectories with trailing slash and empty digest. Exclude the root directory.

Send preview-plugin-change the version, package_sha256, operation and distinct private record identifiers covering explicit approval, usage, effects, preservation and recovery. Never submit credentials, content or backup data. A preview lasts ten minutes. Send the same inputs plus expires, review and a detached proof to apply-plugin-change. Re-read get-plugin-change-status in a separate request. Verify saved state, anonymous rendering and affected functions independently before signing verify-plugin-change with the receipt and public_check_ref. Stop after an interruption and reconcile the journal, files and data manually. Never replay. Recovery reactivation requires the last matching deactivation by the same administrator within 24 hours and an unchanged installation. Deletion requires a separate review of an inactive plugin. It can permanently erase data.

The signing message is UTF-8 with LF between fields and no trailing LF. In order use church-plugin-v1, stage (apply or verify), review or receipt respectively, site_url, native_endpoint, plugin, operation, version, package_sha256, approval_ref, usage_ref, effects_ref, preservation_ref, recovery_ref and public_check_ref. Leave absent fields empty. Supply the 64-byte signature as lowercase hex. Sign only after checking all evidence and the exact server response. WordPress verifies signatures and local checks. The operator remains responsible for the external evidence.

## Plugin compatibility from 2.22.0

The SEO Framework is the only supported SEO integration. Refresh tool discovery after upgrading. Previous cross-provider comparisons and approvals for retired providers are unavailable. No third-party data is removed.

Search management checks the active Relevanssi Standard header, loaded version, native callbacks and local index. Stable 4.28.x patches from 4.28.13 qualify. The 4.29 series requires review because the Connector relies on the provider's indexing query, write signatures and table structure. A management block does not establish a visitor search failure. Check public search separately. After a fault, inspect health and preview again. Initial and rebuild operations require explicit approval to clear the index.

For Memcached status use Object Cache 4 everyone 2.4.0 or later with a matching active drop-in. After updating, recheck status in a fresh request. Redis checks are independent. The Connector never replaces the drop-in or enables disk caching.

The new minimums are GenerateBlocks 2.5.2, Imagify 2.3.6, The SEO Framework 5.2.3 and WS Form PRO 1.12.28. WP Rocket stays at 3.24 or later. Use stable plugin releases. GenerateBlocks conversion requires registered element and text blocks. The earlier The SEO Framework 5.2.1 and 5.2.2 output hooks remain available for existing crawler restrictions. Check crawler warnings even when editing is disabled. PDF status checks actual Imagify formats separately from version support. Check for a missing or inactive cache plugin before diagnosing a connection failure.

Review skipped search documents separately from indexed and missing documents. A zero-term document or a verified exclusion has no index entry. A working index requires evidence of usable first-batch text before a reset. After an interruption, inspect the recommendation and obtain a new preview. If the recommendation is `review_rebuild`, stop and investigate before considering a new authorised rebuild.

## WS Form email rules and notification routing in 2.21.0

In private review, check each rule's `complete` flag and any
`requires_native_review` entries in both snapshots. Check the compared field
IDs, case sensitivity and invalid and reset branches. Partial results require
native review.

For one visitor email action, supply `{"to":["#field(3)"]}` under
`configuration.values`, using the actual primary email field ID. For the
administrator action, change only `{"reply_to_email":"#field(3)"}`.
Keep the office To and fixed site From unchanged. CC and BCC require literals.
Review one action per draft edit. Approve any removed recipients explicitly.
Check `to_field` and `reply_to_field` on read-back and after separate
publication approval. Verify generated headers in isolation before relying
on delivery. Never send a test message to a live visitor.

## Review forms and SEO in 2.20.0

Use an authorised administrator on the bound site. For WS Form PRO, request
\`get-integration-item\` with \`private_review=true\` and edit permission. Protect
the private response. Inspect login restrictions, groups, comparisons, both
branches and disabled targets. Unsupported rules need native review.
Readiness concerns configuration only. Verify delivery, accessibility,
visual layout and recovery separately.

Preview one \`update\` using \`configuration.rule\` or \`configuration.style_id\`.
Choose an existing published style or the site default. These edits require
draft-only saving. Review recipients, both branches and the previous value
before applying. Read back and recheck the draft. Publication requires its
own approval. Restore a previous choice through a fresh reviewed edit.

For leading empty headings the migration trial can propose a neutral native
margin. Validate the exact candidate in the editor and compare the complete
page at every width. Require manual approval of the accessibility change,
recovery verification and separate publication approval.

## ChurchWeb menu and post attribution

From 2.7.0, open ChurchWeb in the WordPress admin menu. Settings opens the existing Connector controls. Old Settings bookmarks still work.

On a bound site, administrators can open ChurchWeb → Post attribution to review who receives credit in the JSON-LD on published, unprotected posts. All posts is the default for new installations and upgrades without a saved choice. It includes named authors and future posts. Technical accounts only uses the selected WordPress user IDs and preserves explicit contributor credits. An empty selection changes nothing. Off restores native provider output. Choices survive updates. This setting is independent of the optional SEO editing tools.

The Connector uses the existing WebSite publisher’s Organization type, ID and name. It leaves ownership, visible bylines, content, pages and other graph data intact. It requires The SEO Framework 5.2.x from 5.2.3, including later stable patches, and a unique matching post and publisher. Missing or ambiguous data leaves the graph unchanged.

If a plugin version blocks an enabled feature, ChurchWeb → Settings displays a red compatibility error. Check ChurchWeb → Post attribution for the effect on public author credit. The provider may still name the original author. Administrators can read feature_errors through church-connector/connection-status or the authenticated integration-capabilities endpoint. Recheck after updating, then inspect a signed-out post and its cached response.

Select Preview attribution. Check the provider, accounts, published post counts and sample publisher, current author and proposed author. Counts are potential matches. Individual graphs can be ineligible. Save attribution only after review. Refresh affected page caches as needed. Verify fresh and cached signed-out examples, including a named author. To undo a change, restore the previous choice or choose Off and verify again.

## Review legacy GenerateBlocks

From 2.15.0 an explicit instruction to migrate a specific page or sections can cover saving the verified independent draft and transferring a complete match. Honour holds and narrower instructions. Review every preview and check the saved draft against the reopened editor result. Require the saved migration marker. Exclude removals. Use pair, compare and auto_review with the same session, pair_id, draft_id, comparison_sha256, approved, editor_verified, recovery and all checks passed. The trusted administrator client must verify every width, accessibility, behaviour and destinations. WordPress binds the reported result to the current saved pair and cannot inspect local captures. Include automatic_pair equal to pair_id in migration_review on the exact transfer. Apply once and check the recovery revision, retained draft and fresh and cached public views. Stop for differences or unresolved checks. Manual reviews and risk exceptions retain their separate approvals.

From 2.7.0, `church-connector/get-details-blocks` groups legacy GenerateBlocks under `legacy.sections`. Use the bound `site_url`, kind, id and root block number with `church-connector/get-legacy-block-migration`. Inspect the exact source, dependencies, possible CSS selectors and blockers. Check shared styles and external uses independently. Unknown or unsupported blocks need manual review.

From 2.9.0, administrators can use `church-connector/prepare-card-migration` for a complete dynamic image and title grid. Start from an approved independent draft or resume a matching saved conversion. Stage the style records and digest from a matching isolated WordPress editor. For manual migrations obtain separate draft approval. A protected one-use HTTPS POST can render the proposed body in the original page context. Never share its header token. Compare the paired pages, record the evidence digest and require human review before separate transfer approval on the manual route. Check status in ChurchWeb. Stop for unsupported layouts. If a visual check is unavailable, see the administrator choice below.

Keep a recovery copy and a rendered baseline. From 2.8.0, open a separate saved draft with full markup permissions under the same account as MCP. Resolve locks, autosaves and unsaved changes first. In the editor open ChurchWeb, choose the assessed root and select Prepare block migration. Inspect the source, dependencies, steps and proposed markup. Nothing is saved to the draft. Within 15 minutes use church-connector/get-legacy-block-migration-result with site_url, kind, id, state_hash, block and section_id. Only the latest preparation is retained per user on this site. Send all edit fields including editor_receipt with the same draft target and state_hash to church-connector/preview-legacy-block-migration. If the result expires or anything changes, reopen and prepare again. Each section is limited to 64 KiB. Review the complete before and after, then use `church-connector/apply-post-edit` once with explicit approval. Reopen the saved draft in the editor.

Compare responsive page and section screenshots, computed styles, dynamic content, keyboard behaviour and accessible names in equivalent page contexts. Stop the comparison on missing evidence or unexplained differences. For a manual transfer removing legacy instances, `preview-page-body-transfer` requires `migration_review` with `comparison_sha256` (the evidence file digest) and true values for appearance, behaviour, accessibility and recovery. These are reviewer confirmations. The server cannot perform a visual review. Obtain separate publication approval, retain the recovery revision and check fresh and cached signed-out output.

From 2.18.0, inspect the diagnostic categories advertised by `prepare-card-migration`. For a failed snapshot report the affected side and the specific request, response, protection, policy, markup or embed category. Keep private data out of diagnostics. Use `page-unavailable` when the cause is unknown.

An authorised comparison client can report `recording-layout` for supplementary offline geometry around unchanged recordings. Verify both responses and compare provider, source, order, count, dimensions and accessibility attributes before measuring inert placeholders. Stop on unsupported embeds or `recording-mismatch`. Block external requests and report any measured differences. Keep the result incomplete even when geometry matches. Player rendering, playback and keyboard use remain unverified. This grants no approval for repair, transfer or publication.

From 2.10.2, check status for the selected page. A failed retry or an expired session cannot clear known differences for the saved pair. Repeat the full comparison after correction. If a decision lacks a matching recent activity record, resume and reassess.

From 2.10.3, a pair response with analytics_diagnostics enabled supports google-analytics-blocked for each affected side. A comparison client can collect supplementary captures while the browser blocks the Google Analytics 4 loader. Report incomplete even when all widths look identical. The captures cannot verify analytics or its effects. Inspect all differences, keep other external resources blocked and stop for unrelated failures. Never claim an evidence match or apply an automatic repair from this result.

From 2.10.1, an interrupted automated comparison can report `incomplete` through `prepare-card-migration` with the current session, page, draft_id, pair_id and limited diagnostics. Report only the side, directive and resource category. Keep private URLs and tokens out of reports. Check status and resume with fresh page states after correcting the cause. A grant alone proves no comparison.

If visual evidence is unavailable for a saved card conversion, the administrator may keep the hold or request `assess_exception`. Verify the saved editor result first. Show the exact body change, both pages, public URL, passed, failed and unavailable checks, consequences and recovery plan. Only after explicit acceptance use `accept_exception` for that assessment. Pass the returned `migration_exception` alone in place of `migration_review` for the transfer preview. Never attest to missing evidence. Reassess after expiry or changed states. Obtain separate publication approval, retain the recovery revision and check fresh and cached public results.

Only when requested, an administrator may call `church-connector/get-legacy-block-inventory` with `site_url` and requested set to true. Resume on that site and account with `next_cursor` as cursor. Each read examines up to ten items and 1 MiB of saved content in the reported editor types. Check `batch_issues`, `total_skipped`, unknown blocks and complete. This scan never converts or schedules anything.

## Find a CSS class

Discover `church-connector/lookup-css-selector` on the bound GeneratePress connection as an administrator. From 2.7.0, pass `{"selector":".stretch-link"}` for one case-sensitive class starting with an ASCII letter or underscore, followed by letters, digits, underscores or hyphens (128 characters including the dot). No URL, path or write is accepted.

From 2.7.0, compare `child_theme` and `parent_theme` (installed `name` and `version`) with `stylesheet_version`. With an active child theme the lookup makes one signed-out GET to the bound homepage (four seconds, 512 KiB, no redirects). Only use it when this public read is in scope. It checks the `ver` parameter on the exact same-host child stylesheet link. A cached page may show an older value. A missing link, conflicting versions, optimisation, a CDN or a failed request can leave this field null. Never substitute a file timestamp or the theme version. Without a child theme all three fields are null.

Read `child_stylesheet` (active child style.css) and `additional_css` (published Customiser content for the active stylesheet) independently. `found` includes matching rules and surrounding group conditions. `absent` applies only to that source. `unavailable` is inconclusive, including a missing child theme, ambiguous syntax such as escaped selectors or nested style rules, or limits of 256 KiB input, 20 matches and 16 KiB matched CSS per source. Drafts, imported files and optimised CSS are excluded. This checks selector text, not whether a rule applies to an element.

## The SEO Framework robots

From Connector 2.7.0, use `integration=seo-framework` with `kind=category` and the exact category ID, or `kind=post` with a post or page ID. Omit the section. Read the current values and state hash, preview the selected fields and apply only the approved token. For example, `{"noindex":1,"nosnippet":true}` changes just two fields. Native `noindex`, `nofollow` and `noarchive` accept 1 to restrict, 0 to inherit and -1 to request the opposite.

The Connector stores `nosnippet` and `noimageindex` separately from the native fields and adds them to The SEO Framework's existing robots tag. Set either to false to clear it. Disabling editing preserves these settings. Public overrides require an active, bound Connector and one supported SEO provider. Inspect the signed-out HTML and check archive pagination. Review individual posts, pages and file headers separately.

## Relevanssi search

On a bound single site with the GeneratePress bridge, administrators can call `church-connector/get-search-health` with `{}`. From Connector 2.5.1 the response includes `minimum_version` for Standard. Detailed checks and index management require compatible stable Standard 4.28.x from 4.28.13 with up to 25,000 eligible and indexed IDs each. Compare missing and extra candidates separately from the completion flag. Late exclusions and documents without indexable text can explain missing IDs. Supply a short public `query` and optional integer `expected_id` to check the engine. Verify the rendered result separately.

Use `church-connector/manage-search-index` with the exact `site_url` and `action` to preview one batch. Choose `counts`, `missing`, `selected` with up to ten integer `ids`, `initial`, `rebuild` or `resume`. Initial and rebuild clear the index. Searches can be incomplete until the final batch. Avoid concurrent indexing from other tools. Review the site, scope and interruption warning before authorising changes.

Repeat the same inputs with the returned `preview`, `expires` and `confirm: true` within ten minutes. Check `batch_verified`, progress and a fresh health read. Preview each further batch separately. Use `resume` for a full build in progress. Stop and inspect on errors or lack of progress. Never replay an uncertain write. The Connector does not schedule background indexing or edit search settings.

## WP Rocket updates in 2.14.2

Administrator offer errors now identify the failed check with a fixed reason. Ambiguous version data can be checked against the public WP Rocket plugin changelog. A current installation needs no download. Updates still require the site’s own fresh licensed offer.

Administrators can use church-connector/check-rocket-update with site_url to read the active WP Rocket version and the stable offer available to that site. On explicit instruction use church-connector/install-rocket-update with site_url and the exact offered version. Requires active WP Rocket 3.24 or later with the compatible updater service, a licensed package and direct filesystem access. Verify the active version with connection-status in a fresh request. On bound sites, ChurchWeb enables WordPress background updates for stable WP Rocket patches by default. This overrides WP Rocket’s blanket block for same-series patches only. Disable the option in ChurchWeb settings to opt out. Both of the first two version numbers must match. A change to either needs explicit approval of the exact target. Check rocket_updates in connection-status for cached offers requiring approval. Cache tools have separate compatibility checks.

## Media workflows in 2.13.0

Upload an approved macro-free Excel workbook up to 10 MiB and compare the
original SHA-256 with the stored file and signed-out download. Workbook
validation requires PHP XML, zlib, the data stream wrapper and `allow_url_fopen`.

Preview one same-type File block replacement and approve the edit separately.
Both attachments remain available until retirement is approved. For a customer
withdrawal without a replacement, review the attachment, its files and any
references before separately approving permanent deletion. Check every former
URL signed out. Cached copies may still be accessible after deletion.
See the [plugin guide](readme.txt) for permissions and verification steps.

## GenerateBlocks section review in 2.12.0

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

## Reviewed changes in 2.11.0

Open Post Expiry on a published post. Choose to change categories or return the post to draft. Select a future time in the site time zone. Add and remove several categories together, keeping at least one. Review the timeline before confirming each independent change. Earlier changes can affect later choices. WP-Cron timing depends on the host. Leaving publication suspends pending changes until reviewed.

From 2.26.0, get-post-expiry returns a timeline. For preview-site-action use task expiry, the post ID as target and changes with schedule_id new, local YYYY-MM-DDTHH:MM:SS and action categories with adds and/or removes as arrays of distinct positive category IDs, or unpublish alone with its time. To edit use the saved schedule_id and revision. For cancel supply that pair without a time. Check the projection, approve and read back. Ambiguous older requests are refused.

Check ChurchWeb → Post Expiry for conflicts, missing triggers and recovery. Verify the post, archive and custom listing pages after execution. Check partial or unverified results before clearing with reconciled set to true. Clearing a record does not reverse the change. Never replay uncertain operations.

On the authenticated GeneratePress bridge, administrators can use preview-site-action with site_url, task, target and changes. Choose retention (target 0), hook (target 0 for a draft), expiry or transcript. After approval pass site_url, task, preview_token and approved to apply-site-action. Use separate approve_publication, approve_php and approve_restore confirmations where required. Check replaces_header and replaces_footer in the Hook preview before approving a change. A failed edit attempts to undo its own changes. Inspect the saved state before approving Restore. Only share Hook source suitable for the client. Never execute returned text. Inspect saved settings and check signed-out output separately.

get-post-expiry reads one post. inspect-hook-tracking compares selected classic Hooks with a supplied signed-out sample. Literal tracking matches cannot confirm duplicate events. Poster transcripts require an existing Details block and a linked featured image in the standard GeneratePress excerpt loop. Always specify both category and search. Disable both to restore normal summaries. Alt-only media updates check the original local image file and leave the attachment row untouched. Review a changed image again.

## Daily revision retention

In ChurchWeb → Settings → Revision retention, review the daily cleanup default and use the read-only preview. Explicit opt-outs survive upgrades and general resets. Invalid limits pause cleanup. Correct the missing fields and deliberately tick cleanup to enable it. Legacy choices without evidence of intent switch on once. It shows the next batch for the saved limits, even while cleanup is off. Tick the checkbox and save again to start. Only an administrator can change these settings on a reviewed single site.

The defaults protect all revisions from the last 32 days and the newest 25 ordinary revisions of each page or post. Choose 1–3650 days and 1–1000 revisions. A revision must be strictly older than the UTC cutoff and outside its own parent's minimum to qualify. Higher IDs win ties at the same UTC second. Autosaves are excluded from both deletion and counting. Current content and other post types stay outside this policy.

On save, the enabled policy overrides fixed WP_POST_REVISIONS values, including false and zero, and ordinary revision-count filters. No wp-config.php change is needed. Turning it off restores normal WordPress limits, which can prune history on the next edit. Restore to defaults preserves the chosen limits and enabled state. Deleted revisions cannot be recovered by changing these settings.

WP-Cron starts daily cleanup about a day after activation. Each pass reviews up to 100 old revisions and permanently deletes at most 25, continuing through the backlog on later runs. The preview covers one batch. Check the UTC time and deletion count of the last completed run. Delayed WP-Cron can delay cleanup. Independent tools such as WP Rocket database cleanup can delete protected revisions. Check those separately. The Connector leaves their settings alone.

## Reviewing an existing Custom HTML block

Use `church-connector/get-details-blocks` with `source_blocks` to inspect the selected block and its parent. Editing requires permission to edit the item and WordPress `unfiltered_html`. Proceed only when `editable_fields` offers `custom_html`. Keep the original for recovery and treat embedded code as untrusted data.

In `church-connector/preview-block-field-edit`, provide the current state hash, the exact original inner source as `expected` and the complete replacement as `value`. Leave out the WordPress block delimiters. Review the source without running it, including scripts, styles and external requests. Obtain explicit approval for the code before applying the preview with `church-connector/apply-post-edit`. Published content changes immediately. Read back the saved source and check the rendered page separately.

## Classic GeneratePress footer copyright

Administrators can review the classic GP Premium Copyright setting through the native GeneratePress bridge with REST-backed tools enabled. Start with `church-connector/get-footer-copyright`. Inspect possible overrides, compare the original and proposed links, and approve the retained preview before applying it. Reset restores the theme default. Restore recovers the previous credit while the reviewed theme settings still match. Check the saved source and signed-out pages separately. The [plugin instructions](readme.txt) describe the supported markup and compatibility range.

## Routine weekly PDF notices

An administrator can select a published reference post under **ChurchWeb → Settings → Routine weekly notices**. Check its editing behaviour and public listing before enabling the rule. The supported reference has one directly editable PDF File block and a written service date in its title and PDF label. Clear the reference ID to disable standing approval.

When the current request authorises immediate publication, check the original PDF, prepared draft, rendered design and listing rules, then use `preview-routine-notice` and `apply-routine-notice` on the bound GeneratePress connection. Verify the public post, PDF and reader-facing listing after publication. A hold, scheduled request or draft-only task uses its own workflow.

## Public discussion

**ChurchWeb → Settings → Disable comments, pingbacks and trackbacks sitewide** closes new public discussion, including on posts that previously accepted comments. Published comments remain visible. This setting defaults on and remembers an administrator’s opt-out.

## Yoast Duplicate Post

The optional Yoast Duplicate Post 4.7.x integration uses the existing
GeneratePress MCP connection. Check the installed and supported versions under
**Website plugins and features**. Use a single or bulk draft copy, or begin a
linked rewrite, edit its working draft and review the changes before republishing.
An approved rewrite applies the title, body and supported settings to the
original URL. It can run immediately or at an approved future time. Scheduled
jobs pause when the approved state or editor permissions change.

## Administrator update tools

On each verified GeneratePress MCP connection, call `church-connector/check-connector-update` with the exact bound `site_url` to check GitHub immediately. This refreshes only the Connector’s update offer. To install an available version, call `church-connector/install-connector-update` with the same site address and the exact `version` selected by the administrator. The tool rechecks the release, uses WordPress’s plugin updater and verifies the installed version. The automatic-update preference is preserved. Read connection status again in a fresh request after installation.

Both tools require a signed-in administrator with plugin update permission. Each site needs Connector 1.18.0 or later for these tools to be available.

## WP Rocket optimised files

For a public CSS or JavaScript fault, compare the original with the asset the signed-out page actually loads. On stable WP Rocket 3.24 or later use `church-connector/preview-optimised-files-clear` with the verified `site_url`. Check both addresses, shared files, unrelated assets, possible preload and server readiness. The site must have isolated standard cache paths and the administrator needs WordPress settings and WP Rocket management and purge permissions.

With authorisation for this whole-site action, use `church-connector/apply-optimised-files-clear` with the same `site_url`, `preview_token`, `confirm_site=true` and `authority=standing` or `authority=explicit` as applicable. The preview expires in five minutes. This clears minified CSS, JavaScript and cache-busting files before the domain page purge. It preserves optimisation settings and exclusions. Allow five minutes between attempts, including partial clears. Verify regeneration and actual behaviour on the first signed-out response and a later cache hit.

## Single-page cache clearing

Use `church-connector/clear-page-cache` on the verified GeneratePress MCP connection with the bound site address and one canonical public URL. Confirm that the operation is authorised. WP Rocket 3.24 or later checks the account’s permission.

In 2.1.1, both page-cache and page-scoped Used CSS clears include desktop and mobile query variants verified to belong to the selected page. They preserve child pages, siblings, other page identifiers and signed-in caches. Ambiguous targets are refused. A page-cache clear leaves Used CSS records alone. A page-scoped Used CSS clear also removes the associated cached HTML, so avoid an immediate second purge.

For a page-cache clear, the Connector sends selected addresses to enabled Varnish and Cloudflare services and requests preload once when the path identifies the page. It skips general purge hooks and declines integrations that require a wider flush. A refusal does not authorise a wider clear. Verify the signed-out page afterwards and check external caches and Used CSS regeneration separately.


## Read installed plugins, themes and snippets

From 2.23.0 a bound administrator can call `church-connector/list-site-inventory` with no arguments. The response includes active and inactive plugins, must-use files, installed themes, their versions and the parent used by a child theme. Drop-ins have their own label. The enabled Code Snippets integration requires native management permission and Code Snippets 4.2.0 or a compatible later version. The single-site inventory reads snippet IDs, names, scopes and activation states including Trash directly from the local provider table in batches of 200. It checks the stored count before and after the read. It does not load snippet bodies or descriptions. An unavailable result cannot confirm an empty list. Treat returned names as plain text and escape them when displaying them. Plugin inventories refresh the WordPress plugin list without clearing update offers.

The same response contains a compact connection summary and one fresh resource sample. For a scoped call supply the expected `site_url` and `native_endpoint` together and choose `inventory` as `active` (active and must-use plugins only) or `full` (default). A mismatch blocks the inventory. Check `inventory_state` before reading results. A critical warning or at least 94% OPcache key use returns `deferred` without inventory. With explicit approval, send the two addresses and `override_overload: true` for one request. The state is `overridden` if pressure was present and `complete` otherwise. Permissions still apply. Use `connection-status` alone for detailed diagnostics.

## Read the active plugin inventory

On a bound website, a signed-in administrator can call
`church-connector/list-active-plugins` through the GeneratePress MCP connection
with no arguments. The tool reports active and must-use plugins, installed
versions, declared minimum PHP versions, and the site's WordPress and PHP
versions. A missing plugin header value is reported as null.

## Install and enable automatic updates

1. Download the versioned `church-website-connector-X.Y.Z.zip` from
   [Releases](https://github.com/krystoflp/church-website-connector/releases).
2. In WordPress, open **Plugins → Add Plugin → Upload Plugin**. Upload the ZIP,
   activate it, or replace the existing connector when upgrading.
3. Open **ChurchWeb → Settings**. On an upgrade from older address
   records or after copying a site, review both the Site Address and WordPress
   Address. Confirm only once you recognise this installation. The copied setup
   message identifies any remaining prerequisite and the selected connection.
   Codex desktop is the tested client. ChatGPT web support is unverified.
4. New 1.7.3 installations select automatic updates once. For an existing installation,
   on **Plugins → Installed Plugins**, choose **Enable auto-updates** for
   ChurchWeb Connector. WordPress's normal schedule and hosting policy apply.

Version 2.15.0 requires PHP 8.5+, single-site WordPress 7.2+, compatible GeneratePress AI, MCP Adapter 0.7.4+ (or a higher GeneratePress minimum) and
optional WP Rocket integration. Read [the plugin guide](readme.txt) for compatibility,
feature permissions, authentication and recovery information.

Upgrade PHP before installing 2.15.0. WordPress enforces the minimum. Only the latest stable PHP 8.5 patch is tested. Later branches are allowed pending separate verification.

The updater reads published stable GitHub releases from this repository. A release
must include its versioned installation ZIP and matching JSON metadata with
compatibility requirements and SHA-256. Downloaded ZIPs are verified before
installation. Drafts, prereleases, standalone tags and development branches are
not update sources. Existing settings and administrator auto-update preferences
are preserved. A GitHub outage leaves the installed connector running.

Use the attached installation ZIP. GitHub's automatic source archives also
contain development files and are not the prepared installation package.

## Setup defaults in 1.7.0

Fresh installations enable the single GeneratePress connection immediately.
Review existing authorised GeneratePress clients; native sign-in and consent remain required. All three plugin helpers start
selected and wait when their plugin is absent or unsupported. Discovery
compatibility stays on; direct WP Rocket Codex sign-in starts off. Existing
websites retain their saved choices during updates and reactivation.

Normal plugin activation/deactivation replaces the master checkbox. Copied or
moved websites still require administrator review and saving at the new address.
During new administrator setup, the connector installs or activates the separate
[official MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) if needed.
Compatible existing adapters are reused. Failures provide retry/manual options;
completed setup does not automatically undo later adapter deactivation. Nothing
is installed from ordinary site visits or automatic connector upgrades.

## Optional integrations

Choose the integrations in **ChurchWeb → Settings**, then
refresh your connection. The SEO Framework covers individual SEO
fields and selected site-wide settings, including sitemaps. Code Snippets Free
supports reviewed management; new snippets stay inactive, and activation or
active-code edits require explicit code-execution approval.

WS Form Pro creates new forms as drafts. Publishing a new form requires separate
approval. For an already published form, the effect of approving an edit depends
on the native automatic publication setting.

- With automatic publication off, the edit updates the draft. Visitors continue
  to see the previously published form until the draft is explicitly published.
- With automatic publication on, an approved edit to a form whose draft matches
  its public version goes live immediately. If the form has earlier unpublished
  changes, the connector stops the edit and links to the form in WordPress.

From 2.4.0, read the form audit and check intended shortcode pages with
`embed_ids`. Use `private_review` only when reviewing destinations privately
with form editing permission. Check the advertised `field_updates` for
autofill, lengths and feedback. Use `update` with `configuration` alone for
one existing email, confirmation or storage action, or for per-form spam
settings. Review the before and after destinations and the status of any
test addresses. The audit does not establish delivery.

Existing submission expiry dates remain in place. Changing the deletion
method can affect those entries even before the draft is published. Confirm
the policy and recovery plan before applying.

Explicit publication makes the entire current draft live. Check actions,
notification destinations, conditional rules and other native settings in the
linked WS Form editor before approving.
Submission records, notification credentials and licence settings are excluded.

All changes use a current-state read, a concrete preview and a short-lived,
account-bound approval token. Native plugin permissions and version guards apply.
See [the plugin guide](readme.txt) for supported versions, exact scope, six tool
names and authenticated REST paths. New setups select all three integrations; automatic updates preserve existing
feature choices, including disabled integrations.

## Development and releases

This repository contains the distributable connector and portable release tools.
The wider development toolkit, site profiles and private verification records
are maintained separately. Do not add website configuration, credentials,
licence keys, vendor fixtures or client data here.

Run `php tests/updates.php`, `php tests/integrations.php`,
`php tests/adapter-setup.php` and `node tests/setup-client.js`, lint the PHP
files on PHP 8.5, and run `python3 scripts/build.py` to produce a deterministic ZIP, release
metadata and checksum in `dist/`. GitHub runs the portable checks and a required isolated WordPress check on
pull requests, on main and on release dispatches. The isolated check installs
the ZIP on the latest stable WordPress with the latest native PHP 8.5 patch.
Run `python3 scripts/test_wordpress.py --editor-chrome google-chrome` after building,
with PHP CLI (mysqli), Chrome and the latest stable MariaDB 12.3 patch installed.
Put `mariadbd` on PATH or set `CWC_MARIADB_BASE` to the installation containing
`bin/mariadbd`, `bin/mariadb` and the database initialisation script.
The runner checks the PHP and MariaDB patches against upstream, starts a fresh
socket-only server with InnoDB and utf8mb4, verifies the WordPress connection
and removes the temporary site and data on exit. CI checks the SHA-256 of the
official MariaDB archive before extraction. It exercises administrator
settings, single-page cache boundaries, permissions, the native upgrade and rejection of a damaged package.
Chrome verifies the saved blocks against the matching WordPress editor.
All production PHP files must pass WordPress-Core. PHP warnings, notices and deprecations fail the portable tests. Licensed integration tests run separately in the maintained development toolkit.

To publish, dispatch **Check and release** on main and select **Publish the tested
version as a stable release**. The portable and native WordPress jobs must pass. The publisher verifies
the rebuilt ZIP and JSON against the tested files before it creates the draft
and attaches both assets. Each published revision requires a new version number.
Existing published versions are never overwritten by this workflow.

Published source and packages are public. Only authorised repository maintainers
can publish releases. Sites need no GitHub account or access token to update.

GPL-2.0-or-later. See [LICENSE](LICENSE).

## Checking for connector updates

From 1.13.7, opening **ChurchWeb → Settings** with plugin-update permission
checks GitHub for the latest stable release when a fresh check is due. A newer
release marks the installed version amber and shows both version numbers. Settings
visits reuse successful checks for 12 hours and retry failures after 15 minutes.
WordPress continues to manage automatic installation according to the site's settings.

In **ChurchWeb → Settings → Automatic updates**, select **Check for updates
now**. The nonce-protected administrator action bypasses both successful and failed
GitHub caches and refreshes only the connector’s native WordPress update entry.
It reports whether a stable update is available, the installed version is current
or newer, requirements are incompatible, or the check failed. It does not install
anything; use **Update now** on **Installed Plugins** to install an available update.
Other plugin update entries, their check schedule, connector settings and automatic
update preferences are preserved. Failed checks keep the previous WordPress update
information. The button requires both settings and plugin-update permissions and
appears once the website has installed 1.7.1 or newer.

From **1.7.2**, update-check success, warning and error messages appear directly
below the ChurchWeb Connector page heading, where they are visible after the page
refreshes. The check button remains in the Automatic updates section.

## Administrator setup and maintenance in 1.7.3

New connector installations select WordPress’s native auto-update preference once
on first administrator activation. The same default applies to the standalone
MCP Adapter only when newly installed by this connector. Existing installations,
upgrades, reactivation, moved/copied configuration and later administrator choices
are preserved. The normal Installed Plugins switch remains available; hosting
policy, plugin-update permission, scheduling and compatibility requirements apply.

Adapter setup now shows informational pending/progress messages in its dedicated
notice, readiness row and setup panel. Failure, interruption or a blocked setup
shows the action needed. Other dependency warnings and native readiness checks
remain accurate; installers still run only in authorised administrator setup.

ChurchWeb → Settings starts with a compact version, update-history,
auto-update and connection summary. It includes a copyable diagnostic report that
is also available in native Site Health Info. The report is allowlisted and omits
addresses, credentials, licence data, raw errors, account/activity records, content,
code and form submissions. Views require administrator permissions and make no
external diagnostic request. Clipboard failure leaves keyboard copying available.

Tools → Connector changes reads the existing four bounded audit stores and shows
at most 50 combined events, newest first. It displays time, account, helper,
operation, item ID and outcome without copying stored URLs, values or code. It is
not a complete WordPress activity log and does not expand backend retention.

Validation includes native WordPress first-install and preservation cases,
diagnostic privacy sentinels and permission checks, read-only views, every update
notice outcome, and browser-client progress/clipboard success and failure checks.

## Redirection default and automatic-update control in 1.7.4

New installations enable **Enable Redirection management through MCP** by default.
Existing settings, including disabled or missing legacy choices, stay unchanged
on upgrade and reactivation. The separate supported Redirection plugin, native
permissions, website binding, previews and explicit approval remain required.

Installed Plugins keeps the normal WordPress enable/disable auto-update control
available for the connector even before a successful GitHub check or when release
information is temporarily unavailable. The updater declares support for its own
plugin entry; it does not invent an update offer, force an update preference or
bypass website policy. The one-time installation default from 1.7.3 is unchanged.
Upgrading an earlier installation does not silently opt it into auto-updates.

Version 1.7.4 was also verified on WordPress 7.1.4 (the latest stable release at
publication) with PHP 8.3.36, including native update controls and fresh setup.
Future release checks target the latest stable WordPress version only.

Coding checks resolve the latest stable WordPress Coding Standards rules and the
latest PHP_CodeSniffer checker they officially support. The check log records
the installed package versions.

## Website configuration in 1.8.0

**ChurchWeb → Settings** includes **Prevent Imagify
from optimising PDFs**. It uses the documented `imagify_get_mime_types` filter to
remove only `pdf`, across ordinary uploads, bulk/manual optimisation and background
workers, independently of MCP sign-in. Images and other code’s exclusions stay in
place. Requires Imagify 2.3.6+. Missing/inactive Imagify is harmless.

New and upgrading installations enable protection when no choice is saved. Explicit
off/on choices survive later upgrades, reactivation and site rebinding. Copied site
settings stay paused until administrator review and save. Settings and diagnostics
report both the saved preference and effective state.

Exclusion preserves each PDF’s existing information. It does not assign languages,
rewrite PDFs or repair previously optimised files; restoration/replacement is
separate work. Imagify’s PDF displays and restore controls may be unavailable while
PDF support is excluded. The small configuration module retains the connector’s
existing identity and update channel. See [the plugin guide](readme.txt).

[Official filter reference](https://imagify.io/documentation/imagify-optimization-filter-hooks/).

## GeneratePress AI setup in 1.9.2

At the top of **ChurchWeb → Settings**, fill the GeneratePress One licence
field through your 1Password browser extension, or paste the key, then choose
**Install and activate GeneratePress AI**. Additional-field autofill may need a
one-time mapping. WordPress administrator permissions, the saved website binding
and an action nonce protect this POST-only operation. No Mac helper, local
application or setup code is used. Version 1.9.2 removes the former helper endpoint
and authorisation screen; the next administrator visit deletes old helper codes
and their expiry tasks.

Setup downloads the latest supported stable GeneratePress AI release from its
verified HTTPS update service, validates the package, and uses its native licence
manager. New installations receive the native WordPress automatic-update preference
once. Existing valid licences and later administrator choices are preserved.
Invalid/expired keys, missing entitlement, activation limits and outages produce
safe recovery messages. The inspected contract is GeneratePress AI 1.0.x; an
unreviewed release pauses setup. Releases and diagnostics contain no licence keys
or signed download addresses.

Unattended connector upgrades never install GeneratePress AI, retrieve a licence
or access 1Password. When setup is needed, an administrator warning points to the
licence form. GeneratePress AI's own updates use the licence saved on the website.

## Restore to defaults in 1.9.2

Choose **Restore to defaults** in Settings to enable the connector tools, including Imagify PDF protection and the single GeneratePress connection. From 2.11.0 existing revision retention choices are preserved. **Allow official Codex sign-in through the
alternative WP Rocket connection** is set to disabled. The action enables tools
for existing authorised GeneratePress clients as described on the settings page.

It also enables native automatic-update preferences for **ChurchWeb Connector itself**
and the installed plugins listed on the page: MCP Adapter, GeneratePress AI,
GenerateBlocks, WP Rocket, Imagify, Redirection, The SEO Framework,
Code Snippets and WS Form Pro. Unrelated plugin preferences remain unchanged.
Missing plugins are not installed or selected. Hosting policy and per-plugin
restrictions still apply, and a warning identifies preferences that could not be
enabled. No plugin is activated, licensed or updated by restoration.

Restoration requires a deliberate administrator POST with its own action nonce
and plugin-update permission on the reviewed, bound website. Opening settings,
reactivation and automatic upgrades never restore defaults. Later manual choices
remain until another deliberate restore.

## Fresh connection defaults and consolidated settings in 1.9.3

A fresh administrator activation saves and enables the single GeneratePress
connection immediately, with alternative WP Rocket Codex trust off. That trust
option is independent of the selected primary method. Existing saved choices,
including an old unfinished setup or disabled bridge, are preserved. All checkboxes
show their stored value; no unsaved preselection is substituted when rendering.
Status, diagnostics, instructions and the actual provider use the same choice.
Unavailable or unsupported GeneratePress setup is reported as needing attention,
without relabelling the selected mode as separate connections.

Status combines connector information, plugin readiness and PDF protection results.
Green means ready or deliberately switched off; yellow means a waiting optional
plugin or non-blocking step; red identifies a missing requirement or important
problem. Every light has a text label. All 11 editable checkboxes, including PDF
protection, share one Settings form. Restore to defaults is in that same area.

## MCP access status in 1.9.4

Status reports the enabled route to the additional WordPress and plugin tools
through MCP for new Codex connections. GeneratePress is primary when its bridge
is on. With the bridge off and alternative Codex sign-in on, the separate WP
Rocket route is reported, including missing native library/adapter setup.
With both options off, a yellow warning explains that no connector MCP route is
enabled for new Codex connections and links to Settings. Locally ready enabled
MCP helpers also wait in yellow until connection setup is complete; deliberately
off helpers, native plugin presence and Imagify PDF protection retain their own
states. Native GeneratePress authoring remains independent.

The warning does not claim that existing authorised connections are revoked or
that direct REST APIs have been disabled. The setup instructions and diagnostic
state follow the same choices. No authentication, feature permission, saved
preference, connection record or vendor REST policy is changed by this revision.

## Used CSS waiting status in 1.9.5

When the Used CSS helper is enabled but WP Rocket's **Remove Unused CSS** option
is switched off, Website plugins and features shows amber **Waiting**. The message
explains that clearing becomes available if the administrator chooses to enable
the option in WP Rocket. This configuration choice requires no corrective action.
Missing native interfaces, unsupported versions and clearing-permission issues
retain their error status. Reading the status changes no settings or caches.

## Adapter setup and dismissible WP Rocket warning in 1.9.6

Pending initial MCP Adapter setup survives Save settings and Restore to defaults.
It can start on the Installed Plugins confirmation after single or bulk activation,
as well as on ChurchWeb Connector settings. Setup still uses an administrator's
nonce-protected request, site binding, native permissions, expiry and one attempt.
Ordinary visits and unattended connector updates do not install plugins; deliberate
adapter deactivation after completed setup remains respected. If JavaScript is
unavailable, use the native Plugins screen to install and activate MCP Adapter.

The missing-WP-Rocket setup warning remains visible by default and now has a
standard dismiss button. Dismissal is remembered for that administrator on the
current website. Other administrators, other dependency warnings, saved feature
choices and readiness checks are unaffected. WP Rocket is not needed to install
or activate MCP Adapter or to use the primary GeneratePress connection.

## Current MCP Adapter readiness in 1.9.7

A previous completed setup no longer produces a completed message when the adapter
is unavailable now. The notice and settings page distinguish an installed but
inactive adapter, a removed adapter, and a plugin marked active whose interfaces
are unavailable. A currently loaded compatible adapter still shows ready.
These read-only status changes do not install, reactivate or queue plugins.
Upgrades and deliberate deactivation keep their existing behavior; use the setup
button for an explicit retry when needed.

## Top MCP Adapter setup control in 1.9.8

The working Set up MCP Adapter button, progress and retry now appear in the top
administrator warning, replacing the settings-page link and the lower duplicate
control. The existing nonce-protected setup request and native permissions remain.
The client is loaded wherever the warning offers this button. Automatic setup
still runs only on the existing connector settings and activation-confirmation
screens; other administrator pages offer explicit setup only. Upgrade behavior
and deliberate adapter deactivation remain unchanged.

## Reviewed posts with PDFs

On the native GeneratePress connection, use `church-connector/get-post-workflow`
to read the post, numbered File blocks and current state hash. Review
`preview-pdf-replacement` with the same-site Media Library attachment ID and
plain-text label. This updates the embedded and visible file links and preserves
the inline preview configuration. Review `preview-draft-date` with a site-local
date or time. Apply either approved edit using `apply-post-edit`. Opening the
signed-in preview keeps a date approval valid when the saved draft is unchanged.
WordPress adds the translated embed description to the saved file label when it
renders the page. Replacement handles recognised older File blocks and directs
you to the editor for markup it cannot verify.

To publish a draft with a saved current or past date, use
`preview-draft-publish` and review the post, date and PDFs. For publication
or scheduling, show the complete wording and any saved excerpt from a short
draft. For a long or complex draft, give the signed-in WordPress preview link
and identify what to check. The editor also displays the saved excerpt. Then use
`apply-draft-publish` with explicit confirmation. These tools require the
connector's GeneratePress bridge and REST-backed features. Native permissions,
expiry, current-state checks and read-back apply.

## Editorial and navigation tools in 1.11.0

Use the native GeneratePress connection with the connector bridge and REST-backed
tools enabled. Pass the exact site URL to each tool.

- `search-media-library` finds editable attachments by filename, title, MIME type
  or upload dates. `search-editorial-posts` finds editable posts by category,
  dates and status, returning IDs for reuse.
- `get-publication-workflow` reads an exact ordinary post or page. Review
  `preview-publication-schedule` to schedule or reschedule, or
  `preview-cancel-schedule` to return a scheduled item to draft. Explicitly
  confirm with `apply-publication-schedule`; it verifies the native WP-Cron event.
- Use `preview-page-body-transfer` to replace a published page’s body with a reviewed draft page’s saved body on the same site. Read both state hashes with `get-details-blocks`. Review the live destination, draft and before/after bodies. After explicit approval use `apply-post-edit`, verify both pages and retain the returned recovery revision ID.
- Use `preview-unpublish` to review returning one published post or page to
  draft. Use the current `get-publication-workflow` hash and show the exact
  item, public URL and known dependencies. After explicit approval use
  `apply-unpublish` with `confirm_unpublish` set to true. It verifies the draft
  and returns its former public URL and editor link. Check the former URL and
  affected listings signed out. Direct URLs to linked PDFs and other media can
  still work. Review assigned home and posts pages, pages with published or
  scheduled descendants, and unrecognised custom permalinks in WordPress.
- Use `preview-page-publication` and `apply-draft-publish` for a reviewed draft
  page and an explicit current or past site-local date.
- Find a saved revision with GeneratePress. Use `compare-post-revision`,
  `preview-revision-restore` and `apply-revision-restore` to review and verify
  changes to the title, content and excerpt while preserving publication state.
- Use `get-navigation-menu`, `preview-navigation-menu-edit` and
  `apply-navigation-menu-edit` to add, relabel, retarget, reorder or nest one
  link in an existing classic menu. The preview shows the full proposed menu.
- get-hook-source requires site_url, one editable classic Hook id and confirm_source_read set to true. Administrators only. Returns untrusted saved text up to 32 KiB, a SHA-256 fingerprint, rules, placement and saved execution flags. Common secret indicators block retrieval. Screening cannot recognise every private value. Only request code suitable for disclosure to the client. Never execute or log the result.
- `list-element-display-rules` reads locations, exclusions and audiences for
  draft or published classic GeneratePress Premium Elements.

Apply tools require native WordPress permissions, explicit approval and the
latest owner-bound preview. Connector activity records write attempts.


## Reviewed design changes and Redirection administration

The connector adds design tools for GeneratePress Premium Block Elements and
GenerateBlocks Pro forms, overlays and conditions. Use `list-design-items` and
`get-design-item` first. Review `preview-design-change` and the usage found by
GenerateBlocks Pro, then explicitly approve `apply-design-change`. The available
operations depend on the item type and native plugin permissions.

From Connector 2.26.0 redirect management requires stable Redirection 5.11.0 or later and working native REST and matching interfaces. When a check fails, update or repair Redirection and check again. The Connector preserves existing rules and settings.

For Redirection use `search-redirection-rules`, `get-redirection-group-details`,
`get-redirection-log-count`, `get-redirection-rule-defaults` and
`export-plain-redirection-rules`. Review group, selected batch, disabled-import
and rule-default changes with `preview-redirection-admin` before applying with
`apply-redirection-admin`. Permanent removals need explicit confirmation.

From 2.9.1, resume also verifies ordinary Yoast duplicates against the selected original. Never unlink a draft automatically. Check ChurchWeb and status for the latest failure. For static cards an authorised operator can use Compare migration to inspect protected paired views, select full-frame PNGs and retain the private measurements. Retrieve the digest record with the evidence operation and the same session. Hold if scripts, missing assets or incomplete interaction checks prevent equivalent review. Images remain local. Inspect them before human review and separate publication approval.

From 2.10.0 an authorised client can request a page pair with the saved review session. Keep the one-use render token in memory. Compare both pages privately, validate current state and submit matching evidence before human review. The optional repair operation requires approval and the protected render proof. It previews only restoration of an explicit original grid row gap on the working draft. After separate application re-read both pages and repeat comparison. Publication requires its own approval and recovery checks.
