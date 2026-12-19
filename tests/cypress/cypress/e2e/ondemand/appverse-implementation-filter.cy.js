/**
 * Appverse sidebar "Implementation" facet (D8-3157).
 *
 * The Software tab of the Appverse browser (/appverse#/) has an
 * "Implementation" facet directly below "App Type". Its options are the
 * app-level implementation tags (app.tags in the cache). The "Tags" facet now
 * lists only software-level tags (software.tags).
 *
 * Filtering rules: OR within a facet, AND across facets. When App Type and
 * Implementation are both selected, a software matches only if ONE of its apps
 * carries both values. URL params: ?appType=, ?implementation=, ?topics=.
 *
 * Flow: show filters, check Implementation, then App Type, then Topics,
 * asserting the number of software cards (computed from the cache with the
 * same rules) narrows at each step, then uncheck everything and confirm the
 * full list returns.
 *
 * Notes:
 *  - The test data is picked at runtime from the live cache
 *    (/sites/default/files/appverse-cache/appverse-data.json), so it keeps
 *    working as content changes. before() fails loudly if no suitable
 *    implementation tag / app type / topic combination exists.
 *  - The React app renders inside a shadow DOM (#appverse-shadow-host), so
 *    the describe block enables { includeShadowDom: true }. Routing is
 *    hash-based (/appverse#/...).
 *  - Requires the ood-appverse change (Implementation facet) to be on the
 *    @main build that the site loads.
 */

function names(list) {
  return (list || []).map((term) => term.name);
}

// Mirrors of the app's filter rules, over the cache's software list.
function matchesImplementation(software, impl) {
  return (software.apps || []).some((app) => names(app.tags).includes(impl));
}

function matchesAppTypeAndImplementation(software, appType, impl) {
  return (software.apps || []).some((app) => names(app.appTypes).includes(appType)
    && names(app.tags).includes(impl));
}

function matchesTopic(software, topic) {
  return names(software.topics).includes(topic);
}

describe('Appverse sidebar: Implementation facet', { includeShadowDom: true }, () => {
  let softwareList;
  let distinctImplCount;
  let impl;
  let appType;
  let topic;
  let expected;
  let unfilteredCounts;

  before(() => {
    cy.request('/sites/default/files/appverse-cache/appverse-data.json').then((response) => {
      expect(response.status).to.eq(200);
      softwareList = response.body.software || [];
      expect(softwareList.length, 'software items in the appverse cache').to.be.greaterThan(0);

      // Software with no apps isn't listed since D8-3198. The catalog is
      // released on its own, so both counts are right until that is live.
      const full = softwareList.filter((software) => (software.apps || []).length > 0).length;
      unfilteredCounts = [full, softwareList.length];
      const implNames = new Set();
      const softwareTagNames = new Set();
      softwareList.forEach((software) => {
        names(software.tags).forEach((name) => softwareTagNames.add(name));
        (software.apps || []).forEach((app) => names(app.tags).forEach((name) => implNames.add(name)));
      });
      distinctImplCount = implNames.size;

      // Find I, T, P where the counts strictly narrow for I and for I+T, and P
      // keeps at least one result. I must not also be a software tag, so the
      // "not in the Tags section" assertion holds. Prefer a P that narrows too.
      let best = null;
      implNames.forEach((candidateImpl) => {
        if (softwareTagNames.has(candidateImpl)) return;
        const implMatches = softwareList.filter((sw) => matchesImplementation(sw, candidateImpl));
        if (implMatches.length === 0 || implMatches.length >= full) return;
        const appTypeNames = new Set();
        implMatches.forEach((sw) => (sw.apps || []).forEach((app) => {
          if (names(app.tags).includes(candidateImpl)) names(app.appTypes).forEach((n) => appTypeNames.add(n));
        }));
        appTypeNames.forEach((candidateType) => {
          const both = softwareList.filter((sw) => matchesAppTypeAndImplementation(sw, candidateType, candidateImpl));
          if (both.length === 0 || both.length >= implMatches.length) return;
          const topicNames = new Set();
          both.forEach((sw) => names(sw.topics).forEach((n) => topicNames.add(n)));
          topicNames.forEach((candidateTopic) => {
            const all = both.filter((sw) => matchesTopic(sw, candidateTopic));
            if (all.length === 0) return;
            const narrows = all.length < both.length;
            if (!best || (narrows && !best.narrows)) {
              best = {
                impl: candidateImpl,
                appType: candidateType,
                topic: candidateTopic,
                narrows,
                expected: {
                  full,
                  impl: implMatches.length,
                  appType: both.length,
                  topic: all.length,
                },
              };
            }
          });
        });
      });

      if (!best) {
        throw new Error('No implementation tag I (not also a software tag) and app type T exist where one app carries both, the counts strictly narrow (all > I > I+T), and a topic keeps at least one result.');
      }
      ({ impl, appType, topic, expected } = best);
      cy.log(`implementation="${impl}", appType="${appType}", topic="${topic}"`);
      cy.log(`expected counts: ${JSON.stringify(expected)}`);
    });
  });

  // The desktop sidebar wrapper. The mobile drawer renders a second copy of
  // the filters, so scope to the desktop wrapper (hidden lg:block).
  function sidebar() {
    return cy.get('div.lg\\:block', { timeout: 30000 });
  }

  // The section container (button + option list) whose h3 starts with `title`.
  function section(title) {
    return sidebar()
      .find('h3')
      .filter((i, el) => el.textContent.trim().startsWith(`${title} (`))
      .should('have.length', 1)
      .closest('div');
  }

  function checkbox(title, value) {
    return section(title).find(`input[type="checkbox"][data-value="${value.replace(/["\\]/g, '\\$&')}"]`);
  }

  function expectTiles(count) {
    cy.get('[data-testid="software-tile"]', { timeout: 30000 }).should('have.length', count);
  }

  function expectAllTiles() {
    cy.get('[data-testid="software-tile"]', { timeout: 30000 }).should(($tiles) => {
      expect($tiles.length, 'cards with no filter on').to.be.oneOf(unfilteredCounts);
    });
  }

  it('narrows results with the Implementation, App Type and Topics facets', () => {
    cy.visit('/appverse#/');
    expectAllTiles();

    cy.contains('button', /^\s*(Show )?Filters/).click();

    // Implementation sits right after App Type and counts the distinct app tags.
    sidebar().find('h3', { timeout: 30000 }).should(($h3s) => {
      const titles = [...$h3s].map((el) => el.textContent.trim().replace(/\s*\(\d+\)$/, ''));
      const appTypeIndex = titles.indexOf('App Type');
      expect(appTypeIndex, 'App Type section present').to.be.greaterThan(-1);
      expect(titles[appTypeIndex + 1], 'section right after App Type').to.eq('Implementation');
    });
    section('Implementation').find('h3').invoke('text').then((text) => {
      expect(text.trim()).to.eq(`Implementation (${distinctImplCount})`);
    });
    checkbox('Implementation', impl).should('exist');
    checkbox('Tags', impl).should('not.exist');

    // Implementation only.
    checkbox('Implementation', impl).check({ scrollBehavior: 'center' });
    cy.location('hash').should('include', 'implementation=');
    expectTiles(expected.impl);
    expect(expected.impl, 'implementation narrows the list').to.be.lessThan(expected.full);

    // + App Type: a software needs one app with both values.
    checkbox('App Type', appType).check({ scrollBehavior: 'center' });
    expectTiles(expected.appType);
    expect(expected.appType, 'app type narrows further').to.be.lessThan(expected.impl);

    // + Topics.
    checkbox('Topics', topic).check({ scrollBehavior: 'center' });
    expectTiles(expected.topic);
    expect(expected.topic, 'topic keeps at least one result').to.be.at.least(1);
    expect(expected.topic).to.be.at.most(expected.appType);

    // Clear everything: the full list returns.
    checkbox('Topics', topic).uncheck({ scrollBehavior: 'center' });
    expectTiles(expected.appType);
    checkbox('App Type', appType).uncheck({ scrollBehavior: 'center' });
    expectTiles(expected.impl);
    checkbox('Implementation', impl).uncheck({ scrollBehavior: 'center' });
    expectAllTiles();
    cy.location('hash').should('not.include', 'implementation=');
  });
});
