describe("Tests for the Tags page with unauthenticated user.  Verify 'Request Tag'", () => {

  it("Tags pages for unauthenticated use", () => {
    cy.visit('/tags');
    cy.contains('Tags');
    cy.contains('Search');
    cy.contains('login');
    cy.contains('osg');
    cy.contains('ACCESS Resources');
    cy.contains('xsede');
  });

  it("Tags pages does not show 'Request Tag' when logged out", () => {
    cy.visit('/tags');
    cy.contains('Request Tag').should('not.be.visible');
  });

  it("Unauthenticated user searches for tags (case insensitive)", () => {
    cy.visit('/tags');
    // The exposed form auto-submits after an 800 ms pause in typing, and the
    // submit reloads the page (no AJAX). Wait for that reload before going on:
    // a click made while the submit is still pending is lost when the form's
    // navigation replaces it, leaving the browser on /tags?name=LOGIN.
    cy.get('input[name="name"]').type('login', { delay: 0 });
    cy.url().should('include', 'name=login');
    cy.get('input[name="name"]').should('have.value', 'login');
    cy.get('.tags-select > a').contains('login');
    cy.get('input[name="name"]').clear().type('LOGIN', { delay: 0 });
    cy.url().should('include', 'name=LOGIN');
    cy.get('input[name="name"]').should('have.value', 'LOGIN');
    cy.get('.tags-select > a').contains('login').click();
    cy.url().should('include', '/tags/login');
    cy.contains('Blog Entries');
  });

});
