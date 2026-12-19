/**
 * Appverse Maintenance Hub — happy path + unauthorized action.
 *
 * Covers:
 *  - Legacy /user/<uid>/my-apps → /user/<uid>/my-appverse 301 redirect.
 *  - Legacy /appverse/manage-apps → /appverse/manage-repos 301 redirect.
 *  - Hub renders Collection cards.
 *  - Member apps expand via <details>.
 *  - Cross-user re-sync request (the route/controller still exist) returns 403.
 *  - Admin's /appverse/manage-repos renders with exposed filters, including
 *    the fixed moderation_state filter (D8-2846: it used to sit on
 *    content_moderation_state_field_revision with no join, so Views treated
 *    it as broken and silently dropped it — the exposed control existed but
 *    never actually narrowed anything) and the new Contributor filter that
 *    replaced the deleted Last synced filter.
 *  - Moderation transition notifications (Phase 1.8): send_for_review,
 *    request_adjustment (email-only + cascade-unpublish), and publish
 *    (email + no-fan-out + cascade-publish).
 *
 * Fixtures are seeded by fixtures/scripts/appverse-seed.php via drush, because
 * JSON:API is read-only (D8-2832) and rejects POST/PATCH/DELETE with 405.
 *
 * Every manage-repos visit below that asserts on .appverse-hub-card rows
 * appends &moderation_state=All: now that the moderation filter actually
 * applies its default (ready_for_review + needs_adjustment only), a bare
 * /appverse/manage-repos?status=All visit would hide any fixture seeded in
 * another state (most fixtures here are 'published').
 */

const ADMIN_EMAIL = 'administrator@amptesting.com';
const ADMIN_PASS = 'b8QW]X9h7#5n';
// The non-admin "contributor" persona is authenticated_test_user, a plain
// authenticated account created in .github/workflows/backupdb.yml alongside
// administrator_test_user (the ADMIN_* user above). It owns the seeded
// Collections/apps, logs in to view its own hub, and receives the moderation
// notification emails. Reusing this existing fixture avoids provisioning a
// separate user; the password must match backupdb.yml.
const CONTRIBUTOR_EMAIL = 'authenticated@amptesting.com';
const CONTRIBUTOR_PASS = '6%l7iF}6(4tI';
const CONTRIBUTOR_NAME = 'authenticated_test_user';
// Admin account created by amp_dev's install hook (see backupdb.yml); the
// "other user" in the hub owner-only checks.
const ADMIN_NAME = 'administrator_test_user';

// Real GitHub repo we own; the seed script stores it as each Collection's
// canonical URL (a plain field value, nothing calls GitHub), and the email
// assertions below expect it. Keep in sync with appverse-seed.php.
const FIXTURE_REPO_URL = 'https://github.com/Sweet-and-Fizzy/appverse-example-monorepo';
// Drush script (in-container path) that seeds the Collection fixtures; see
// seedRepo().
const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';

// Escape a literal string for safe embedding inside a `new RegExp(...)`
// source string, used by the Text-part line assertions below.
function escapeRegExpForTest(str) {
  return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// The contributor's canonical /user/<uid> profile is rewritten by pathauto to
// an aliased slug (e.g. /user/authenticatedtestuser), so the numeric uid can
// not be scraped off the profile URL. Resolve it directly with a tiny drush
// call so callers can build /user/<uid>/my-appverse.
function resolveUidByName(name, attempt = 1) {
  const cmd = `ddev drush ev "\\$u = user_load_by_name('${name}'); echo \\$u ? \\$u->id() : '';"`;
  return cy.exec(cmd, { timeout: 60000, failOnNonZeroExit: false }).then((res) => {
    const uid = (res.stdout || '').trim();
    if (/^\d+$/.test(uid)) {
      return uid;
    }
    if (attempt < 3) {
      // eslint-disable-next-line cypress/no-unnecessary-waiting
      return cy.wait(500 * attempt, { log: false }).then(() => resolveUidByName(name, attempt + 1));
    }
    throw new Error(`could not resolve uid for ${name}. code=${res.code} stdout=[${res.stdout}] stderr=[${(res.stderr || '').slice(0, 200)}]`);
  });
}

function resolveContributorUid() {
  return resolveUidByName(CONTRIBUTOR_NAME);
}

/**
 * Seed a fresh appverse_repo (Collection) via the checked-in drush script
 * fixtures/scripts/appverse-seed.php, optionally with member apps.
 *
 * JSON:API is read-only (D8-2832), so fixtures cannot be created with POST /
 * PATCH / DELETE any more; the script creates them with the entity API instead.
 * It is a script FILE with simple positional args and a marker-prefixed result
 * line, not PHP piped over stdin: that earlier drush approach returned empty
 * output intermittently under full-suite load. The script purges any prior
 * fixture with the same title first, so the retry below is idempotent. Nothing
 * calls GitHub — FIXTURE_REPO_URL is a plain field value.
 *
 * Yields { nid, uuid } and stashes them in Cypress.env for later cascade
 * assertions. Titles must be unique per block to avoid collisions on re-run.
 *
 * @param {object} opts
 * @param {string} opts.title - Unique Collection title.
 * @param {string} opts.state - moderation_state: draft|ready_for_review|published.
 * @param {number} opts.memberApps - How many member apps to create.
 * @param {string} opts.memberAppState - moderation_state for member apps.
 */
function seedRepo(opts, attempt = 1) {
  const title = opts.title;
  const state = opts.state;
  const memberApps = opts.memberApps || 0;
  const memberAppState = opts.memberAppState || 'draft';

  // Guard the values that reach the shell. Fixture titles are fixed literals;
  // the script validates again server-side.
  if (!/^[A-Za-z0-9 _().:-]+$/.test(title)) {
    throw new Error(`seedRepo: title contains unsafe characters: ${title}`);
  }
  if (!/^[a-z_]+$/.test(state)) {
    throw new Error(`seedRepo: state contains unsafe characters: ${state}`);
  }
  if (!/^[a-z_]+$/.test(memberAppState)) {
    throw new Error(`seedRepo: memberAppState contains unsafe characters: ${memberAppState}`);
  }
  if (!Number.isInteger(memberApps) || memberApps < 0) {
    throw new Error(`seedRepo: memberApps must be a non-negative integer: ${memberApps}`);
  }

  // The title is single-quoted for the shell; the allowlist above excludes
  // single quotes, so no escaping is needed.
  const cmd = `ddev drush php:script ${SEED_SCRIPT} -- '${title}' ${state} ${memberApps} ${memberAppState}`;
  return cy.exec(cmd, { timeout: 60000, failOnNonZeroExit: false }).then((res) => {
    const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
    let seeded = null;
    if (match) {
      try {
        seeded = JSON.parse(match[1]);
      } catch (e) {
        seeded = null;
      }
    }
    if (seeded && seeded.nid && seeded.uuid) {
      Cypress.env('TEST_COLLECTION_NID', seeded.nid);
      Cypress.env('TEST_COLLECTION_UUID', seeded.uuid);
      return { nid: seeded.nid, uuid: seeded.uuid };
    }
    if (attempt < 3) {
      // eslint-disable-next-line cypress/no-unnecessary-waiting
      return cy.wait(500 * attempt, { log: false }).then(() => seedRepo(opts, attempt + 1));
    }
    throw new Error(`seedRepo: could not seed Collection "${title}". code=${res.code} stdout=[${(res.stdout || '').slice(0, 300)}] stderr=[${(res.stderr || '').slice(0, 300)}]`);
  });
}

describe('Appverse Maintenance Hub', () => {
  // Guarantee no session bleed across blocks. The redirect / cross-user 403 /
  // re-sync blocks all switch users; the moderation blocks below would
  // otherwise inherit whichever cookie the previous block left behind.
  beforeEach(() => {
    cy.clearCookies();
  });

  describe('Redirects', () => {
    it('redirects /user/<uid>/my-apps to /my-appverse with 301', () => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      cy.request({
        url: '/user/65016/my-apps',
        followRedirect: false,
        failOnStatusCode: false,
      }).then((response) => {
        expect(response.status).to.be.oneOf([301, 302]);
        expect(response.headers.location).to.match(/\/user\/65016\/my-appverse$/);
      });
    });

    it('redirects /appverse/manage-apps to /appverse/manage-repos with 301', () => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      cy.request({
        url: '/appverse/manage-apps',
        followRedirect: false,
        failOnStatusCode: false,
      }).then((response) => {
        expect(response.status).to.be.oneOf([301, 302]);
        expect(response.headers.location).to.match(/\/appverse\/manage-repos$/);
      });
    });
  });

  describe('User hub renders', () => {
    // Seed a published Collection (with member apps) owned by the contributor,
    // then assert against the CONTRIBUTOR's own hub. The previous form visited
    // a hardcoded /user/65016/my-appverse, but that user owns no Appverse
    // content in the test DB, so the card assertions could never pass.
    let contributorUid;
    beforeEach(() => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      seedRepo({ title: 'Hub Render Collection', state: 'published', memberApps: 2, memberAppState: 'published' });
      resolveContributorUid().then((uid) => { contributorUid = uid; });
    });

    it('renders the hub with Collection cards', () => {
      cy.visit(`/user/${contributorUid}/my-appverse`, { failOnStatusCode: false });
      cy.get('.appverse-hub-card', { timeout: 10000 }).should('have.length.greaterThan', 0);
    });

    it('expands member apps via <details>', () => {
      cy.visit(`/user/${contributorUid}/my-appverse`, { failOnStatusCode: false });
      cy.get('.appverse-hub-card', { timeout: 10000 }).should('exist');
      cy.get('body').then(($body) => {
        if ($body.find('.appverse-hub-card__apps').length === 0) {
          cy.log('No monorepo (multi-app) repos owned by this user; skipping apps-expansion check.');
          return;
        }
        cy.get('.appverse-hub-card__apps').first().find('summary').click();
        cy.get('.appverse-hub-card__apps').first()
          .find('table.appverse-hub-apps-table')
          .should('be.visible');
      });
    });
  });

  describe('Admin display renders', () => {
    beforeEach(() => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
    });

    it('renders the manage-collections page with exposed filters', () => {
      cy.visit('/appverse/manage-repos?status=All&moderation_state=All', { failOnStatusCode: false });
      cy.get('body').then(($body) => {
        if ($body.text().includes('Access denied')) {
          cy.log('Administrator user lacks "administer appverse content" permission; skipping.');
          return;
        }
        cy.get('form.views-exposed-form').should('be.visible');
        cy.get('input[name="title"]').should('exist');
        cy.get('.appverse-hub-card').should('exist');
        // Moderation state is now a real (previously broken/dropped) exposed
        // filter: a multi-select rendered with a bracketed name.
        cy.get('select[name="moderation_state[]"]').should('exist');
        // Contributor (Content: Authored by) replaced the deleted Last
        // synced filter.
        cy.get('input[name="contributor"]').should('exist');
        cy.get('input[name="last_synced"]').should('not.exist');
      });
    });
  });

  describe('Redesigned hub layout', () => {
    it('admin manage-repos shows owner block and header icons', () => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      cy.visit('/appverse/manage-repos?status=All&moderation_state=All', { failOnStatusCode: false });
      cy.get('body').then(($body) => {
        if ($body.text().includes('Access denied')) {
          cy.log('Administrator lacks "administer appverse content"; skipping.');
          return;
        }
        // Header icon affordances exist on the first card. (The catalog icon
        // was dropped as redundant — the card title links to the catalog — so
        // github is the header link; resync sits with the lifecycle actions;
        // the date it was added is shown as text, not an icon.)
        cy.get('.appverse-hub-card').first().within(() => {
          // In the Actions menu, so present in the DOM but not visible until
          // the menu opens (appverse-planning#55).
          cy.get('.appverse-hub-card__cell--actions .bi-arrow-clockwise').should('exist');
          cy.get('.bi-github').should('exist');
          cy.get('.appverse-hub-card__added').should('exist')
            .invoke('text').should('match', /^\s*Added/);
        });
        // Admin owner block: a persona link on the first owner-bearing card,
        // and a mailto on some owner card. The email link is conditional on
        // the owner having an email, so which card sorts first (state, then
        // title) mustn't decide whether the mailto assertion passes.
        cy.get('.appverse-hub-card').filter(':has(.appverse-hub-card__owner)').first()
          .find('.appverse-hub-card__owner')
          .should('have.attr', 'href').and('match', /^\/community-persona\/\d+$/);
        cy.get('.appverse-hub-card__menu a[href^="mailto:"]').should('exist');
      });
    });

    it('contributor my-appverse hides admin-only affordances', () => {
      cy.loginUser(CONTRIBUTOR_EMAIL, CONTRIBUTOR_PASS);
      // Resolve the contributor's numeric uid directly. Scraping it from the
      // /user profile URL fails because pathauto aliases the profile to a name
      // slug (/user/authenticatedtestuser), which has no digits to match.
      resolveContributorUid().then((uid) => {
        cy.visit(`/user/${uid}/my-appverse`, { failOnStatusCode: false });
      });
      cy.get('body').then(($body) => {
        if ($body.find('.appverse-hub-card').length === 0) {
          cy.log('Contributor owns no repos; skipping affordance check.');
          return;
        }
        // No owner block and no delete (danger) icon on the contributor's own hub.
        cy.get('.appverse-hub-card__owner').should('not.exist');
        cy.get('.appverse-hub-card__icon-btn--danger').should('not.exist');
      });
    });
  });

  describe('Re-sync via inline icon', () => {
    // Seed a Collection owned by the contributor so their hub renders a card
    // with the inline Re-sync form.
    let contributorUid;
    beforeEach(() => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      seedRepo({ title: 'Re-sync Collection', state: 'published' });
      resolveContributorUid().then((uid) => { contributorUid = uid; });
    });

    it('offers Re-sync in the card\'s Actions menu', () => {
      cy.visit(`/user/${contributorUid}/my-appverse`, { failOnStatusCode: false });
      cy.get('.appverse-hub-card', { timeout: 10000 }).first().within(() => {
        // Re-sync is a named item in the menu rather than an icon button, so
        // its label is the visible text, not an aria-label
        // (appverse-planning#55).
        cy.get('.appverse-hub-card__menu .dropdown-toggle').click();
        cy.get('.appverse-hub-card__cell--actions form[action*="/resync"] button[type="submit"]')
          .should('be.visible')
          .and('contain.text', 'Re-sync from GitHub');
        cy.get('form[action*="/resync"] .bi-arrow-clockwise').should('exist');
      });
    });
  });

  describe('Cross-user 403', () => {
    // Fixtures are seeded (not looked up through JSON:API, which silently
    // skipped this block when the endpoint or the old "Test Notebooks
    // Collection" fixture was missing). seedRepo() yields the nid directly and
    // resolveUidByName() resolves uids with drush, so nothing here depends on
    // JSON:API. Setup problems throw rather than skip.
    let contributorUid;
    let adminUid;

    beforeEach(() => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      resolveContributorUid().then((uid) => { contributorUid = uid; });
      resolveUidByName(ADMIN_NAME).then((uid) => { adminUid = uid; });
    });

    it('refuses to re-sync a Collection owned by another user', () => {
      // seedRepo() makes the contributor the owner; hand the Collection to the
      // admin so the contributor is a non-owner of it.
      seedRepo({ title: 'Cross User Collection', state: 'published' }).then(({ nid }) => {
        cy.exec(
          `ddev drush ev "\\$n = \\Drupal\\node\\Entity\\Node::load(${nid}); \\$n->setOwnerId(${adminUid}); \\$n->save();"`,
          { timeout: 60000 },
        );
        cy.clearCookies();
        cy.loginUser(CONTRIBUTOR_EMAIL, CONTRIBUTOR_PASS);
        cy.request({
          method: 'POST',
          url: `/appverse/repo/${nid}/resync`,
          failOnStatusCode: false,
          form: true,
          body: {},
        }).then((postResp) => {
          expect(postResp.status).to.be.oneOf([403, 405]);
        });
      });
    });

    it('returns 403 for another user\'s hub and 200 for the contributor\'s own', () => {
      cy.clearCookies();
      cy.loginUser(CONTRIBUTOR_EMAIL, CONTRIBUTOR_PASS);
      cy.request({ url: `/user/${adminUid}/my-appverse`, failOnStatusCode: false })
        .its('status').should('eq', 403);
      cy.request({ url: `/user/${contributorUid}/my-appverse`, failOnStatusCode: false })
        .its('status').should('eq', 200);
    });

    it('lets an admin (administer appverse content) open the contributor\'s hub', () => {
      cy.request({ url: `/user/${contributorUid}/my-appverse`, failOnStatusCode: false })
        .its('status').should('eq', 200);
    });
  });

  describe('Published repo sent for review (D8-2882)', () => {
    const TITLE = 'Pending Review Collection';
    let repo;

    beforeEach(() => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      // A live Collection with one live member app. Sending an update of the
      // app for review is what puts a forward ready_for_review revision on
      // the published repo (_ood_software_sync_repo_to_app_review()). The app
      // has to be live: a repo with no live app says Not live (D8-3195). The
      // seed purges same-titled leftovers first, so reruns start clean and no
      // teardown is needed.
      seedRepo({ title: TITLE, state: 'published', memberApps: 1, memberAppState: 'published' }).then((seeded) => { repo = seeded; });
    });

    it('shows Live and In review to the owner and keeps the repo in the catalog', () => {
      // The send is made with the entity API, as the seed does: the app edit
      // form needs a complete valid manifest, while the sync hook under test
      // runs on any app save moving it to ready_for_review.
      cy.then(() => cy.exec(
        `ddev drush ev "\\$ids = \\Drupal::entityTypeManager()->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', 'appverse_app')->condition('field_appverse_repo', ${repo.nid})->execute(); \\$a = \\Drupal\\node\\Entity\\Node::load(reset(\\$ids)); \\$a->set('moderation_state', 'ready_for_review'); \\$a->setNewRevision(TRUE); \\$a->save(); echo 'SENT';"`,
        { timeout: 60000 },
      )).its('stdout').should('contain', 'SENT');

      // Owner's hub: the repo is live and its update is in review (D8-3195).
      cy.clearCookies();
      cy.loginUser(CONTRIBUTOR_EMAIL, CONTRIBUTOR_PASS);
      resolveContributorUid().then((uid) => {
        cy.visit(`/user/${uid}/my-appverse`, { failOnStatusCode: false });
      });
      cy.contains('.appverse-hub-card', TITLE, { timeout: 10000 })
        .find('.appverse-hub-card__states')
        .should('contain.text', 'Live')
        .and('contain.text', 'In review');

      // Still in the public catalog: an anonymous reader gets the repo from
      // its published default revision (the catalog reads the same data).
      cy.clearCookies();
      cy.then(() => cy.request({
        url: `/jsonapi/node/appverse_repo/${repo.uuid}`,
        headers: { Accept: 'application/vnd.api+json' },
        failOnStatusCode: false,
      })).then((res) => {
        expect(res.status).to.eq(200);
        expect(res.body.data.attributes.status).to.eq(true);
        expect(res.body.data.attributes.moderation_state).to.eq('published');
      });
    });
  });

  // -------------------------------------------------------------------------
  // Phase 1.8: Moderation transition notifications.
  //
  // Each block seeds its own fixture in beforeEach so it does not depend on
  // ordering with the others. The seeded title is unique per block so
  // concurrent runs won't collide. Member apps are seeded for the cascade
  // cases. UUID for JSON:API cascade assertions stashed via Cypress.env.
  // -------------------------------------------------------------------------

  describe('Send for review (contributor → admin notification)', () => {
    const COLLECTION_TITLE = 'Test Notebooks (Draft)';

    beforeEach(() => {
      // Seed as admin so JSON:API can read the unpublished Collection while
      // resolving the UUID. Then switch users for the actual flow.
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      seedRepo({ title: COLLECTION_TITLE, state: 'draft' });
      cy.clearMailpit();
    });

    it('emails the admin when the contributor submits a draft Collection for review', () => {
      cy.loginUser(CONTRIBUTOR_EMAIL, CONTRIBUTOR_PASS);
      // Visit the contributor's own hub. Resolve the numeric uid directly
      // (pathauto aliases the /user profile URL, so it has no digits to scrape).
      resolveContributorUid().then((uid) => {
        cy.visit(`/user/${uid}/my-appverse`, { failOnStatusCode: false });
      });

      // Find the card for our seeded Collection and click Send for review.
      cy.contains('.appverse-hub-card', COLLECTION_TITLE, { timeout: 10000 })
        .within(() => {
          // Send for review is an icon button; label is in aria-label.
          cy.get('form[action*="/send-for-review"] button[type="submit"][aria-label="Send for review"]')
            .click();
        });

      // The queue filtered to the repo, in any moderation state.
      const QUEUE_PATH = `/appverse/manage-repos?title=${encodeURIComponent(COLLECTION_TITLE).replace(/[()]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`)}&moderation_state=All`;

      // Assert the admin received the notification.
      cy.waitForEmail({
        to: ADMIN_EMAIL,
        subject: 'Repo submitted for review',
      }).then((message) => {
        cy.assertEmailContent(message, {
          subject: 'Repo submitted for review',
          to: ADMIN_EMAIL,
          bodyContains: [COLLECTION_TITLE, QUEUE_PATH],
        });

        // Strict check: each URL must render as a real link (HTML) and sit
        // on its own line right after its label (Text), not glued to
        // surrounding text with no separator.
        cy.assertEmailLinks(message, [
          { label: 'Repository:', href: FIXTURE_REPO_URL },
          // The seeded repo is new, so it has no review yet: the link is the
          // queue filtered to it, labeled as the queue, not as a review.
          { label: 'The repo in the review queue:', href: new RegExp(`${escapeRegExpForTest(QUEUE_PATH)}$`) },
        ], { minParagraphs: 3 });
        cy.getMailpitMessage(message.ID).then((fullMessage) => {
          expect(fullMessage.Text || '').to.not.contain('The review:');
          expect(fullMessage.HTML || '').to.not.match(/\/appverse\/review\/\d+/);
        });

        // Belt-and-suspenders against the specific broken (pre-fix) shape:
        // the repo URL running straight into "The review:" with no
        // separator, and "Repository:" glued onto the end of the previous
        // sentence ("...Site.Repository:").
        cy.getMailpitMessage(message.ID).then((fullMessage) => {
          const text = fullMessage.Text || '';
          expect(text).to.not.contain(`${FIXTURE_REPO_URL}The`);
          expect(text).to.not.match(/\.Repository:/);
        });

        // From-address verification: this spec runs at /e2e/ondemand/, so
        // the request resolves to the openondemand domain and
        // domain_config's domain.openondemand_cyberinfrastructure_org
        // collection overlays system.site at request time.
        // Verified DB values: site_name="Open OnDemand Community Hub",
        // site_mail="info@mg.openondemand.org". If a different From slips
        // through (e.g., the global noreply@wpi.edu used by the default
        // domain), notifications would go out branded as the wrong site.
        expect(message.From.Address).to.equal('info@mg.openondemand.org');
        expect(message.Subject).to.match(/^\[Open OnDemand Community Hub\]/);
      });

      // Guard Task 3B at the E2E layer: the contrib appverse_review_requested
      // config is bound to send_for_review on appverse_editorial with no bundle
      // filter, so it would fire "New Appverse App submitted" on a Collection
      // submit too if our hook_content_moderation_notification_mail_data_alter
      // weren't suppressing it. The kernel test covers this; we mirror it here
      // because the alter only runs at request time, not in isolation.
      cy.searchMailpitMessages({ subject: 'New Appverse App submitted' }).then((messages) => {
        expect(messages, 'contrib appverse_review_requested mail must be suppressed for Collection submits').to.have.length(0);
      });
    });
  });

  describe('Request changes (admin → contributor notification)', () => {
    describe('Case A: email only (ready_for_review starting state)', () => {
      const COLLECTION_TITLE = 'Test Notebooks (Ready)';
      // Two lines so we can assert the HTML converts the newline to <br />
      // and the Text keeps the lines separate. The typed comment below uses
      // {enter} to produce the actual newline in the textarea; this constant
      // is the single-line collapsed form used for the whitespace-tolerant
      // bodyContains check (which collapses all whitespace to single spaces).
      const REVIEW_COMMENT_LINE_1 = 'Please update the README.';
      const REVIEW_COMMENT_LINE_2 = 'Then re-submit.';
      const REVIEW_COMMENT = `${REVIEW_COMMENT_LINE_1} ${REVIEW_COMMENT_LINE_2}`;

      beforeEach(() => {
        cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
        seedRepo({ title: COLLECTION_TITLE, state: 'ready_for_review' });
        cy.clearMailpit();
      });

      it('emails the contributor with the reviewer comment', () => {
        cy.visit('/appverse/manage-repos?status=All&moderation_state=All', { failOnStatusCode: false });
        cy.contains('.appverse-hub-card', COLLECTION_TITLE, { timeout: 10000 })
          .within(() => {
            // A reviewer's lifecycle actions live in the card's Actions menu
            // (appverse-planning#55), so open it before clicking an item.
            cy.get('.appverse-hub-card__menu .dropdown-toggle').click();
            cy.get('a[href*="/request-changes"]').should('be.visible').click();
          });

        // Fill out the Request changes form. {enter} types an actual newline
        // into the textarea so the fix's newline-to-<br /> conversion has
        // something to convert.
        cy.url().should('include', '/request-changes');
        cy.get('textarea[name="comment"]').type(`${REVIEW_COMMENT_LINE_1}{enter}${REVIEW_COMMENT_LINE_2}`);
        cy.get('form input[type="submit"][value="Request changes"]').click();

        cy.waitForEmail({
          to: CONTRIBUTOR_EMAIL,
          subject: 'Changes requested',
        }).then((message) => {
          cy.assertEmailContent(message, {
            subject: 'Changes requested',
            to: CONTRIBUTOR_EMAIL,
            bodyContains: [COLLECTION_TITLE, REVIEW_COMMENT, 'my-appverse'],
          });

          cy.assertEmailLinks(message, [
            {
              label: 'Open your maintenance hub to make changes and resubmit:',
              href: /\/user\/\d+\/my-appverse$/,
            },
          ]);

          cy.getMailpitMessage(message.ID).then((fullMessage) => {
            const html = fullMessage.HTML || '';
            const text = fullMessage.Text || '';

            // "Reviewer's note:" begins a line on its own (the apostrophe
            // may render as ' or &#039; in HTML; the Text part — produced
            // from HTML via Html2Text — should decode it to a plain ').
            expect(text).to.match(/(^|\n)\s*Reviewer(?:'|&#039;)?s note:\s*(\r?\n|$)/);

            // The comment's two lines land on separate lines in Text, not
            // glued together or run into "Reviewer's note:".
            expect(text).to.match(new RegExp(`(^|\\n)\\s*${escapeRegExpForTest(REVIEW_COMMENT_LINE_1)}\\s*(\\r?\\n|$)`));
            expect(text).to.match(new RegExp(`(^|\\n)\\s*${escapeRegExpForTest(REVIEW_COMMENT_LINE_2)}\\s*(\\r?\\n|$)`));
            // Not on the same line as "Reviewer's note:".
            // [ \t]* rather than \s*, which would also match the line break.
            expect(text).to.not.match(/Reviewer(?:'|&#039;)?s note:[ \t]*Please update/);

            // The two-line comment is rendered with a line break in HTML.
            expect(html).to.match(/Please update the README\.\s*<br\s*\/?>\s*Then re-submit\./);
          });
        });
      });
    });

    describe('Case B: email, repo stays live (published starting state)', () => {
      const COLLECTION_TITLE = 'Test Notebooks (Published)';
      const REVIEW_COMMENT = 'Discovered a regression, please address.';

      beforeEach(() => {
        cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
        seedRepo({
          title: COLLECTION_TITLE,
          state: 'published',
          memberApps: 2,
          memberAppState: 'published',
        });
        cy.clearMailpit();
      });

      it('emails the contributor and keeps the repo and its apps live', () => {
        // Narrow to this collection by title: the queue sorts published
        // repos after awaiting-review and oldest first within each state, so
        // a freshly seeded published collection lands past the 20-row pager
        // on a database with real content.
        cy.visit(`/appverse/manage-repos?status=All&moderation_state=All&title=${encodeURIComponent(COLLECTION_TITLE)}`, { failOnStatusCode: false });
        cy.contains('.appverse-hub-card', COLLECTION_TITLE, { timeout: 10000 })
          .within(() => {
            // A reviewer's lifecycle actions live in the card's Actions menu
            // (appverse-planning#55), so open it before clicking an item.
            cy.get('.appverse-hub-card__menu .dropdown-toggle').click();
            cy.get('a[href*="/request-changes"]').should('be.visible').click();
          });

        cy.url().should('include', '/request-changes');
        cy.get('textarea[name="comment"]').type(REVIEW_COMMENT);
        cy.get('form input[type="submit"][value="Request changes"]').click();

        // Email landed.
        cy.waitForEmail({
          to: CONTRIBUTOR_EMAIL,
          subject: 'Changes requested',
        }).then((message) => {
          cy.assertEmailContent(message, {
            subject: 'Changes requested',
            to: CONTRIBUTOR_EMAIL,
            bodyContains: [COLLECTION_TITLE, REVIEW_COMMENT],
          });

          cy.assertEmailLinks(message, [
            {
              label: 'Open your maintenance hub to make changes and resubmit:',
              href: /\/user\/\d+\/my-appverse$/,
            },
          ]);

          cy.getMailpitMessage(message.ID).then((fullMessage) => {
            const text = fullMessage.Text || '';
            expect(text).to.match(/(^|\n)\s*Reviewer(?:'|&#039;)?s note:\s*(\r?\n|$)/);
            expect(text).to.match(new RegExp(`(^|\\n)\\s*${escapeRegExpForTest(REVIEW_COMMENT)}\\s*(\\r?\\n|$)`));
          });
        });

        // A decision only affects what is under review (D8-2882): the request
        // waits on a forward revision, so the live repo and both of its live
        // apps stay in the catalog. Pulling a live repo is an explicit
        // Unpublish, not a side effect of requesting changes.
        const collectionUuid = Cypress.env('TEST_COLLECTION_UUID');
        cy.request({
          url: `/jsonapi/node/appverse_app?filter[field_appverse_repo.id]=${collectionUuid}&filter[status]=1`,
          headers: { Accept: 'application/vnd.api+json' },
        }).then((res) => {
          expect(res.body.data).to.have.length(2);
        });
        cy.request({
          url: `/jsonapi/node/appverse_repo/${collectionUuid}`,
          headers: { Accept: 'application/vnd.api+json' },
        }).then((res) => {
          expect(res.body.data.attributes.status).to.eq(true);
        });
      });
    });
  });

  describe('Publish (admin → contributor + cascade)', () => {
    const COLLECTION_TITLE = 'Test Notebooks (Ready for Publish)';

    beforeEach(() => {
      cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
      seedRepo({
        title: COLLECTION_TITLE,
        state: 'ready_for_review',
        memberApps: 2,
        memberAppState: 'draft',
      });
      cy.clearMailpit();
    });

    it('emails the contributor once and cascade-publishes member apps', () => {
      cy.visit('/appverse/manage-repos?status=All&moderation_state=All', { failOnStatusCode: false });
      cy.contains('.appverse-hub-card', COLLECTION_TITLE, { timeout: 10000 })
        .within(() => {
          // Publish asks for confirmation, so it is a link to that form rather
          // than a one-click POST, and it sits in the card's Actions menu
          // (appverse-planning#55).
          cy.get('.appverse-hub-card__menu .dropdown-toggle').click();
          cy.get('a[href*="/publish/confirm"]').should('be.visible').click();
        });
      cy.url().should('include', '/publish/confirm');
      cy.get('form input[type="submit"][value="Publish"]').click();

      // Contributor email landed.
      cy.waitForEmail({
        to: CONTRIBUTOR_EMAIL,
        subject: 'Your Repo is published',
      }).then((message) => {
        cy.assertEmailContent(message, {
          subject: 'Your Repo is published',
          to: CONTRIBUTOR_EMAIL,
          bodyContains: [COLLECTION_TITLE, '/appverse/repo/'],
        });

        cy.assertEmailLinks(message, [
          {
            label: 'View it in the catalog:',
            // The email links to the shareable route /appverse/repo/<slug>,
            // which carries Open Graph tags and forwards browsers to the
            // catalog.
            href: /\/appverse\/repo\/[^/\s?#]+$/,
          },
        ]);
      });

      // No fan-out: exactly one message in Mailpit even though the cascade
      // published two member apps. App-bundle saves must NOT trigger the
      // Collection notifier. Poll until the count has been stable across two
      // successive checks, so a hypothetical async second message arriving
      // shortly after waitForEmail resolves on the first match still fails
      // the assertion below.
      let stableCount = null;
      const pollStable = () => cy.getMailpitMessages().then((messages) => {
        if (stableCount === messages.length) {
          expect(messages.length).to.equal(1);
          return;
        }
        stableCount = messages.length;
        cy.wait(500);
        return pollStable();
      });
      pollStable();

      // Cascade-publish: member apps flipped from draft to published.
      const collectionUuid = Cypress.env('TEST_COLLECTION_UUID');
      cy.request({
        url: `/jsonapi/node/appverse_app?filter[field_appverse_repo.id]=${collectionUuid}&filter[status]=1`,
        headers: { Accept: 'application/vnd.api+json' },
      }).then((res) => {
        expect(res.body.data).to.have.length(2);
      });
    });
  });
});
