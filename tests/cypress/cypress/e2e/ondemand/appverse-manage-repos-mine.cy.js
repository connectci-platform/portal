/**
 * Manage Repos opens on the viewer's own repos (D8-3194).
 *
 * A PM with an assigned repo that needs attention sees only their repos on a
 * first visit, with a line saying so and a Show all link. A filter in the
 * address, and a submitted form, are left as they are. The kernel tests
 * (ManageReposFiltersTest) cover the rules; this covers the page.
 */

const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';

const USERNAME = 'appverse_mine_test';
const EMAIL = 'appverse_mine_test@example.com';
const PASSWORD = 'Manage-Repos-Mine-Test-2026';

const MINE_TITLE = 'Mine Default Assigned';
const FREE_TITLE = 'Mine Default Unassigned';
const HUB = '/appverse/manage-repos';
const NOTICE = '.appverse-hub-assigned-default';

function seedRepo(title) {
  return cy.exec(`ddev drush php:script ${SEED_SCRIPT} -- '${title}' ready_for_review < /dev/null`, { timeout: 90000 })
    .then((res) => {
      const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
      expect(match, `seed output: ${res.stdout} ${res.stderr}`).to.not.equal(null);
      return JSON.parse(match[1]).nid;
    });
}

// Sets the repo's Reviewer, or clears it without a username.
function assign(nid, username = '') {
  const php = `\\$user = user_load_by_name('${username}'); `
    + `\\$repo = \\Drupal::entityTypeManager()->getStorage('node')->load(${nid}); `
    + `\\$repo->set('field_repo_assigned_reviewer', \\$user ? \\$user->id() : NULL); `
    + `\\$repo->setSyncing(TRUE); \\$repo->save(); echo 'APPVERSE_ASSIGNED:ok';`;
  return cy.exec(`ddev drush ev "${php}"`, { timeout: 60000 })
    .its('stdout').should('contain', 'APPVERSE_ASSIGNED:ok');
}

describe('Manage Repos opens on the repos assigned to you (D8-3194)', () => {
  let mine;
  let free;

  before(() => {
    cy.exec(`ddev drush user:cancel --delete-content -y ${USERNAME}`, { failOnNonZeroExit: false, timeout: 60000 });
    cy.exec(`ddev drush user:create ${USERNAME} --mail="${EMAIL}" --password='${PASSWORD}'`, { timeout: 60000 });
    cy.exec(`ddev drush user:role:add appverse_pm ${USERNAME}`, { timeout: 60000 });
    seedRepo(MINE_TITLE).then((nid) => { mine = nid; });
    seedRepo(FREE_TITLE).then((nid) => { free = nid; });
  });

  after(() => {
    const nids = [mine, free].filter(Boolean).join(',');
    if (nids) {
      cy.exec(
        `ddev drush ev "\\$s = \\Drupal::entityTypeManager()->getStorage('node'); \\$s->delete(\\$s->loadMultiple([${nids}]));"`,
        { failOnNonZeroExit: false, timeout: 60000 },
      );
    }
    cy.exec(`ddev drush user:cancel --delete-content -y ${USERNAME}`, { failOnNonZeroExit: false, timeout: 60000 });
  });

  beforeEach(() => {
    cy.then(() => assign(mine, USERNAME));
    cy.clearCookies();
    cy.loginUser(USERNAME, PASSWORD);
  });

  it('lists only your repos first, and everyone\'s from Show all', () => {
    cy.visit(HUB);
    cy.get(`#appverse-repo-${mine}`).should('exist');
    cy.get('.appverse-hub-card').should('have.length', 1);
    cy.get('select[name="assigned"]').should('have.value', 'me');
    cy.get(NOTICE).should('be.visible').and('contain.text', 'assigned to you');

    cy.get(NOTICE).contains('a', 'Show all').click();
    cy.url().should('contain', 'assigned=All');
    cy.get(NOTICE).should('not.exist');
    cy.get('select[name="assigned"]').should('have.value', 'All');
    // Everyone's can run past one page, so look for this one by title.
    cy.visit(`${HUB}?assigned=All&title=${encodeURIComponent(FREE_TITLE)}`);
    cy.get(`#appverse-repo-${free}`).should('exist');
  });

  it('keeps Any for Assigned once the form is submitted', () => {
    cy.visit(HUB);
    // The Choices widget hides the select itself.
    cy.get('select[name="assigned"]').invoke('val', 'All').trigger('change', { force: true });
    cy.get('input[name="title"]').clear().type('Mine Default');
    cy.get('.views-exposed-form input[type=submit]').first().click();
    cy.get(`#appverse-repo-${mine}`).should('exist');
    cy.get(`#appverse-repo-${free}`).should('exist');
    cy.get(NOTICE).should('not.exist');
  });

  it('opens on everyone\'s when nothing is assigned to you', () => {
    cy.then(() => assign(mine));
    cy.visit(HUB);
    cy.get(NOTICE).should('not.exist');
    cy.get('select[name="assigned"]').should('have.value', 'All');
    cy.get('.appverse-hub-card').should('have.length.greaterThan', 1);
  });
});
