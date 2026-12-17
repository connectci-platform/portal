/**
 * D8-3183: the MCP views are served by jsonapi_views at
 * /jsonapi/views/<view>/<display>. They are not JSON:API resources, so D8-2831
 * allowlist mode leaves them alone, but a route subscriber in access_misc
 * limits them to callers with the mcp_service role. They return whichever
 * user the X-Acting-User header or views-argument[0] names, so anonymous
 * callers, ordinary users and administrators all get 403 and no rows.
 *
 * The positive checks use a throwaway account created for this spec and
 * deleted afterwards, with a random password that is never written down.
 * Kernel coverage: JsonApiViewsAllowlistTest.
 */
describe("Test MCP Views JSON:API Endpoints", () => {

  const views = [
    { path: '/jsonapi/views/mcp_my_announcements/page_1', label: 'title' },
    { path: '/jsonapi/views/mcp_my_affinity_groups/page_1', label: 'title' },
    // The mcp_my_events display of event_instance_mine (path mcp/my-events).
    { path: '/jsonapi/views/event_instance_mine/mcp_my_events', label: 'title' },
  ];

  const suffix = Cypress._.random(1e6, 1e9);
  const USERNAME = `mcp_views_test_${suffix}`;
  const EMAIL = `${USERNAME}@example.com`;
  const PASSWORD = `Mv-${Cypress._.random(1e12, 1e15)}-${Cypress._.random(1e12, 1e15)}`;

  const expectDenied = (response) => {
    expect(response.status).to.eq(403);
    const rows = (response.body && response.body.data) || [];
    expect(rows).to.have.length(0);
  };

  context("anonymous", () => {
    beforeEach(() => {
      cy.clearCookies();
    });

    views.forEach(({ path }) => {
      it(`GET ${path} returns 403 with no rows`, () => {
        cy.request({ url: path, failOnStatusCode: false }).then(expectDenied);
      });

      it(`GET ${path}?views-argument[0]=1 returns 403 with no rows`, () => {
        cy.request({
          url: path,
          qs: { 'views-argument[0]': 1 },
          failOnStatusCode: false,
        }).then(expectDenied);
      });

      it(`GET ${path} with an X-Acting-User header returns 403 with no rows`, () => {
        cy.request({
          url: path,
          headers: { 'X-Acting-User': 'someone@access-ci.org' },
          failOnStatusCode: false,
        }).then(expectDenied);
      });
    });
  });

  context("user with the mcp_service role", () => {
    // The hooks run in order and after() runs even when a test fails, so the
    // account never outlives the spec.
    before(() => {
      cy.exec(`ddev drush user:create ${USERNAME} --mail="${EMAIL}" --password='${PASSWORD}'`, { timeout: 60000 });
      cy.exec(`ddev drush user:role:add mcp_service ${USERNAME}`, { timeout: 60000 });
    });

    after(() => {
      cy.exec(`ddev drush user:cancel --delete-content -y ${USERNAME}`, { failOnNonZeroExit: false, timeout: 60000 });
    });

    beforeEach(() => {
      cy.clearCookies();
      cy.loginUser(USERNAME, PASSWORD);
    });

    views.forEach(({ path, label }) => {
      it(`GET ${path} returns valid JSON:API response`, () => {
        cy.request(path).then((response) => {
          expect(response.status).to.eq(200);
          expect(response.headers).to.have.property('content-type').that.includes('application/vnd.api+json');
          expect(response.body).to.have.property('data');
          expect(response.body.data).to.be.an('array');
        });
      });

      it(`GET ${path} rows have type, id and ${label}`, () => {
        cy.request(path).then((response) => {
          expect(response.status).to.eq(200);
          if (response.body.data.length === 0) {
            cy.log('No rows returned for the throwaway account');
            return;
          }
          const row = response.body.data[0];
          expect(row).to.have.property('type');
          expect(row).to.have.property('id');
          expect(row.attributes).to.have.property(label);
        });
      });
    });
  });

});
