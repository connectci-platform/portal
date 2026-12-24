/**
 * Appverse review page: who is editing a review (D8-3094).
 *
 * Opening the reviewer's page claims the review. Another reviewer gets a
 * read-only page that names the holder, and a PM can take the claim over. A
 * save from a page that is not the holder's, or that the review has moved on
 * from, is refused. The page pings a CSRF-protected heartbeat endpoint.
 *
 * Fixtures: reviews come from fixtures/scripts/appverse-seed.php; two PM
 * users (role appverse_pm, which has "administer appverse content") are
 * created with drush. A claim is expired by moving its `seen` back with SQL
 * (a claim lapses after 1800s). Teardown deletes the nodes, their claim rows
 * and the users.
 *
 * Two users take turns in one browser: cy.session keeps one cookie jar per
 * user, so a page loaded as a user can still be posted from later (cy.request
 * with the captured form fields) after another user has acted.
 */

const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';
const PASSWORD = 'Review-Claim-Test-2026';
const USER_A = 'appverse_claim_a';
const USER_B = 'appverse_claim_b';
const USERS = { [USER_A]: PASSWORD, [USER_B]: PASSWORD };

const CHANGED = 'This review changed in another window. Reload the page to see the latest version.';

function seedReview(title) {
  const cmd = `ddev drush php:script ${SEED_SCRIPT} -- '${title}' ready_for_review 0 draft review < /dev/null`;
  return cy.exec(cmd, { timeout: 90000 }).then((res) => {
    const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
    expect(match, `seed output: ${res.stdout} ${res.stderr}`).to.not.equal(null);
    const seeded = JSON.parse(match[1]);
    return { nid: seeded.nid, reviewNid: seeded.review_nid };
  });
}

function loginAs(name) {
  cy.session(name, () => {
    cy.loginUser(name, USERS[name]);
    cy.url().should('not.include', '/user/login');
  });
}

// Moves a claim's last activity back so it has lapsed (the timeout is 1800s).
function expireClaim(nid) {
  return cy.exec(`ddev drush sqlq "UPDATE ood_software_review_claim SET seen = seen - 2000 WHERE nid = ${nid}"`, { timeout: 60000 });
}

function storedResponse(nid) {
  const php = `echo 'RESP:' . base64_encode((string) \\Drupal::entityTypeManager()->getStorage('node')->loadUnchanged(${nid})->get('field_arv_contributor_response')->value);`;
  return cy.exec(`ddev drush ev "${php}"`, { timeout: 60000 }).then((res) => {
    const m = res.stdout.match(/RESP:(\S*)/);
    return m ? atob(m[1]) : null;
  });
}

// The page's form fields as the browser would post them (disabled inputs and
// buttons left out), to post again later from a page that has gone stale.
function captureFields() {
  return cy.get('input[name="arv_revision"]').then(($el) => {
    const form = $el.closest('form')[0];
    const fields = {};
    new FormData(form).forEach((value, key) => {
      if (typeof value === 'string') {
        fields[key] = value;
      }
    });
    return fields;
  });
}

function postSave(nid, fields) {
  return cy.request({
    method: 'POST',
    url: `/appverse/review/${nid}`,
    form: true,
    body: { ...fields, op: 'Save draft' },
    failOnStatusCode: false,
  });
}

function typeResponse(text) {
  cy.get('textarea[name="response"]').scrollIntoView().clear().type(text);
}

function cleanUp(nids) {
  if (nids.length) {
    cy.exec(`ddev drush sqlq "DELETE FROM ood_software_review_claim WHERE nid IN (${nids.join(',')})"`, { failOnNonZeroExit: false, timeout: 60000 });
    cy.exec(
      `ddev drush ev "\\Drupal::entityTypeManager()->getStorage('node')->delete(\\Drupal::entityTypeManager()->getStorage('node')->loadMultiple([${nids.join(',')}]));"`,
      { failOnNonZeroExit: false, timeout: 60000 },
    );
  }
}

describe('Appverse review: one editor at a time', () => {
  const seeds = [];

  // A fresh review for each case, so a claim never carries over.
  function fresh(title) {
    return seedReview(`${title} ${Date.now()}`).then((s) => {
      seeds.push(s);
      return s.reviewNid;
    });
  }

  before(() => {
    Object.keys(USERS).forEach((name) => {
      cy.exec(`ddev drush user:cancel --delete-content -y ${name}`, { failOnNonZeroExit: false, timeout: 60000 });
      cy.exec(`ddev drush user:create ${name} --mail="${name}@example.com" --password='${PASSWORD}'`, { timeout: 60000 });
      cy.exec(`ddev drush user:role:add appverse_pm ${name}`, { timeout: 60000 });
    });
  });

  after(() => {
    cleanUp(seeds.flatMap((s) => [s.nid, s.reviewNid]));
    Object.keys(USERS).forEach((name) => {
      cy.exec(`ddev drush user:cancel --delete-content -y ${name}`, { failOnNonZeroExit: false, timeout: 60000 });
    });
  });

  it('gives the second reviewer a read-only page that names the holder', () => {
    fresh('Claim Readonly').then((nid) => {
      loginAs(USER_A);
      // The page gives up its claim with a beacon when it is left. Switching
      // user leaves it, so the beacon is turned off here: A still holds the
      // review, as a reviewer with the page open in another window would.
      cy.visit(`/appverse/review/${nid}`, {
        onBeforeLoad(win) {
          win.navigator.sendBeacon = () => true;
        },
      });
      cy.get('input[value="Save draft"]').should('be.visible');
      cy.get('.arv-claim').should('not.exist');
      cy.get('textarea[name="response"]').should('not.be.disabled');

      loginAs(USER_B);
      cy.visit(`/appverse/review/${nid}`);
      cy.get('.arv-claim').should('have.attr', 'role', 'status')
        .and('contain.text', `${USER_A} is editing this review (since`)
        .and('contain.text', 'It is read-only for you until they finish or step away for 30 minutes.');
      cy.get('input[value="Save draft"]').should('not.exist');
      // Read-only: the response is plain text (no textarea) and no input is
      // left enabled.
      cy.get('textarea[name="response"]').should('not.exist');
      cy.get('#arv-review-form textarea, #arv-review-form select').each(($el) => {
        expect($el.prop('disabled'), `${$el.attr('name')} disabled`).to.eq(true);
      });
      cy.get('a.arv-claim-takeover').should('be.visible').and('contain.text', 'Take over editing');
    });
  });

  it('lets the next reviewer edit once the holder has left', () => {
    fresh('Claim Release').then((nid) => {
      const text = `Response from A ${Date.now()}`;
      loginAs(USER_A);
      cy.visit(`/appverse/review/${nid}`);
      typeResponse(text);
      cy.get('input[value="Save draft"]').click();
      cy.get('textarea[name="response"]').should('have.value', text);
      storedResponse(nid).should('eq', text);

      // Leave the page. The release beacon is sent on pagehide; headless
      // Chrome does not reliably deliver it before the next request, so the
      // claim is also lapsed here, as it would after 30 minutes away.
      cy.visit('/user');
      expireClaim(nid);

      loginAs(USER_B);
      cy.visit(`/appverse/review/${nid}`);
      cy.get('.arv-claim').should('not.exist');
      cy.get('input[value="Save draft"]').should('be.visible');
      cy.get('textarea[name="response"]').should('not.be.disabled').and('have.value', text);
    });
  });

  it('takes over editing and refuses the previous holder\'s save', () => {
    fresh('Claim Takeover').then((nid) => {
      const textA = `Response from A ${Date.now()}`;
      const textB = `Response from B ${Date.now()}`;
      let aFields;

      loginAs(USER_A);
      // As in the first case: the page gives up its claim with a beacon when
      // it is left, and switching user leaves it. Whether the beacon arrives
      // before B's page loads is a race, so it is turned off and A still
      // holds the review.
      cy.visit(`/appverse/review/${nid}`, {
        onBeforeLoad(win) {
          win.navigator.sendBeacon = () => true;
        },
      });
      captureFields().then((f) => { aFields = f; });

      loginAs(USER_B);
      cy.visit(`/appverse/review/${nid}`);
      cy.get('.arv-claim').should('contain.text', USER_A);
      cy.get('a.arv-claim-takeover').click();
      cy.url().should('include', `/appverse/review/${nid}/take-over`);
      cy.contains('input[type="submit"], button', 'Take over editing').should('exist');
      cy.get('input[value="Take over editing"], button:contains("Take over editing")').first().click();

      cy.url().should('match', new RegExp(`/appverse/review/${nid}$`));
      cy.get('.arv-claim').should('not.exist');
      cy.get('input[value="Save draft"]').should('be.visible');
      typeResponse(textB);
      cy.get('input[value="Save draft"]').click();
      cy.get('textarea[name="response"]').should('have.value', textB);

      // A's page, loaded before the takeover, is posted from now. The save is
      // refused, A is told who took over and that nothing was saved, and the
      // page comes back read-only, naming B.
      loginAs(USER_A);
      cy.then(() => postSave(nid, { ...aFields, response: textA })).then((res) => {
        expect(res.body).to.contain(`${USER_B} took over editing this review at`);
        expect(res.body).to.contain('Your changes were not saved.');
        expect(res.body).to.contain(`${USER_B} is editing this review (since`);
        expect(res.body).to.contain('arv-claim-takeover');
        expect(res.body).to.not.contain(textA);
      });
      storedResponse(nid).should('eq', textB);

      loginAs(USER_B);
      cy.visit(`/appverse/review/${nid}`);
      cy.get('textarea[name="response"]').should('have.value', textB);
    });
  });

  it('refuses a save from a page the review has moved on from', () => {
    // Two editable pages of one version cannot exist, since only the holder's
    // page is editable. So B's page is kept as captured form fields, B's claim
    // lapses, A opens the review and saves, A's claim lapses, and B posts the
    // old fields. The claim check would pass for B then; only the page
    // version check refuses the save.
    fresh('Claim Stale').then((nid) => {
      const textA = `Response from A ${Date.now()}`;
      const textB = `Response from B ${Date.now()}`;
      let bFields;

      loginAs(USER_B);
      cy.visit(`/appverse/review/${nid}`);
      cy.get('input[value="Save draft"]').should('be.visible');
      captureFields().then((f) => { bFields = f; });
      expireClaim(nid);

      loginAs(USER_A);
      cy.visit(`/appverse/review/${nid}`);
      cy.get('.arv-claim').should('not.exist');
      typeResponse(textA);
      cy.get('input[value="Save draft"]').click();
      cy.get('textarea[name="response"]').should('have.value', textA);
      expireClaim(nid);

      loginAs(USER_B);
      cy.then(() => postSave(nid, { ...bFields, response: textB })).then((res) => {
        expect(res.body).to.contain(CHANGED);
      });
      storedResponse(nid).should('eq', textA);

      // Reloaded, B sees A's text.
      cy.visit(`/appverse/review/${nid}`);
      cy.get('textarea[name="response"]').should('have.value', textA);
    });
  });

  it('protects the heartbeat with a CSRF token and POST only', () => {
    fresh('Claim Heartbeat').then((nid) => {
      loginAs(USER_A);
      cy.visit(`/appverse/review/${nid}`);
      cy.window().then((win) => {
        const cfg = win.drupalSettings.oodReviewClaim;
        expect(cfg, 'oodReviewClaim settings').to.be.an('object');
        expect(cfg.heartbeatUrl).to.contain('token=');
        const bare = cfg.heartbeatUrl.split('?')[0];

        cy.request({ method: 'POST', url: bare, failOnStatusCode: false }).its('status').should('eq', 403);
        cy.request({ method: 'POST', url: cfg.heartbeatUrl }).then((res) => {
          expect(res.status).to.eq(200);
          expect(res.body.held).to.eq(true);
        });
        cy.request({ method: 'GET', url: cfg.heartbeatUrl, failOnStatusCode: false }).its('status').should('eq', 405);
      });
    });
  });
});
