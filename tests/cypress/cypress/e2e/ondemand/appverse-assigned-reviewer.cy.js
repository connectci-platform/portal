/**
 * Appverse review page: the repo's assigned Reviewer (D8-3095).
 *
 * A regular authenticated user, with no "administer appverse content"
 * permission and no appverse_pm role, can open and edit a review when they
 * are the repo's assigned Reviewer (field_repo_assigned_reviewer) and not the
 * repo's owner. They do not see the Reviewer field, since only PMs change it,
 * but they can turn the review down, which the assignment email links to
 * (D8-3196).
 * A non-PM user who is not assigned gets access denied on an unpublished
 * review.
 *
 * Fixtures: the review and its repo come from fixtures/scripts/appverse-seed.php
 * (owned by authenticated_test_user, the contributor, so the test user is
 * never the owner). The test user is created with drush and has no role. The
 * assignment is set directly on the repo field, not through the assign
 * service, so no assignment email is sent. Teardown deletes
 * the seeded nodes and the test user.
 */

const ADMIN_EMAIL = 'administrator@amptesting.com';
const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';

const USERNAME = 'appverse_assignee_test';
const EMAIL = 'appverse_assignee_test@example.com';
const PASSWORD = 'Assigned-Reviewer-Test-2026';

const ASSIGNED_TITLE = 'Assigned Reviewer Repo';
const OTHER_TITLE = 'Assigned Reviewer Other Repo';

// Seeds a repo with one review (the review is unpublished). Yields the repo
// and review nids.
function seedRepoWithReview(title) {
  const cmd = `ddev drush php:script ${SEED_SCRIPT} -- '${title}' ready_for_review 0 draft review < /dev/null`;
  return cy.exec(cmd, { timeout: 90000 }).then((res) => {
    const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
    expect(match, `seed output: ${res.stdout} ${res.stderr}`).to.not.equal(null);
    const seeded = JSON.parse(match[1]);
    return { nid: seeded.nid, reviewNid: seeded.review_nid };
  });
}

// Points the repo's Reviewer field at the test user. Set on the field
// directly and saved as a non-editorial change (no new revision).
function assignReviewer(repoNid, username) {
  const php = `\\$user = user_load_by_name('${username}'); `
    + `\\$repo = \\Drupal::entityTypeManager()->getStorage('node')->load(${repoNid}); `
    + `\\$repo->set('field_repo_assigned_reviewer', \\$user->id()); `
    + `\\$repo->setSyncing(TRUE); \\$repo->save(); echo 'APPVERSE_ASSIGNED:ok';`;
  return cy.exec(`ddev drush ev "${php}"`, { timeout: 60000 })
    .its('stdout').should('contain', 'APPVERSE_ASSIGNED:ok');
}

describe('Appverse review for the assigned Reviewer', () => {
  let assigned;
  let other;

  before(() => {
    // Clear any leftovers from an earlier run that did not finish, then
    // create the test user with no role.
    cy.exec(`ddev drush user:cancel --delete-content -y ${USERNAME}`, { failOnNonZeroExit: false, timeout: 60000 });

    cy.exec(`ddev drush user:create ${USERNAME} --mail="${EMAIL}" --password='${PASSWORD}'`, { timeout: 60000 });

    seedRepoWithReview(ASSIGNED_TITLE).then((seeded) => {
      assigned = seeded;
      return assignReviewer(assigned.nid, USERNAME);
    });
    seedRepoWithReview(OTHER_TITLE).then((seeded) => {
      other = seeded;
    });
  });

  after(() => {
    const nids = [assigned, other].filter(Boolean).flatMap((s) => [s.nid, s.reviewNid]);
    if (nids.length) {
      cy.exec(
        `ddev drush ev "\\Drupal::entityTypeManager()->getStorage('node')->delete(\\Drupal::entityTypeManager()->getStorage('node')->loadMultiple([${nids.join(',')}]));"`,
        { failOnNonZeroExit: false, timeout: 60000 },
      );
    }
    cy.exec(`ddev drush user:cancel --delete-content -y ${USERNAME}`, { failOnNonZeroExit: false, timeout: 60000 });
  });

  beforeEach(() => {
    cy.clearCookies();
    cy.loginUser(USERNAME, PASSWORD);
  });

  it('lets the assigned Reviewer open the editable review page, add a note and save it', () => {
    const note = `Assigned reviewer note ${Date.now()}`;
    cy.visit(`/appverse/review/${assigned.reviewNid}`);

    // The editable reviewer page, not the public summary.
    cy.get('.arv-page').should('exist').and('not.have.class', 'arv-summary');
    cy.get('.internal-notes-block').should('be.visible');

    // Only PMs change the Reviewer, so the field is not shown to this user.
    cy.get('[name="assignee"]').should('not.exist');
    cy.get('.assignee-block').should('contain.text', 'You are the reviewer.');

    cy.get('textarea[name="new_note"]').should('have.attr', 'placeholder', 'Add a note…')
      .scrollIntoView()
      .type(note);
    // This review's decision is not sent, so its save button reads
    // "Save draft" (ReviewPageForm::buildForm).
    cy.get('input[value="Save draft"]').click();

    cy.get('.notes-list .note-entry .note-text').should('contain.text', note);
  });

  it('denies a non-PM user who is not the assigned Reviewer an unpublished review', () => {
    const url = `/appverse/review/${other.reviewNid}`;

    cy.request({ url, failOnStatusCode: false }).its('status').should('eq', 403);

    cy.visit(url, { failOnStatusCode: false });
    cy.contains(/Access denied|You are not authorized/i).should('be.visible');
    cy.get('textarea[name="new_note"]').should('not.exist');
  });

  // Last, since it ends the assignment the first test relies on.
  it('lets the assigned Reviewer turn the review down', () => {
    cy.visit(`/appverse/review/${assigned.reviewNid}`);
    cy.contains('.assignee-block a', 'Turn down this review').click();

    cy.location('pathname').should('eq', `/appverse/repo/${assigned.nid}/turn-down`);
    cy.contains(`Turn down the review of ${ASSIGNED_TITLE}?`).should('be.visible');
    cy.get('input[value="Turn down"]').click();
    cy.contains(`You turned down the review of ${ASSIGNED_TITLE}.`).should('be.visible');

    cy.request({ url: `/appverse/review/${assigned.reviewNid}`, failOnStatusCode: false })
      .its('status').should('eq', 403);
    cy.request({ url: `/appverse/repo/${assigned.nid}/turn-down`, failOnStatusCode: false })
      .its('status').should('eq', 403);
  });
});
