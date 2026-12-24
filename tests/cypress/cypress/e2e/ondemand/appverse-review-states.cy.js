/**
 * The review page says where the repo stands and what sending changes
 * (D8-3195).
 *
 * The header shows In catalog and Review. The list by the send button follows
 * the decision picked, before anything is saved. The kernel tests
 * (ReviewPageStatesTest, DecisionOutcomeMatchesTest) cover the words for
 * every decision and that they match what sending does; this covers the
 * script that redraws the list.
 */

const ADMIN_EMAIL = 'administrator@amptesting.com';
const ADMIN_PASS = 'b8QW]X9h7#5n';
const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';
const FINDINGS_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-review-findings.php';

const EFFECT = '#arv-send-effect';
const UNDECIDED = 'Choose a decision for every app to see what sending does.';

// Seeds a repo with one review and its findings. Yields the review nid and
// the findings script's result: {apps: [verdict pid], findings: {rule: pid}}.
function seedReview(title, shape) {
  const apps = shape === 'multi' ? 2 : 1;
  const seedCmd = `ddev drush php:script ${SEED_SCRIPT} -- '${title}' ready_for_review ${apps} draft review < /dev/null`;
  return cy.exec(seedCmd, { timeout: 90000 }).then((res) => {
    const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
    expect(match, `seed output: ${res.stdout} ${res.stderr}`).to.not.equal(null);
    const seeded = JSON.parse(match[1]);
    const cmd = `ddev drush php:script ${FINDINGS_SCRIPT} -- ${seeded.review_nid} ${shape} < /dev/null`;
    return cy.exec(cmd, { timeout: 60000 }).then((out) => {
      const found = (out.stdout || '').match(/^APPVERSE_REVIEW_FINDINGS:(\{.*\})\s*$/m);
      expect(found, `findings output: ${out.stdout} ${out.stderr}`).to.not.equal(null);
      return { reviewNid: seeded.review_nid, ...JSON.parse(found[1]) };
    });
  });
}

// The list's lines, as the reviewer reads them.
function lines() {
  return cy.get(`${EFFECT} li`).then(($items) => [...$items].map((li) => li.textContent.trim()));
}

describe('Appverse review page states (D8-3195)', () => {
  beforeEach(() => {
    cy.clearCookies();
    cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
  });

  it('shows the states and follows the decision picked', () => {
    seedReview('Review States Single', 'single').then((seed) => {
      const pid = seed.apps[0];
      const decision = `select[name="conclusion[${pid}]"]`;
      const finding = seed.findings['OODT-01'];
      const row = `#finding-${finding}`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.window().then((win) => { win.arvNoReload = true; });

      // A new repo is not in the catalog, and its review is under way.
      cy.get('.arv-states').should('contain.text', 'In catalog').and('contain.text', 'Not live');
      cy.get('.arv-states').should('contain.text', 'In review');
      cy.get('.arv-states').should('contain.text', 'This review is shown to the public: No');

      // Nothing is promised until every app is decided.
      lines().should('deep.equal', [UNDECIDED]);
      cy.get('input[name="preview_decision"]').invoke('attr', 'aria-describedby').should('contain', 'arv-send-effect');

      // Picking a decision rewrites the list, with nothing saved.
      cy.get(decision).select('request_changes');
      lines().should('include', 'The repo does not go live. It goes back to the contributor for changes.');
      cy.get(decision).select('reject');
      lines().should('include', 'The repo does not go live.')
        .and('not.include', 'The repo does not go live. It goes back to the contributor for changes.');
      cy.get(decision).select('');
      lines().should('deep.equal', [UNDECIDED]);

      // A save in place redraws part of the form. The list still follows.
      cy.get(row).find('.expand-hint').click();
      cy.get(row).find(`select[name="override[${finding}][severity]"]`).select('low');
      cy.get(row).find(`textarea[name="prose[${finding}]"]`).type('Only reachable by the reviewer.');
      cy.get(row).find('[name^="save_finding__"]').click();
      // The save can take longer than the default wait on a slow machine.
      cy.get(row).find('.arv-saved', { timeout: 20000 }).should('have.text', 'Saved.');
      cy.get(decision).select('accept');
      lines().should('include', 'The repo and its apps go live in the catalog.')
        .and('include', 'The review becomes public, so anyone can read it.');
      cy.window().its('arvNoReload').should('equal', true);

      // On a phone the states and the list stay inside the page and wrap
      // instead of running off its side. Measured against the page, because
      // the admin toolbar this user has pushes the whole page sideways.
      cy.viewport(375, 700);
      ['.arv-states', EFFECT].forEach((selector) => {
        cy.get(selector).should(($el) => {
          const el = $el[0];
          const box = el.getBoundingClientRect();
          const page = el.closest('.arv-page').getBoundingClientRect();
          expect(box.width, `${selector} has a width`).to.be.greaterThan(0);
          expect(box.left, `${selector} left edge`).to.be.at.least(page.left - 1);
          expect(box.right, `${selector} right edge`).to.be.at.most(page.right + 1);
          expect(el.scrollWidth, `${selector} holds its content`).to.be.at.most(el.clientWidth + 1);
        });
      });
      cy.get('.arv-states').should('be.visible');
      cy.get(EFFECT).scrollIntoView().should('be.visible');
    });
  });

  it('lists each app when they are decided differently', () => {
    seedReview('Review States Multi', 'multi').then((seed) => {
      const [first, second] = seed.apps;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      // Each app has its own row in the header.
      cy.get('.arv-states__apps tbody tr').should('have.length', 2);

      cy.get(`select[name="conclusion[${first}]"]`).select('request_changes');
      // One app is still undecided.
      lines().should('deep.equal', [UNDECIDED]);
      cy.get(`select[name="conclusion[${second}]"]`).select('reject');
      lines().then((shown) => {
        expect(shown[0]).to.equal('The repo does not go live. It goes back to the contributor for changes.');
        expect(shown.filter((line) => line.endsWith(': does not go live; changes requested.')), 'the app sent back').to.have.length(1);
        expect(shown.filter((line) => line.endsWith(': does not go live; declined.')), 'the app declined').to.have.length(1);
      });
      // The same decision for both needs no line for each.
      cy.get(`select[name="conclusion[${second}]"]`).select('request_changes');
      lines().then((shown) => {
        expect(shown.filter((line) => line.includes(': does not go live'))).to.have.length(0);
      });
    });
  });
});
