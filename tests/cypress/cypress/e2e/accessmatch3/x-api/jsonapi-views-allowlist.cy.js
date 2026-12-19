/**
 * D8-3183: jsonapi_views publishes every view display at
 * /jsonapi/views/<view>/<display>; a route subscriber in access_misc removes
 * all but a short allowlist. These displays are not on it, so they must 404
 * for anonymous callers, whatever arguments are passed. Allowed displays are
 * covered in mcp-views-api.cy.js and ondemand/entity-series-feed.cy.js.
 */
describe("Test jsonapi_views allowlist", () => {

  const unlisted = [
    '/jsonapi/views/my_appverse/page_user?views-argument[0]=1',
    '/jsonapi/views/resources/page_1',
    '/jsonapi/views/people_card_view/card_all',
  ];

  beforeEach(() => {
    cy.clearCookies();
  });

  unlisted.forEach((path) => {
    it(`GET ${path} returns 404 for anonymous`, () => {
      cy.request({ url: path, failOnStatusCode: false }).then((response) => {
        expect(response.status).to.eq(404);
        expect((response.body && response.body.data) || []).to.have.length(0);
      });
    });
  });

});
