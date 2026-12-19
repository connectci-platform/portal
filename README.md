# Connect.CI Portal

**A single Drupal platform powering the web presence of 13+ cyberinfrastructure communities.**

Connect.CI is a web-based platform for collaboration across the national research computing ecosystem. Originally built to manage project workflows for regional cyberteams, it has grown into a comprehensive community infrastructure hosting thirteen community sites — including ACCESS Support, the Campus Champions program, the Cyberinfrastructure Community-wide Mentorship Network (CCMNet), and the Open OnDemand Community Hub — on a single shared codebase. Each program selectively enables and configures a common set of features while sharing one user base, knowledge base, and tag taxonomy, so a member's profile, skills, and contributions persist as they move between communities.

A research paper describing the platform and its operational model appeared at PEARC '26 — see [Citation](#citation) below.

---

## What it does

The platform provides a common set of features that each community selectively enables and configures:

- **People directories** — searchable per-community directories with skills, interests, and expertise tagging (surfaced on ACCESS Support as the CSSN directory).
- **Affinity groups** — topical communities with coordinators, goals, meeting notes, announcements, and mailing lists.
- **Events** — recurring events with registration, waitlists, surveys, reminders, and archived recordings.
- **Knowledge base** — curated tutorials and documentation with community voting and Ask.CI Q&A integration.
- **Mentorship & matchmaking** — structured mentor/mentee engagements with goal setting and progress tracking (CCMNet, ACCESS MATCH, Campus Champions AI Mentorship).
- **Recognition** — a cross-community "community persona," badges, and an Open OnDemand Contributor Wall.
- **Appverse** — a GitHub-synchronized catalog of Open OnDemand application configurations with an editorial workflow.
- **AI integration** — a retrieval-augmented generation (RAG) support chatbot, Model Context Protocol (MCP) servers for live platform data, and JSON/plain-text content APIs.
- **Federated identity** — CILogon single sign-on across all communities.

Communities served include ACCESS Support, the Campus Champions program, CCMNet, the Open OnDemand Community Hub, the Pennsylvania Science DMZ, and several regional cyberteam sites (originating with the Northeast Cyberteam).

---

## Architecture

The platform is a Drupal 10 application built around the **Domain** module, which lets one codebase present many sites. Domain-specific theming, configuration, and content are layered on top of shared subsystems.

Custom functionality is organized into several groups:

**The `access` module suite** ([connectci-platform/access](https://github.com/connectci-platform/access)) — 18 focused submodules implementing most of the community subsystems:
`access_affinitygroup`, `access_events`, `access_badges`, `access_news`, `access_outages`, `access_cilink`, `access_shortcodes`, `access_misc`, `access_entity_copy`, `access_match_engagement`, `access_content_api`, `access_llm`, `ccmnet` (mentorship), `cssn` (directory), `ondemand`, `ticketing`, `user_profiles`, and `recurring_events_surveys`.

**Portal-level modules** (in this repository) — cross-cutting concerns maintained directly in the portal:
`ood_software` (Appverse/OnDemand application catalog), `ood_contributions`, `openid_connect_cilogon_client` (federated SSO), `campuschampions`, and `viewsoverride`.

**Shared and external modules** — some functionality is packaged as standalone repositories (see [Repository layout](#repository-layout)): CiDeR resource ingestion (`operations_cider`), seamless CILogon (`drupal_seamless_cilogon`), infrastructure news (`infrastructure_news`), search-API helpers (`webform_submission_search_api`), and development fixtures (`amp_dev`).

**Themes** — four custom themes drive presentation:

- **`ood`** and **`pascience`** (in this repository) — the OpenOnDemand-community and PA-ScienceDMZ themes.
- **[connectci-platform/aspTheme](https://github.com/connectci-platform/aspTheme)** — the primary Tailwind-based theme used by ACCESS Support and most domains.
- **[connectci-platform/campus-champions-theme](https://github.com/connectci-platform/campus-champions-theme)** — the Campus Champions community theme.

### Tech stack

- **Drupal 10.6** / PHP 8.3
- **Domain** module for multi-site-from-one-codebase
- **Search API** for faceted search across events, resources, and the professional directory
- **Recurring Events** for the events subsystem
- **CILogon / OpenID Connect** for federated SSO
- **Feeds** for automated ingestion from the ACCESS CiDeR resource repository
- **Tailwind CSS** in the custom themes
- **DDEV** for local development; **Pantheon** for hosting; **Cypress** for end-to-end testing

---

## Repository layout

The bulk of the custom code is in **this repository** (portal-level modules, the `ood` and `pascience` themes, all site configuration, build and deploy tooling). Several subsystems are maintained as standalone repositories and assembled at build time via Composer:

| Repository | Contents | Owner |
|------------|----------|-------|
| **connectci-platform/portal** (this repo) | Drupal site, portal-level modules, `ood`/`pascience` themes, config, tooling | connectci-platform |
| [connectci-platform/access](https://github.com/connectci-platform/access) | The `access` module suite — 18 community subsystems | connectci-platform |
| [connectci-platform/aspTheme](https://github.com/connectci-platform/aspTheme) | Primary Tailwind theme | connectci-platform |
| [connectci-platform/campus-champions-theme](https://github.com/connectci-platform/campus-champions-theme) | Campus Champions theme | connectci-platform |
| [connectci-platform/amp_dev](https://github.com/connectci-platform/amp_dev) | Development/data fixtures | connectci-platform |
| [connectci-platform/webform_submission_search_api](https://github.com/connectci-platform/webform_submission_search_api) | Search API helper module | connectci-platform |
| [access-ci-org/drupal_seamless_cilogon](https://github.com/access-ci-org/drupal_seamless_cilogon) | Seamless CILogon (shared ACCESS infrastructure) | access-ci-org |
| [access-ci-org/infrastructure_news](https://github.com/access-ci-org/infrastructure_news) | Infrastructure news (shared ACCESS infrastructure) | access-ci-org |
| [connectci-platform/operations_cider](https://github.com/connectci-platform/operations_cider) | Feed integration that ingests HPC resource data from the ACCESS Operations CiDeR API | connectci-platform |

Third-party dependencies (e.g. [UCBoulder/facets_honeypot](https://github.com/UCBoulder/facets_honeypot)) and all contributed Drupal modules are pulled via Composer and are not vendored here.

---

# Developer guide

## Development Environment

This project uses **DDEV** for local development. DDEV provides a consistent, containerized development environment that works across different operating systems.

## robo

We switched to the robo command so we could remove BLT as it's no longer supported. Some of the commands have been revised as well. Run `vendor/bin/robo list` to see every command.

| Command | Description |
| ------- | ----------- |
| ddevsetup | Arguments: `[GITHUB_TOKEN]` `[AMP_UID]`. Option: `--skip-files` skips the files download. Initial setup of the site with DDEV. Run from the host, not inside the container. Writes `.ddev/.env` (prompting for any value not passed or already set) and warns if any of the `R2_*` backup credentials are missing from it (see Local Development Setup), starts DDEV, sets the composer GitHub token, runs `cf:pulldb` if `backups/site.sql.gz` is missing, runs `cf:pullfiles`, then runs `did`. |
| did | Argument: optional domain number (from `ds`). Imports `backups/site.sql.gz` (fails if the file is missing; run `cf:pulldb` to get the latest backup), then runs `composer install`, `drush deploy` and `drush cim`, and turns off seamless CILogon. With a domain number it runs `ds` with it. Without one it enables `symfony_mailer_log` and the sendmail transport so mail goes to Mailpit. Ends with `uli`. |
| uli | Login locally with your personal username set via AMP_UID env var. Falls back to uid 1 if not set. |
| ds | Long form: `domain-switch`. Argument: optional domain number. Switches the default domain. With no argument it lists the domains and asks which one to use. |
| mds | Create file (robo/assets/md/md-xxx) that will set the default domain on multidev site. |
| deploy | Runs `drush deploy` and then sets the default domain. Accepts an optional domain number argument. |
| cex | Export config files and then restore the deleted files. This is helpful if you aren't deleted any config files and want to get past the deleted views. |
| snap:create | Create snapshot. |
| snap:restore | Restore snapshot. |
| checkout | Arguments: `branch` `[domain_number]`. Checks out and pulls the branch, then runs `composer install`, `drush deploy`, `ds` (when a domain number is given) and `uli`. Refuses if the branch is checked out in another worktree and prints that worktree's path. Stops if the checkout or pull fails. |
| tree:new | Argument: `branch`. Creates a git worktree at `../worktrees/<branch>`, runs `composer install` in it, copies `.ddev/.env`, symlinks `files`, `backups` and `.claude` from the main project, rewrites `.ddev/config.yaml` with a project name and hostnames for the branch (marked assume-unchanged), then runs `ddevsetup --skip-files` in the worktree. |
| tree:config | Run inside a worktree. Resets its `.ddev/config.yaml` after a merge or rebase, rewrites the project name and hostnames for the branch, and marks it assume-unchanged again. |
| tree:del | Argument: `branch`. Deletes the worktree's DDEV project, then removes the worktree at `../worktrees/<branch>`. |
| cf:pulldb | Alias: `gh:pulldb`. Downloads the latest sanitized database (`db/latest.sql.gz`) from the private Cloudflare R2 bucket into `backups/site.sql.gz`, moving any existing backup aside first. The [(A) Database to R2](https://github.com/connectci-platform/portal/actions/workflows/backupdb.yml) workflow uploads it nightly. Runs from the host or inside DDEV and needs the `R2_*` values in `.ddev/.env`; fails with a clear message when they are missing. |
| cf:pullfiles | Alias: `gh:pullfiles`. Downloads the latest files backup (`files/latest.tar.gz`) from the private Cloudflare R2 bucket and installs it into `web/sites/default/files`. The [(A) Files to R2](https://github.com/connectci-platform/portal/actions/workflows/backupfiles.yml) workflow uploads it nightly. Refuses to overwrite a symlinked files directory, and replaces the contents in place when the directory is a DDEV bind mount. Same `R2_*` requirements as `cf:pulldb`. |
| cypress | Arguments: `[test_folder]` `[1]`. Runs cypress tests on accessmatch1. Add a space and the test you want to run for other tests (ie: robo cypress crct). A second argument of `1` runs `drush updatedb` and `drush cr` first. |
| su | Checks for composer security updates and triggers the GitHub composer updates action for each one found. |
| ciupdate | Arguments: `module` `[version]`. Used by the GitHub composer updates action. Updates the module (or Drupal core for `drupal/core`) and logs the version change. |
| log:all | Rsyncs the accessmatch.live logs into `backups/logs/`, replacing what is there. Needs Terminus. |
| gh:keepalive | This will echo bing every 2 minutes in order to keep a codespace running. Use with caution as if you forget this is running and don't close your codespace, you may run up your minutes. You can use ctrl+c to stop this command from running. |
| gh:pr | This command will create a github pull request. It will ask you for the description and then fill in the rest of the template for you. |
| gh:unpin | Resets custom module versions in `composer.json`/`composer.lock` to what `origin/<base>` uses. Option: `--base=<md-dev\|main>` (default `main`). Warns if a pinned module branch has commits not in the base version, never commits. |
| gh:tag | Argument: `x.y.z`. Returns the tag with the patch number incremented. Used internally. |
| pmd:check | Checks if a multidev environment exists on Pantheon. |
| pmd:create | Argument: `md-xxxx`. Creates a multidev environment on Pantheon from accessmatch.test and runs `drush deploy` on it. |

## drush

Drush commands added by our custom modules. Run them with `ddev drush <command>`, and use `ddev drush list` or `ddev drush help <command>` for the full list and options.

### access

| Command | Alias | Description |
| ------- | ----- | ----------- |
| access:ingest-orgs | ingest-organizations | Imports ACCESS organizations. |

### access_affinitygroup

| Command | Alias | Description |
| ------- | ----- | ----------- |
| access_affinitygroup:initConstantContact | initConstantContact | Saves every affinity group so its Constant Contact list is created, then adds the group's existing members to that list. |
| access_affinitygroup:showAffinityGroups | showAffinityGroups | Lists affinity groups and their members. Argument: optional group title (case-sensitive). Options: `--uidonly` shows only user IDs, `--headonly` lists the groups without members. |
| access_affinitygroup:showNews | showNews | Prints the news items published in the last week. |
| access_affinitygroup:showEventsI | showEventsI | Lists event instances. |
| access_affinitygroup:showEventsS | showEventsS | Lists event series. |
| access_affinitygroup:newsRollup | newsRollup | Builds the weekly news digest and prints it without sending. |
| access_affinitygroup:importAllocations | importAllocations | Runs one slice of the allocations user import that cron runs, using the settings on the Constant Contact admin form. |
| access_affinitygroup:syncAGandCC | syncAGandCC | Syncs affinity group members with their Constant Contact lists. Currently limited to a fixed range of groups. |
| access_affinitygroup:allocCleanObs | allocCleanObs | Cleans up users whose allocations are obsolete. Currently limited to a fixed range of users. |

### access_misc

| Command | Alias | Description |
| ------- | ----- | ----------- |
| access:create-user-from-api | access-create-user | Argument: ACCESS username (without `@access-ci.org`). Creates a Drupal user from the allocations API, for ACCESS staff who need an account but have no active allocation. |

### user_profiles

| Command | Alias | Description |
| ------- | ----- | ----------- |
| user_profiles:mergeUser | mergeUser | Arguments: `from_uid` `to_uid`. Moves user data from one user to another and blocks the source user. |

### access_badges

| Command | Alias | Description |
| ------- | ----- | ----------- |
| badges:sort | badges-sort | Sorts every user's badges to match the badges taxonomy order. |

### access_events

| Command | Alias | Description |
| ------- | ----- | ----------- |
| access-events:backfill-timezones | access-events-tz | Sets missing event series timezones from each author's account timezone and reports rows that need review. Safe to re-run. |

### campuschampions

| Command | Alias | Description |
| ------- | ----- | ----------- |
| campuschampions:exportAffinityGroups | drush-cc, affinity-groups | Exports affinity groups and emails the CSV report. Run with `--uri` set to the Campus Champions domain. |
| campuschampions:generateBreakdownStats | drush-cc, breakdown-stats | Generates the stats used on the front page. |
| campuschampions:update-stats | cc-stats | Updates the Campus Champions homepage stats now. |
| campuschampions:identify-edu-missing-carnegie | cc-edu-missing | Lists Campus Champions with .edu emails who have no Carnegie code. Options: `--export` writes a CSV, `--all-users` checks every user. |
| campuschampions:populate-carnegie-codes | cc-populate | Populates Carnegie codes and ACCESS Organizations from each user's institution. Options: `--dry-run`, `--limit=N`, `--organizations-only`, `--auto-approve` (accept partial matches without prompting), `--all-users`, `--edu-only`. |

### ood_contributions

| Command | Alias | Description |
| ------- | ----- | ----------- |
| ood:discourse-stats | ood-disc-stats | Fetches and stores daily Discourse post statistics. Option: `--since=YYYY-MM-DD` re-fetches every day from that date. |
| ood:store-stats | ood-stats | Stores GitHub contribution statistics. |
| ood:discourse-contrib | ood-disc-contrib | Stores Discourse user contribution statistics. |

### ood_software

| Command | Alias | Description |
| ------- | ----- | ----------- |
| appverse:sync-repo | avsc | Argument: GitHub repo URL. Refreshes the Repo node for that repo. |
| ood:assign-owners | | Sets each Appverse app's author to its top GitHub contributor. Dry run by default. Options: `--apply`, `--github-owner=<owner>`. |
| appverse:backfill-inferred-repos | appverse-backfill | Creates inferred Repos for legacy Apps with no parent Repo. Option: `--chunk=N` (default 25). |
| appverse:repair-moderation | | Reports nodes that lost their moderation state and repairs listed ones. Dry run by default. Options: `--bundle=appverse_repo\|appverse_app`, `--nids=1,2`, `--apply` (needs `--nids`). See the command's help for the report columns. |
| appverse:release-check | | Checks each published repo for a new GitHub release and reviews new ones. The daily cron job runs this on live. |
| appverse:seed-review | | Argument: path to a review artifact JSON. Creates a draft Appverse review from it. Options: `--repo=<url>`, `--reports-dir=<dir>` (attaches the reports), `--force` (seed even if a review for that repo and SHA exists). |

## Testing

### What to test where

Decide the test layer from what changed, not from the ticket. Test at the lowest layer that can actually assert the behavior.

- **PHP logic → kernel/unit test (PHPUnit).** Access and visibility gating, permissions, services, query builders, computed fields, cache-tag correctness — anything where you can construct inputs and assert outputs without a rendered page. Use a Unit test when no Drupal services are involved, a Kernel test when you need the container, entities, or the database. These run on every pull request via the PHPUnit workflow, so a logic change should land with the test that proves it.
- **User-visible flow → Cypress test.** Multi-step journeys (submit a form, an admin approves it, the state changes), auth-gated paths, navigation and redirects, and cross-system integration where the value is that the whole path works end to end. Prefer a kernel test when the same behavior can be asserted as logic; reach for Cypress when the concern is genuinely "does this work in a real browser."
- **Presentation only → manual look, no test.** CSS, tailwind, Twig markup, spacing, color, and font changes are verified in the browser on the multidev at review. Writing an automated test to assert a heading size or an italic style is brittle and low value, so don't. "No automated test" is the correct answer here.

When a change spans layers, split the coverage: the logic gets a kernel test and the flow gets a Cypress test, rather than duplicating the same assertion in both. Name the expected tests in the issue's Testing section so they are part of the acceptance criteria, not a review-time afterthought.

### Cypress Testing

This project includes Cypress for end-to-end testing. The Cypress configuration is located in `tests/cypress/`.

#### Configuring the Base URL

The base URL for testing is configured in `tests/cypress/cypress.config.js`. By default, it's set to the local DDEV environment.

**Available URLs for testing:**
- **Local DDEV**: `https://cyberteam-drupal.ddev.site` (default)
- **Access Match**: `https://accessmatch.ddev.site`
- **CCMNet**: `https://ccmnet.ddev.site`
- **ConnectCI**: `https://connectci.ddev.site`
- **CRCT**: `https://crct.ddev.site`
- **Campus Champions**: `https://campuschampions.ddev.site`
- **COCO**: `https://coco.ddev.site`
- **Great Plains**: `https://greatplains.ddev.site`
- **KYCT**: `https://kyct.ddev.site`
- **NECT**: `https://nect.ddev.site`
- **OnDemand**: `https://ondemand.ddev.site`

#### Running Cypress Tests

1. **Navigate to the Cypress directory:**
   ```bash
   cd tests/cypress
   ```

2. **Run with a specific URL using environment variable:**
   ```bash
   # Test accessmatch domain
   CYPRESS_BASE_URL=https://accessmatch.ddev.site npm run cypress:run

   # Test crct domain
   CYPRESS_BASE_URL=https://crct.ddev.site npm run cypress:open

   # Test production (if available)
   CYPRESS_BASE_URL=https://your-production-site.com npm run cypress:run
   ```

#### Using Robo for Cypress

You can also run Cypress tests using the robo command:
```bash
vendor/bin/robo cypress [test_name]
```

For example:
- `vendor/bin/robo cypress` - Runs tests on accessmatch1
- `vendor/bin/robo cypress crct` - Runs tests on crct domain

### Accessibility Testing with Axe

This project includes automated accessibility testing using [axe-core](https://github.com/dequelabs/axe-core) and [cypress-axe](https://github.com/component-driven/cypress-axe).

#### Running Accessibility Tests

Accessibility tests are located in `tests/cypress/cypress/e2e/axe/` and test key pages across the site for WCAG compliance.

**Local Testing:**
```bash
cd tests/cypress
# Run all accessibility tests (default domain: accessmatch)
CYPRESS_BASE_URL=https://accessmatch.ddev.site npm run cypress:run -- --spec "cypress/e2e/axe/**/*.js"

# Or test on a different domain
CYPRESS_BASE_URL=https://connectci.ddev.site npm run cypress:run -- --spec "cypress/e2e/axe/**/*.js"
```

**GitHub Actions:**
The accessibility tests run automatically when you include `#a11y` in your:
- Commit message
- Pull request title
- Pull request body

Example commit: `git commit -m "Fix navigation aria-labels #a11y"`

#### Accessibility Reports

When tests run, detailed HTML and CSV reports are generated in `tests/cypress/cypress-a11y-reports/`:
- **summary.html** - Overview of all violations grouped by severity
- **Individual HTML reports** - Detailed breakdown for each tested page
- **CSV files** - Violation data for further analysis

**In CI/CD**, reports are:
1. Uploaded to the [cypress-a11y repository](https://connectci-platform.github.io/cypress-a11y/) at `reports/YYYYMMDD/BRANCH_NAME/RUN_ID/summary.html`
2. Available as GitHub Actions artifacts (downloadable for 90 days)
3. Linked in the GitHub Actions run summary
4. Posted to Slack (#cypress-git-notifications) with direct links

#### Controlling Test Failures

By default, accessibility tests **report violations but do not fail**. This allows you to track and fix issues progressively.

To make tests fail on specific severity levels, set the `CYPRESS_A11Y_FAIL_ON` environment variable:

```bash
# Fail on critical issues only
CYPRESS_A11Y_FAIL_ON=critical npm run cypress:run

# Fail on serious and critical issues
CYPRESS_A11Y_FAIL_ON=serious,critical npm run cypress:run
```

**Severity Levels:**
- **Critical** - Serious impact on accessibility, must be fixed
- **Serious** - Significant barrier for some users
- **Moderate** - Noticeable issue but not blocking
- **Minor** - Small improvements that enhance accessibility

#### Custom Accessibility Helper

The project includes a custom `cy.a11yCheckWithReport()` command that:
- Runs axe-core analysis on the current page
- Generates detailed HTML and CSV reports
- Logs violation counts by severity
- Optionally fails tests based on severity thresholds

**Example usage:**
```javascript
describe('My Page Accessibility', () => {
  it('should be accessible', () => {
    cy.visit('/my-page');
    cy.injectAxe();
    cy.a11yCheckWithReport();
  });
});
```

## Github Actions

| Workflow                                                                                                                                                                                                                                                                                                                                                                                              | Ran                            | Description                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| --------                                                                                                                                                                                                                                                                                                                                                                                              | ---                            | -----------                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| (A) Config Sync — Run backups <br /> [![(A) Config Sync — Run backups](https://github.com/connectci-platform/portal/actions/workflows/configsync.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/configsync.yml)                                                                                                                                                 | Weekly on Wed. Afternoon       | Pulls in the prod database, then builds the site from the production db. Next, it diffs the config files from the last git tag and creates a file to checkout all of those files so they don't change. Then it runs ```drush cex -y``` and runs the diff file to checkout anything that has changed since the last tag, any git files that are left over are committed to a new branch and the pull request is created. |
| (A) Database to R2 <br /> [![(A) Database to R2](https://github.com/connectci-platform/portal/actions/workflows/backupdb.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/backupdb.yml)                                                                                                                                                               | Daily in the early morning, Manual | This builds the site from the lastest db and then runs everything needed for the dev version of the site. Enables modules, and sanitizes the db. Once this all is complete, the db is exported and uploaded to the private Cloudflare R2 bucket as `db/latest.sql.gz` (the bucket deletes objects after 7 days). Runs only on main, since there is one shared copy; a manual run from another branch must check `allow_branch` and overwrites that copy. This is the db used by the Cypress and PHPUnit workflows and pulled by `robo cf:pulldb`.                                                                                                                |
| (A) Deploy to dev <br /> [![(A) Deploy to dev](https://github.com/connectci-platform/portal/actions/workflows/main.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/main.yml)                                                                                                                                                                                     | Any push to main or md- branch | This builds the site using the robo command and then pushes the built version to the hosts dev site on pantheon. You can skip this workflow by adding ```#nobuild``` to your commit message. On initial push of md- branch this will create the md site on pantheon. After the push it waits for Pantheon's Sync code workflow and runs ```drush deploy``` on that environment (dev, or the md- site), and the job fails if drush deploy fails. This will also setup the default domain if set using ```robo mds```                                                                                                                                                                      |
| (A) Files to R2 <br /> [![(A) Files to R2](https://github.com/connectci-platform/portal/actions/workflows/backupfiles.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/backupfiles.yml)                                                                                                                                                            | Daily in the early morning, Manual | This pulls the files from dev, cleans out the private directory, and uploads them to the private Cloudflare R2 bucket as `files/latest.tar.gz`. Runs only on main, since there is one shared copy; a manual run from another branch must check `allow_branch` and overwrites that copy. These are used by the Cypress workflow and pulled by `robo cf:pullfiles`.                                                                                                                                                                                                                                                                                       |
| (M) Cypress Tests <br /> [![(M) Cypress Tests](https://github.com/connectci-platform/portal/actions/workflows/cypress.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/cypress.yml)                                                                                                                                                                               | PR, Merge group, Manual        | Runs Cypress E2E tests against all sites (accessmatch, ccmnet, connectci, crct, campuschampions, coco, greatplains, kyct, nect, ondemand). Also runs axe accessibility tests when ```#a11y``` is in the commit/PR. Can specify which sites to test and a database dump URL via manual dispatch (blank uses the R2 backup).                                                                                                                                                  |
| (M) PHPUnit Tests <br /> [![(M) PHPUnit Tests](https://github.com/connectci-platform/portal/actions/workflows/phpunit.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/phpunit.yml)                                                                                                                                                                               | PR, Manual                     | Runs the PHPUnit kernel and unit tests for custom modules. Manual dispatch accepts a `@group` filter to scope which tests run.                                                                                                                                                                                                                                                                                                             |
| (A) Weekly sitemap health check <br /> [![(A) Weekly sitemap health check](https://github.com/connectci-platform/portal/actions/workflows/sitemap-check.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/sitemap-check.yml)                                                                                                                                       | Weekly on Mon.                 | Scheduled health check of the site's sitemap.                                                                                                                                                                                                                                                                                                                                                                                                |
| (A) Delete Multidev on PR close <br /> [![(A) Delete Multidev site on PR close](https://github.com/connectci-platform/portal/actions/workflows/prdelete.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/prdelete.yml)                                                                                                                                             | PR close                       | Deletes the Pantheon multidev environment when an md- branch PR is closed. Recreates the md-dev branch from main if that branch's PR is closed.                                                                                                                                                                                                                                                                                             |
| (AM) Security Updates <br /> [![(AM) Security Updates](https://github.com/connectci-platform/portal/actions/workflows/secupdates.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/secupdates.yml)                                                                                                                                                                  | Weekdays (hourly Wed afternoon), Manual | Runs ```composer audit``` to check for security updates and triggers the Composer Updates workflow for each package with a security advisory. Posts the updates it starts to Slack, and fails if the audit cannot be completed.                                                                                                                                                                                                                                                                                                |
| (M) Composer Updates <br /> [![(M) Composer Updates](https://github.com/connectci-platform/portal/actions/workflows/updates.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/updates.yml)                                                                                                                                                                         | Manual                         | You specify the module or library name for the input box and click run. This will build the site, update the module and run the proper drush commands, and lastly run the Cypress tests. If all runs well, the updated composer.lock file will be committed to a branch named after the update and then a pull request will be created.                                                                                                       |
| (M) Create Release <br /> [![(M) Create Release](https://github.com/connectci-platform/portal/actions/workflows/releases.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/releases.yml)                                                                                                                                                                     | Manual                         | Writes release notes from the PRs that reached main since the last tag and their Jira tickets (see Release notes below). With the default `auto` version it bumps minor when a feature shipped and patch otherwise; type a version to override. `dry_run` writes the notes and version to the run summary and stops. Otherwise terminus deploys to test, runs ```drush deploy``` there, and the tag and release are created only if that succeeds.                                                                                                                                                                                                 |
| (M) Release notes tests <br /> [![(M) Release notes tests](https://github.com/connectci-platform/portal/actions/workflows/release-notes-tests.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/release-notes-tests.yml) | PR touching the release notes scripts | Runs the PHPUnit tests for `.github/scripts/release-notes`. |
| (M) Deploy to Prod  <br /> [![(M) Deploy to Prod](https://github.com/connectci-platform/portal/actions/workflows/deployprod.yml/badge.svg)](https://github.com/connectci-platform/portal/actions/workflows/deployprod.yml)                                                                                                                                                                      | Manual                         | Builds the site from main and deploys the built artifact to the Pantheon live (production) environment via terminus, then runs ```drush deploy``` on live. The job fails if drush deploy fails.                                                                                                                                                                                                                                                                                                                         |

`drush deploy` (updb, cim, cache rebuild, deploy hooks) runs from these actions, not from a Pantheon Quicksilver hook, because Pantheon stops Quicksilver scripts after 120 seconds. A deploy started from the Pantheon dashboard, or a multidev created there instead of with `robo pmd:create`, gets the code but not the database updates or config import. Follow it with `terminus remote:drush <site>.<env> -- deploy -y`. If a drush deploy fails partway through the database updates, the site stays in maintenance mode. Check `updatedb:status` and `config:status`, then turn it off with `terminus remote:drush <site>.<env> -- state:set system.maintenance_mode 0 --input-format=integer`.

### Composer pin check

During a ticket you may pin a custom module to its feature branch in `composer.json` (for example `"connectci/access": "dev-d8-2865-login-lock"`). The `(M) Composer pins` workflow fails a PR into md-dev or main when a custom module's version in `composer.json` differs from the base branch, so a pin can't reach the base by accident. To fix it, merge the module PR first, then run `vendor/bin/robo gh:unpin --base=<md-dev|main>` and commit `composer.json` and `composer.lock`. The command warns if a pinned branch still has commits that aren't in the base version. For an intentional change (such as moving to a new major branch), add the `pin-change-ok` label to the PR. The md-dev → main PR compares against main, so it needs the label too.

### Release notes

Each release's notes are built by `.github/scripts/release-notes/release-notes.php`. It lists the PRs merged to main since the last tag, including the md-dev PRs each "Md dev" PR carried, finds each PR's D8 ticket from its branch (`md-NNNN`), title (`#NNNN` or `D8-NNNN`) or the Issue link section of its description, and writes one line per ticket: `- [Program] Ticket title (D8-NNNN, #PR)`.

- **Section** comes from the ticket type: Story is a Feature (and makes the release a minor version), Bug is a Fix, Task and Sub-task are Improvements. PRs with no ticket go under Maintenance. Use Story for something new a program can use, Bug for a fix, and Task for everything else, and write ticket titles a program would understand.
- **Program** comes from the ticket's most recent sprint, mapped in `.github/release-programs.json`. Anything unmapped is Connect.CI.
- **PR labels** override the ticket: `feature`, `fix`, `maintenance`, `security` (listed as "Security hardening" without the ticket title, since the repo is public) and `skip-release-notes`.
- Jira is read with the `JIRA_EMAIL` and `JIRA_API_TOKEN` repo secrets. The token is a scoped token with `read:jira-work`, so the workflow calls Jira through `https://api.atlassian.com/ex/jira/<cloud id>` (`JIRA_SITE` in `releases.yml`); a classic token would use `https://cyberteamportal.atlassian.net` instead. If Jira can't be reached, ticketed items are listed generically and the release still goes out.

## Getting Started

### Prerequisites
- [DDEV](https://ddev.readthedocs.io/en/stable/#installation) installed on your local machine
- [Docker](https://docs.docker.com/get-docker/) (required by DDEV)

### Local Development Setup

1. **Clone the repository:**
   ```bash
   git clone https://github.com/connectci-platform/portal.git
   cd portal
   ```

2. **Add your backup credentials:**

   The database and files backups live in a private Cloudflare R2 bucket. Ask the team lead for your personal read-only R2 key, then add it to `.ddev/.env` (gitignored; never commit it):
   ```bash
   R2_ACCESS_KEY_ID=...
   R2_SECRET_ACCESS_KEY=...
   R2_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
   R2_BUCKET=connectci-backups
   ```
   If DDEV is already running, run `ddev restart` so the container picks them up (this also installs `awscli`). `robo tree:new` copies `.ddev/.env` into new worktrees.

3. **Start DDEV and setup the site:**
   ```bash
   vendor/bin/robo ddevsetup [GITHUB_TOKEN] [AMP_UID]
   ```

   Or setup manually:
   ```bash
   ddev start
   vendor/bin/robo cf:pulldb
   vendor/bin/robo cf:pullfiles
   ddev exec vendor/bin/robo did
   ```

   If a download fails:
   - `aws` not found: run `ddev restart` so `awscli` is installed.
   - Missing or invalid `R2_*` values: fix `.ddev/.env`, then `ddev restart`.
   - Object not found: check that the latest [(A) Database to R2](https://github.com/connectci-platform/portal/actions/workflows/backupdb.yml) / [(A) Files to R2](https://github.com/connectci-platform/portal/actions/workflows/backupfiles.yml) run on main succeeded.

4. **Access the site:**
   - Main site: https://cyberteam-drupal.ddev.site
   - All configured domains:
     - https://accessmatch.ddev.site
     - https://ccmnet.ddev.site
     - https://connectci.ddev.site
     - https://crct.ddev.site
     - https://campuschampions.ddev.site
     - https://coco.ddev.site
     - https://greatplains.ddev.site
     - https://kyct.ddev.site
     - https://nect.ddev.site
     - https://ondemand.ddev.site

## Codespaces

This repository is setup to run in GitHub Codespaces with DDEV. If you are starting from scratch it'll take a little over 15 minutes to run through the setup script. The script will fully start DDEV and install the site. You will need to set two codespaces secrets in your personal github settings under codespaces located at: https://github.com/settings/codespaces

- AMP_GH_TOKEN_REPO
- AMP_UID

The ```AMP_GH_TOKEN_REPO``` secret will have a github token that has access to the cyberteam repositories with full repo control and ```AMP_UID``` is the user id of your user on the website. You can default to uid 1 if you don't have or know your user id.

Optionally, you can setup two other secrets to automatically login to terminus to connect to Pantheon. You can always run the command to login after install as well. These are the secrets to have the login setup for you:

- AMP_TERMINUS_EMAIL
- AMP_TERMINUS_TOKEN

The email secret is the email you use with pantheon and the token can be setup under your settings within your pantheon account.

### Github CLI

You can create, open, and ssh into your codespaces using Github CLI, see [install instructions](https://github.com/cli/cli#installation) to install on your local system. Once installed check out the [documentation](https://docs.github.com/en/codespaces/developing-in-codespaces/using-github-codespaces-with-github-cli) for commands you can use. You can authorize Github CLI by running the following command:

```gh auth login```

---

## License

Licensed under **GPL-2.0-or-later**, consistent with Drupal core and the broader Drupal ecosystem (the platform is a derivative work of GPL-licensed Drupal). See [LICENSE](LICENSE).

---

## Citation

If you use or reference this work, please cite:

> Julie Ma, Lissie Fein, Andrew Pasquale, Vikram Gazula, Kevin Brandt, Dhruva Chakravorty, Alan Chalker, Wayne Figurelle, Andrew Sherman, and Forough Ghahramani. 2026. The Connect.CI Portal: Building and Sustaining a Cyberinfrastructure Community Platform. In Practice and Experience in Advanced Research Computing (PEARC '26), July 26–30, 2026, Minneapolis, MN, USA. ACM, New York, NY, USA, 5 pages. https://doi.org/10.1145/3785462.3815904

```bibtex
@inproceedings{connectci-portal-2026,
  author    = {Ma, Julie and Fein, Lissie and Pasquale, Andrew and Gazula, Vikram and Brandt, Kevin and Chakravorty, Dhruva and Chalker, Alan and Figurelle, Wayne and Sherman, Andrew and Ghahramani, Forough},
  title     = {The Connect.CI Portal: Building and Sustaining a Cyberinfrastructure Community Platform},
  booktitle = {Practice and Experience in Advanced Research Computing (PEARC '26)},
  year      = {2026},
  month     = jul,
  address   = {Minneapolis, MN, USA},
  publisher = {ACM},
  doi       = {10.1145/3785462.3815904}
}
```
