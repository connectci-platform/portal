/**
 * Anonymous user tests the Individual Affinity Groups page.
 *
 * Checks breadcrumps, tags, join, slack, q&a, image, events, announcements,
 * coordinators & askci table.
 */
describe("Anonymous user tests the Individual Affinity Groups page", () => {
  it("Should test the Individual Affinity Groups page", () => {

    cy.visit("/affinity-groups/access-support");

    cy.get('#block-pagetitle').contains("ACCESS Support");

    // check breadcrumbs
    const crumbs = [
      ['Support', '/'],
      ['Affinity Groups', '/affinity-groups'],
      ['ACCESS Support', null]
    ];
    cy.checkBreadcrumbs(crumbs);

    // tags
    cy.get('.field--name-field-tags')
      .contains('ACCESS-website')
      .should('have.attr', 'href', '/tags/access-website');
    cy.get('.field--name-field-tags')
      .contains('tickets')
      .should('have.attr', 'href', '/tags/tickets');
    cy.get('.field--name-field-tags')
      .contains('community-outreach')
      .should('have.attr', 'href', '/tags/community-outreach');

    // join, slack, q&q
    cy.get('.affinity-group-buttons')
      .contains('Join')
      .should('have.attr', 'href', '/user')
      .should('have.class', 'disabled');
    cy.get('.affinity-group-buttons')
      .contains('Slack')
      .should('have.attr', 'href')
      .and('contain', 'https://join.slack.com/t/accesscommunityslack/shared_invite/');
    cy.get('.affinity-group-buttons')
      .contains('Q&A')
      .should('have.attr', 'href')
      .and('contain', 'https://ask.cyberinfrastructure.org/c/access-forums/access-support/73');

    // verify image
    cy.get('.field--name-field-image')
      .find('img')
      .verifyImage();

    // events & announcements
    cy.get('.block-access-affinitygroup.block-affinity-bottom-left')
      .contains('Events');
    cy.get('.block-access-affinitygroup.block-affinity-bottom-left')
      .contains('See past events')
      .should('have.attr', 'href')
      .and('contain', '/events/past');
    cy.get('.block-access-affinitygroup.block-affinity-bottom-left')
      .contains('News');

    // // coordinators
    cy.get('.field--name-body.field--type-text-with-summary').contains('Coordinators');

    // check that each coordinator has a community persona link
    cy.get('.block-field-blocknodeaffinity-groupfield-coordinator')
      .find('a')
      .each(($a) => cy.wrap($a)
        .should('have.attr', 'href')
        .and('contain', '/community-persona'));

    // Look for Ask.CI table
    cy.get('.block-access-affinitygroup.block-ci-community')
      .contains('Ask.CI Recent Topics');

    // stored topics change over time, so check structure only: header row + 1 to 5 topic rows
    cy.get('table[id="ask-ci"]').find('tr').its('length').should('be.within', 2, 6);

    // check each topic links to ask.ci
    cy.get('table[id="ask-ci"] tbody')
      .find('a')
      .should('have.length.at.least', 1)
      .each(($a) => cy.wrap($a)
        .should('have.attr', 'href')
        .and('match', /^https:\/\/ask\.cyberinfrastructure\.org\/t\//));

    // and button to Ask.CI
    cy.get('.block-access-affinitygroup.block-ci-community')
      .contains('View on Ask.CI')
      .should('have.attr', 'href', 'https://ask.cyberinfrastructure.org/c/access-forums/access-support/73');
  });
});
