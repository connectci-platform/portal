//
// Regression test: Better Exposed Filters autosubmit on the /members keyword
// search (ccmnet). Covers the js/auto_submit.js patch from D8-2813.
//
// Bug 1 (blur re-submit): a text field autosubmits on keyup after a 500ms
// debounce. Blurring it afterwards fires `change`, and unpatched BEF submitted
// the same, unchanged value a second time (an extra /views/ajax request).
//
// Bug 2 (in-flight submit): if the keyup autosubmit fires while the previous
// views AJAX request is still in flight, core Drupal.ajax silently drops the
// click, so the last keystrokes were never searched. The fix waits for the
// in-flight request to finish and then submits the current value.
//
// Not covered: the stale-cursor restore after AJAX re-render (BEF restoring
// the submit-time caret position even though the user kept typing). Cypress
// cannot reliably interleave typing with the re-render's focus handling, so
// it is verified manually.
//
describe('Anonymous user types in the CCMnet members keyword search', () => {
  const SEARCH_INPUT = '[data-drupal-selector="edit-search-api-fulltext"]:visible';

  // Decode a request (URL query plus body) into one searchable string.
  const requestText = (req) => {
    const parts = [req.url || ''];
    if (typeof req.body === 'string') {
      parts.push(req.body);
    }
    else if (req.body) {
      parts.push(JSON.stringify(req.body));
    }
    let text = parts.join('&').replace(/\+/g, ' ');
    try {
      text = decodeURIComponent(text);
    }
    catch (e) {
      // Keep the raw string; it is still matchable.
    }
    return text;
  };

  const carries = (req, value) =>
    new RegExp(`search_api_fulltext=${Cypress._.escapeRegExp(value)}(&|$)`).test(requestText(req));

  it('should not re-submit an unchanged value when the field is blurred', () => {
    const requests = [];
    cy.intercept('**/views/ajax**', (req) => {
      requests.push(req);
    }).as('viewsAjax');

    cy.visit('/members');
    cy.get(SEARCH_INPUT).should('exist');
    cy.waitForAjaxIdle();

    const KEYWORD = 'Andrew';
    cy.get(SEARCH_INPUT).type(KEYWORD, { delay: 0 });
    cy.waitForExposedFilterRequest('viewsAjax', 'search_api_fulltext', KEYWORD);
    cy.waitForAjaxIdle();

    cy.then(() => {
      const before = requests.filter((r) => carries(r, KEYWORD)).length;
      expect(before, 'requests carrying the keyword before blur').to.be.at.least(1);
      cy.wrap(before, { log: false }).as('before');
    });

    // Blur the field (fires `change`). The unpatched handler submits again.
    cy.get(SEARCH_INPUT).blur();

    // A negative assertion needs a window: the bogus submit is synchronous with
    // the change event, so its request starts within a few ms; 1.5s covers
    // slow CI. This only costs time on the passing (patched) path.
    // eslint-disable-next-line cypress/no-unnecessary-waiting
    cy.wait(1500);
    cy.waitForAjaxIdle();

    cy.get('@before').then((before) => {
      const after = requests.filter((r) => carries(r, KEYWORD)).length;
      expect(after, 'requests carrying the keyword after blur').to.equal(before);
    });
  });

  it('should search the full value when keystrokes arrive while a request is in flight', () => {
    const FIRST = 'And';
    const FULL = 'Andrew';
    const requests = [];
    let sent = 0;

    cy.intercept('**/views/ajax**', (req) => {
      requests.push(req);
      sent += 1;
      // Delay only the first search request so it is still in flight when the
      // next debounce fires.
      if (sent === 1) {
        req.on('response', (res) => {
          res.setDelay(4000);
        });
      }
    }).as('viewsAjax');

    cy.visit('/members');
    cy.get(SEARCH_INPUT).should('exist');
    cy.waitForAjaxIdle();
    cy.then(() => {
      // Ignore anything fired during page load.
      requests.length = 0;
      sent = 0;
    });

    cy.get(SEARCH_INPUT).type(FIRST, { delay: 0 });

    // Wait until the first request has actually been SENT (it is then held by
    // the response delay).
    cy.wrap(null, { log: false }).should(() => {
      expect(requests.some((r) => carries(r, FIRST)), 'first request sent').to.be.true;
    });

    // Type the rest while request one is delayed. The debounce fires during
    // the delay; core Drupal.ajax drops it unless BEF waits for the in-flight
    // request.
    cy.get(SEARCH_INPUT).type('rew', { delay: 0 });

    // A later request must carry the whole value. It can only be sent once the
    // delayed first response lands (4s), so allow well past that. Unpatched, it
    // never exists.
    cy.wrap(null, { log: false, timeout: 20000 }).should(() => {
      expect(requests.some((r) => carries(r, FULL)), 'a request carrying the full value').to.be.true;
    });
    cy.waitForAjaxIdle();

    cy.get(SEARCH_INPUT).should('have.value', FULL);
  });
});
