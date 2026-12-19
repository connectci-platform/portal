# Watch Items

Things we are waiting on that need to be re-assessed periodically. Run `/watch-items`
in Claude Code to check every entry and get a report.

Each entry needs:

- **Current** — what we run today (version, patch, workaround).
- **Trigger** — the condition that means it is time to act.
- **Check** — how to verify the trigger (URL, command, issue link).
- **Action** — what to do once the trigger is met.
- **Last checked** — date and result, updated on each run.

When an item is resolved, delete it from this file.

---

## domain_menu_access — waiting on issue #3557310 to be merged and released

- **Current:** `drupal/domain_menu_access` pinned to the issue fork branch
  `dev-3557310-incompatibility-between-domain#2594665dbd1797ce1122082300ceb0c7219f611a`,
  pulled from the `domain_menu_access` VCS repository in `composer.json`
  (`https://git.drupalcode.org/issue/domain_menu_access-3557310.git`). The fork fixes
  the incompatibility between Domain Menu Access 2.x and Domain 3.x.
- **Trigger:** the fix from issue #3557310 is committed upstream **and** included in a
  tagged release newer than 2.0.1 (the latest release when this was pinned).
- **Check:** issue status at
  https://www.drupal.org/project/domain_menu_access/issues/3557310 (or
  `curl -sL "https://www.drupal.org/api-d7/node.json?nid=3557310"` and read
  `field_issue_status`; `2` = fixed, `7` = closed (fixed)). Then check releases with
  `curl -s https://updates.drupal.org/release-history/domain_menu_access/current` and
  confirm the new release contains the fix.
- **Action:** remove the `domain_menu_access` entry from `repositories` in
  `composer.json`, change the requirement back to a normal constraint (for example
  `^2.0.2`), run `composer update drupal/domain_menu_access`, and verify domain-specific
  menu visibility still works.
- **Last checked:** 2026-12-18 — issue status still Needs review (`8`); latest release is
  2.0.1; no commits on 2.0.x since 2025-04-08. Not triggered.

## better_exposed_filters — held on 7.x until select2 is replaced (D8-3163)

- **Current:** `drupal/better_exposed_filters` `^7.2` (7.2.0, `^10.3 || ^11 || ^12`) with
  `patches/bef-autosubmit-blur-resubmit-and-stale-cursor.patch` (jQuery version, D8-2813).
  BEF 8.x dropped annotation-based widget plugins, which breaks the `bef_select2` widget
  from the abandoned `drupal/select2` module. No views use `bef_select2` any more (D8-3163
  deploy 1 moved them to Choices.js), but `drupal/select2` is still required. A port of
  the autosubmit patch to BEF 8's vanilla-JS `auto_submit.js` is saved at
  `docs/bef-8-autosubmit-blur-resubmit-and-stale-cursor.patch`.
- **Trigger:** either (a) D8-3163 is done and no config references `bef_select2`, or
  (b) BEF announces end of life for the 7.x branch, or (c) a security advisory covers
  7.x without a 7.x fix.
- **Check:** `grep -rl bef_select2 docroot/sites/default/config/default`; Jira D8-3163
  status; `curl -s https://updates.drupal.org/release-history/better_exposed_filters/current`
  and read `<supported_branches>` (7.x still listed?) and the latest 7.x / 8.x versions;
  https://www.drupal.org/project/better_exposed_filters "Branch support" section.
- **Action:** change the constraint to `^8`, copy
  `docs/bef-8-autosubmit-blur-resubmit-and-stale-cursor.patch` over
  `patches/bef-autosubmit-blur-resubmit-and-stale-cursor.patch` (check it still applies to
  the new release), delete the docs copy, run `composer patches-relock` and
  `composer patches-repatch`, `drush updb`, export the changed views, and run
  `ccmnet/members-search-autosubmit.cy.js` and `ccmnet/members-facets.cy.js`.
- **Last checked:** 2026-12-18 — trigger (a) met except for ticket status: no `bef_select2` in
  config on main or live; D8-3163 is In Review, with the BEF 8 upgrade in its deploy 2.
  Supported branches are now 7.1 and 8.0 (7.2 dropped); latest 7.2.0 and 8.0.1
  (2026-12-11); no 7.x EOL announced.

## email_change_verification — waiting on a Drupal 11 release (or deprecation)

- **Current:** `drupal/email_change_verification` 1.0.0 (`composer.json`: `^1.0@beta`),
  whose `.info.yml` and composer metadata only declare `^9.1 || ^10`. We carry
  `patches/email_change_verification-d11-3430085.patch` (from MR !7 on issue #3430085,
  which only adds `|| ^11` to `core_version_requirement`) and allow the package in
  `extra.drupal-lenient.allowed-list` via `mglaman/composer-drupal-lenient` so composer
  will install it alongside Drupal 11 core. A PHPStan deprecation scan of the module
  came back clean on 2026-10-27.
- **Trigger:** either (a) a tagged release whose core compatibility includes `^11`, or
  (b) the module is deprecated / marked unsupported in favor of Email Confirmer (see
  issue #3337087, "Deprecate in favour of Email Confirmer?").
- **Check:** `curl -s https://updates.drupal.org/release-history/email_change_verification/current`
  and read the `<version>` / `<core_compatibility>` tags. For the deprecation question,
  read issue #3337087 and the project page
  https://www.drupal.org/project/email_change_verification for a status change.
- **Action:** (a) update to the new release, remove the patch from
  `composer.patches.json`, delete the patch file, remove
  `drupal/email_change_verification` from `extra.drupal-lenient.allowed-list` (and drop
  `mglaman/composer-drupal-lenient` if the list is then empty), then run
  `composer patches-relock` and `composer patches-repatch`. (b) draft a Jira ticket to
  migrate to `drupal/email_confirmer` + `email_confirmer_user`: port the subject, body,
  message, and 8-hour timeout from `email_change_verification.config`, and decide how to
  handle pending `mail_change` values at cutover.
- **Last checked:** 2026-12-18 — latest release is still 1.0.0 (`^9.1 || ^10`); MR !7 (D11)
  open and unmerged; issue #3337087 is Postponed (`4`), no deprecation. Not triggered.

## jsonapi_views — local patch for NULL view preview (500 on failed contextual argument)

- **Current:** `drupal/jsonapi_views` 1.2.0 with the local patch
  `patches/jsonapi_views-null-view-preview.patch` (listed in `composer.patches.json`).
  Issue #3202583 changed `ViewsResource::process()` in 1.2.0 to pass
  `$view->preview()` straight into `CacheableMetadata::createFromRenderArray()`.
  `preview()` returns NULL when the view build fails, for example when a contextual
  argument fails validation with the "not found" action. That turns the request into a
  500. Affected: `mcp_my_announcements` and `mcp_my_affinity_groups` (uid argument,
  `entity:user` validation) for anonymous requests. Covered by
  `tests/cypress/cypress/e2e/accessmatch3/x-api/mcp-views-api.cy.js`. The patch treats a
  non-array preview as an empty result and takes cacheability from the display plus the
  view's config tag. When this was added (2026-12-04), no upstream issue existed for it.
- **Trigger:** an upstream issue for this bug is fixed **and** the fix is in a tagged
  release newer than 1.2.0.
- **Check:** search the issue queue:
  `curl -s -G "https://git.drupalcode.org/api/v4/projects/project%2Fjsonapi_views/issues" --data-urlencode "search=createFromRenderArray"`
  (also try `search=preview`). Check releases with
  `curl -s https://updates.drupal.org/release-history/jsonapi_views/current`. Then
  confirm `src/Resource/ViewsResource.php` in the new release handles a NULL preview.
- **Action:** update `drupal/jsonapi_views`, remove its entry from
  `composer.patches.json`, delete the patch file, run `composer patches-relock` and
  `composer patches-repatch`, then run the accessmatch3 `x-api` Cypress specs.
- **Last checked:** 2026-12-18 — upstream issue #3599429 still open, no merge request found;
  latest release is 1.2.0. Not triggered.

## access_misc Ban → Advanced Ban migration code — remove once it has run on live

- **Current:** D8-3169 replaced core Ban with Advanced Ban. To carry the newest 700
  banned IPs across, the `access` repo's `access_misc` module carries one-time migration
  code: `access_misc_update_10046()` (`access_misc.install`) saves the IPs to state key
  `access_misc.advban_migration_ips`; `access_misc_modules_installed()`
  (`access_misc.module`) restores them when `advban` is installed, with
  `access_misc_deploy_advban_migration()` (`access_misc.deploy.php`) as a fallback. The
  shared logic is `src/AdvbanMigration.php`, tested by
  `tests/src/Kernel/AdvbanMigrationTest.php` and
  `tests/src/Kernel/AdvbanDeferredMigrationTest.php`.
- **Trigger:** on live, `advban` is installed, `ban` is uninstalled, the state key is
  gone (the IPs were restored), and update 10046 and the deploy hook are recorded as run.
- **Check:** `terminus drush accessmatch.live -- php:eval "var_dump(\Drupal::moduleHandler()->moduleExists('advban'), \Drupal::moduleHandler()->moduleExists('ban'), \Drupal::state()->get('access_misc.advban_migration_ips'), \Drupal::service('update.update_hook_registry')->getInstalledVersion('access_misc'), in_array('access_misc_deploy_advban_migration', \Drupal::keyValue('deploy_hook')->get('existing_updates', []), TRUE));"`.
  Expect `true`, `false`, `NULL`, `>= 10046`, `true`. Also confirm `advban_ip` has
  rows with reason "Migrated from Ban".
- **Action:** in the `access` repo, delete `src/AdvbanMigration.php`,
  `access_misc_modules_installed()` and the `AdvbanMigration` import in
  `access_misc.module`, `access_misc_deploy_advban_migration()` and its `AdvbanMigration` import in
  `access_misc.deploy.php` (a deploy hook that has run can be removed), and
  `AdvbanMigrationTest.php` / `AdvbanDeferredMigrationTest.php`. Keep
  `access_misc_update_10046()` but reduce it to an empty no-op, so the update
  numbering stays intact. Keep `AdvbanProviderExpiryTest.php`, which tests ongoing
  behavior.
- **Last checked:** 2026-12-18 — **Triggered.** On live: `advban` installed, `ban` uninstalled,
  state key gone, schema 10046, deploy hook recorded, 700 "Migrated from Ban" rows.

## choices/choices — overridden until Webform pins Choices 11.1.0 or later (D8-3163)

- **Current:** `composer.libraries.override.json` re-pins `choices/choices` to 11.2.4.
  Webform's `composer.libraries.json` (merged first by `wikimedia/composer-merge-plugin`,
  see `extra.merge-plugin` in `composer.json`) pins 11.0.2, which double-escapes option
  labels (for example `&` shows as `&amp;`). Choices.js replaced Select2 in D8-3163.
- **Trigger:** a `drupal/webform` release whose `composer.libraries.json` pins
  `choices/choices` at 11.1.0 or later.
- **Check:** after updating Webform,
  `grep -A4 '"name": "choices/choices"' docroot/modules/contrib/webform/composer.libraries.json`
  and read `"version"`.
- **Action:** delete `composer.libraries.override.json`, remove it from
  `extra.merge-plugin.include` in `composer.json` (drop `_include_order_note` with it),
  run `composer update choices/choices`, and check that a select label containing `&`
  renders once-escaped on a Choices widget.
- **Last checked:** 2026-12-18 — latest Webform is 6.3.2 (installed), which pins 11.0.2. Not
  triggered.
