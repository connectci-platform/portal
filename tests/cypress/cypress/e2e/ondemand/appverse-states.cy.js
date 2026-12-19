/**
 * Appverse states on Manage Repos (D8-3195).
 *
 * Every card and app row answers two questions separately: can the public find
 * it (In catalog), and where does its latest review stand (Review). The two
 * filters use the same names, so what a filter lists is what the cards say.
 *
 * Fixtures come from fixtures/scripts/appverse-seed.php, which purges the
 * previous copy of the same title, so reruns start clean.
 */

const ADMIN_EMAIL = 'administrator@amptesting.com';
const ADMIN_PASS = 'b8QW]X9h7#5n';
const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';
const PREFIX = 'States Spec';
const MANAGE = `/appverse/manage-repos?title=${encodeURIComponent(PREFIX)}`;

function seedRepo(title, state, memberApps = 0, memberAppState = 'draft') {
  const cmd = `ddev drush php:script ${SEED_SCRIPT} -- '${title}' ${state} ${memberApps} ${memberAppState}`;
  return cy.exec(cmd, { timeout: 90000 }).then((res) => {
    const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
    expect(match, `seed output: ${res.stdout} ${res.stderr}`).to.not.equal(null);
    return JSON.parse(match[1]);
  });
}

// The two values on a card's own line, not those of its app rows.
function cardStates(nid) {
  return cy.get(`#appverse-repo-${nid} .appverse-hub-card__states`);
}

describe('Appverse states on Manage Repos (D8-3195)', () => {
  const nids = {};

  before(() => {
    seedRepo(`${PREFIX} Live`, 'published', 1, 'published').then((r) => { nids.live = r.nid; });
    // Live, with an update of its one live app sent back. The app is seeded
    // live and then sent back, because a repo with no live app says Not live.
    seedRepo(`${PREFIX} Mixed`, 'published', 1, 'published').then((r) => {
      nids.mixed = r.nid;
      cy.exec(
        `ddev drush ev "\\$ids = \\Drupal::entityTypeManager()->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', 'appverse_app')->condition('field_appverse_repo', ${r.nid})->execute(); \\$a = \\Drupal\\node\\Entity\\Node::load(reset(\\$ids)); \\$a->set('moderation_state', 'needs_adjustment'); \\$a->setNewRevision(TRUE); \\$a->save(); echo 'SENT_BACK';"`,
        { timeout: 60000 },
      ).its('stdout').should('contain', 'SENT_BACK');
    });
    seedRepo(`${PREFIX} Sent Back`, 'needs_adjustment').then((r) => { nids.sentBack = r.nid; });
    seedRepo(`${PREFIX} Waiting`, 'ready_for_review').then((r) => { nids.waiting = r.nid; });
    seedRepo(`${PREFIX} Archived`, 'archived').then((r) => { nids.archived = r.nid; });
  });

  beforeEach(() => {
    cy.clearCookies();
    cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
  });

  it('shows In catalog and Review on every card', () => {
    cy.visit(`${MANAGE}&moderation_state=All`);
    cy.get('.appverse-hub-card').should('have.length', 5).each(($card) => {
      cy.wrap($card).find('.appverse-hub-card__states').should('contain.text', 'In catalog').and('contain.text', 'Review');
      cy.wrap($card).find('.appverse-hub-card__states .badge').should('have.length', 2);
    });
    cardStates(nids.live).should('contain.text', 'Live');
    cardStates(nids.sentBack).should('contain.text', 'Not live').and('contain.text', 'Changes requested');
    cardStates(nids.waiting).should('contain.text', 'Not live').and('contain.text', 'In review');
    cardStates(nids.archived).should('contain.text', 'Archived');
  });

  it('lists only matching cards for a Review value', () => {
    cy.visit(`${MANAGE}&moderation_state[]=changes_requested`);
    cy.get('#edit-moderation-state').find('option:selected').should('have.length', 1).and('have.value', 'changes_requested');
    cy.get(`#appverse-repo-${nids.sentBack}`).should('exist');
    cy.get(`#appverse-repo-${nids.waiting}`).should('not.exist');
    // The value is on the card itself or on one of its apps.
    cy.get('.appverse-hub-card').each(($card) => {
      expect($card.find('.badge').text()).to.contain('Changes requested');
    });
  });

  it('combines In catalog and Review', () => {
    cy.visit(`${MANAGE}&moderation_state[]=changes_requested&catalog=live`);
    cy.get('select[name="catalog"]').should('have.value', 'live');
    cy.get(`#appverse-repo-${nids.mixed}`).should('exist');
    cy.get(`#appverse-repo-${nids.sentBack}`).should('not.exist');
    cy.get(`#appverse-repo-${nids.live}`).should('not.exist');
  });

  it('opens the list an old link was about', () => {
    cy.visit(`${MANAGE}&moderation_state[]=appverse_editorial-ready_for_review`);
    cy.get('#edit-moderation-state').find('option:selected').should('have.length', 1).and('have.value', 'in_review');
    cy.get(`#appverse-repo-${nids.waiting}`).should('exist');
    cy.get(`#appverse-repo-${nids.sentBack}`).should('not.exist');
  });

  it('explains the states', () => {
    cy.visit(`${MANAGE}&moderation_state=All`);
    cy.get('.appverse-hub-states-help').should('not.have.attr', 'open');
    cy.get('.appverse-hub-states-help summary').should('contain.text', 'What these mean').click();
    cy.get('.appverse-hub-states-help').contains('in the public catalog').should('be.visible');
    cy.get('.appverse-hub-states-help').contains('a reviewer turned it down').should('be.visible');
  });

  it('fits a phone', () => {
    cy.viewport(390, 844);
    cy.visit(`${MANAGE}&moderation_state=All`);
    cardStates(nids.mixed).contains('In catalog').scrollIntoView().should('be.visible');
    cardStates(nids.mixed).contains('Review').should('be.visible');
    cy.document().then((doc) => {
      expect(doc.documentElement.scrollWidth).to.be.at.most(doc.documentElement.clientWidth);
    });
  });
});
