/**
 * A review whose decision is sent (D8-3192): the Public Summary stays
 * editable, and the page asks before an unsaved summary or note is lost.
 *
 * The browser's own prompt does not show in a headless run, so asksToLeave()
 * sends the page the event that raises it. The kernel tests
 * (ReviewWorklistPageTest) cover what is saved.
 */

const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';

const USERNAME = 'appverse_sent_test';
const EMAIL = 'appverse_sent_test@example.com';
const PASSWORD = 'Review-Sent-Test-2026';
const TITLE = 'Sent Review Summary';

const SUMMARY = 'textarea[name="assessment"]';
const NOTE = 'textarea[name="new_note"]';

// Runs PHP on the site and yields what it printed.
function drushEval(php) {
  return cy.exec(`ddev drush ev "${php.replace(/\$/g, '\\$')}"`, { timeout: 60000 }).its('stdout');
}

// Checks whether leaving the page now would make the browser ask first.
function asksToLeave(expected, when) {
  cy.window().then((win) => {
    const event = new win.Event('beforeunload', { cancelable: true });
    win.dispatchEvent(event);
    expect(event.defaultPrevented, when).to.equal(expected);
  });
}

describe('Appverse review after its decision is sent (D8-3192)', () => {
  let repoNid;
  let reviewNid;

  before(() => {
    cy.exec(`ddev drush user:cancel --delete-content -y ${USERNAME}`, { failOnNonZeroExit: false, timeout: 60000 });
    cy.exec(`ddev drush user:create ${USERNAME} --mail="${EMAIL}" --password='${PASSWORD}'`, { timeout: 60000 });
    cy.exec(`ddev drush user:role:add appverse_pm ${USERNAME}`, { timeout: 60000 });
    cy.exec(`ddev drush php:script ${SEED_SCRIPT} -- '${TITLE}' needs_adjustment 0 draft review < /dev/null`, { timeout: 90000 })
      .then((res) => {
        const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
        expect(match, `seed output: ${res.stdout} ${res.stderr}`).to.not.equal(null);
        const seeded = JSON.parse(match[1]);
        repoNid = seeded.nid;
        reviewNid = seeded.review_nid;
      });
  });

  after(() => {
    const nids = [repoNid, reviewNid].filter(Boolean).join(',');
    if (nids) {
      cy.exec(
        `ddev drush ev "\\$s = \\Drupal::entityTypeManager()->getStorage('node'); \\$s->delete(\\$s->loadMultiple([${nids}]));"`,
        { failOnNonZeroExit: false, timeout: 60000 },
      );
    }
    cy.exec(`ddev drush user:cancel --delete-content -y ${USERNAME}`, { failOnNonZeroExit: false, timeout: 60000 });
  });

  beforeEach(() => {
    // Each test starts from a sent decision with this summary and no notes.
    cy.then(() => drushEval(
      `$review = \\Drupal::entityTypeManager()->getStorage('node')->load(${reviewNid}); `
      + `$review->set('field_arv_decision_sent_at', time()); `
      + `$review->set('field_arv_decision_sent_by', user_load_by_name('${USERNAME}')->id()); `
      + `$review->set('field_arv_sent_decisions', json_encode(['apps' => [], 'response' => 'Sent.'])); `
      + `$review->set('field_arv_assessment', 'First summary.'); `
      + `$review->set('field_arv_internal_notes', []); `
      + `$review->setSyncing(TRUE); $review->save(); echo 'APPVERSE_SENT:ok';`,
    ).should('contain', 'APPVERSE_SENT:ok'));
    cy.clearCookies();
    cy.loginUser(USERNAME, PASSWORD);
    cy.then(() => cy.visit(`/appverse/review/${reviewNid}`));
    cy.get('.decision-sent-panel').should('exist');
  });

  it('saves a changed summary, and asks only while something is unsaved', () => {
    asksToLeave(false, 'nothing changed');

    cy.get(SUMMARY).should('have.value', 'First summary.').clear().type('Second summary.');
    asksToLeave(true, 'summary changed');
    cy.get(SUMMARY).clear().type('First summary.');
    asksToLeave(false, 'change undone');

    cy.get(SUMMARY).clear().type('Second summary.');
    cy.get('input[value="Save"]').click();
    // The earlier text is kept as an internal note.
    cy.get('.notes-list').should('contain.text', 'First summary.');
    cy.get(SUMMARY).should('have.value', 'Second summary.');
    asksToLeave(false, 'summary saved');

    cy.get(NOTE).type('Half a note');
    asksToLeave(true, 'note typed');
  });

  it('still asks after a save is refused', () => {
    cy.get(SUMMARY).clear().type('Typed here.');
    // Another reviewer saves meanwhile.
    cy.then(() => drushEval(
      `$review = \\Drupal::entityTypeManager()->getStorage('node')->load(${reviewNid}); `
      + `$review->set('field_arv_assessment', 'Saved elsewhere.'); `
      + `\\Drupal::service('ood_software.review_saver')->save($review, 'Another reviewer'); echo 'APPVERSE_SAVED:ok';`,
    ).should('contain', 'APPVERSE_SAVED:ok'));

    cy.get('input[value="Save"]').click();
    cy.contains('This review changed in another window').should('exist');
    cy.get(SUMMARY).should('have.value', 'Typed here.');
    asksToLeave(true, 'save refused');
  });

  it('keeps an unsaved summary and note when the next round starts', () => {
    cy.get(SUMMARY).clear().type('Third summary.');
    cy.get(NOTE).type('Kept note');
    cy.get('input[value="Start the next round"]').click();

    cy.get('.notes-list', { timeout: 60000 }).should('contain.text', 'Kept note');
    cy.get(SUMMARY).should('have.value', 'Third summary.');
    cy.get('input[value="Start the next round"]').should('not.exist');
  });
});
