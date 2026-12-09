/*
    This test is specifically focused on the "Find the right resource and get to
    work" cards in the body of the ASP Homepage (/support-home), tested for an
    unauthenticated user. The hero search, events and announcements band and
    researcher stories are covered by the accessmatch1/support-home-*.cy.js
    tests.
*/
describe("Unauthenticated user tests the ASP Homepage resource cards", () => {
  it("Should link the ARA and SDS cards to their destinations", () => {
    cy.visit("/support-home");

    cy.contains("h2", "Find the right resource and get to work").should(
      "be.visible"
    );

    cy.contains("a", "Try the ARA", { matchCase: false }).should(
      "have.attr",
      "href",
      "https://ara.access-ci.org/"
    );
    cy.contains("a", "Explore the SDS", { matchCase: false }).should(
      "have.attr",
      "href",
      "https://sds.access-ci.org/"
    );
  });
});
