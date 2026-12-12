/**
 * Choices.js widgets on AppVerse pages (replaced Select2).
 *
 * Covers behavior the Select2 swap could break:
 *  - a single-select exposed filter on My AppVerse (Manage Repos) shows its
 *    "- Any -" label by default, has no blank option, and keeps a picked value
 *    through the form submit and reload;
 *  - typing in a Choices search box does not submit the exposed form
 *    (the search input is marked data-bef-auto-submit-exclude);
 *  - the appverse_software node form's Topics multi-select saves a picked
 *    value and shows it as a chip when the form is reopened.
 *
 * Option labels are read from the DOM so no term or user names are hard-coded.
 * The hub's moderation-state All and Clear links are covered by
 * appverse-review-nav.cy.js.
 */

const ADMIN_EMAIL = 'administrator@amptesting.com';
const ADMIN_PASS = 'b8QW]X9h7#5n';
const HUB = '/appverse/manage-repos';
const FORM = '.views-exposed-form[data-drupal-selector*="my-appverse"]';

describe('Appverse Choices.js widgets', () => {
  beforeEach(() => {
    cy.clearCookies();
    cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
  });

  describe('My AppVerse exposed filters', () => {
    it('shows "- Any -" by default and keeps a picked single-select value after submit', function () {
      cy.visit(HUB);
      // Prefer the assigned filter; fall back to software when assigned has
      // no choices besides All on this site. Read the options once the page
      // has loaded, inside .then(), not while the test is being queued.
      cy.get(FORM).then(($form) => {
        const realOptions = (selector) => $form.find(`${selector} option`).toArray()
          .filter((o) => o.value !== 'All' && o.value !== '');
        const name = realOptions('select[name="assigned"]').length ? 'assigned'
          : (realOptions('select[name="software"]').length ? 'software' : null);
        if (!name) {
          cy.log('No option besides "- Any -" in assigned or software; skipping');
          this.skip();
        }
        cy.wrap(name).as('filterName');
      });

      cy.get('@filterName').then((name) => {
        const select = `${FORM} select[name="${name}"]`;

        // Default state: Choices shows the "- Any -" label, and the select has
        // no blank option (Choices would render a blank one as an empty item).
        cy.get(select).closest('.choices').find('.choices__list--single .choices__item')
          .should('contain.text', '- Any -');
        cy.get(select).find('option[value=""]').should('not.exist');
        cy.get(select).should('have.value', 'All');

        cy.get(select).find('option').then((options) => {
          const first = [...options].find((o) => o.value !== 'All' && o.value !== '');
          const label = first.textContent.trim();
          const value = first.value;

          cy.choicesPick(select, label);
          cy.get(select).should('have.value', value);

          // The exposed form does not autosubmit, so submit it.
          cy.get(`${FORM} input[type=submit]`).first().click();
          cy.location('search').should('contain', `${name}=${encodeURIComponent(value)}`);

          // After reload Choices renders the picked label, not "- Any -".
          cy.get(select).should('have.value', value);
          cy.get(select).closest('.choices').find('.choices__list--single .choices__item')
            .should('contain.text', label)
            .and('not.contain.text', '- Any -');
        });
      });
    });

    it('does not submit the form while typing in a Choices search box', () => {
      cy.visit(HUB);
      cy.get(`${FORM} #edit-moderation-state`).closest('.choices')
        .find('input.choices__input--cloned').as('search');
      cy.location().then((before) => {
        // force: the search input is hidden until the dropdown opens.
        cy.get('@search').type('abc', { force: true });
        // Give any (unwanted) autosubmit time to navigate.
        // eslint-disable-next-line cypress/no-unnecessary-waiting
        cy.wait(1000);
        cy.location().should((after) => {
          expect(after.href).to.eq(before.href);
        });
        cy.get('@search').should('have.value', 'abc');
      });
    });
  });

  describe('appverse_software node form', () => {
    // No existing ondemand spec edits a pre-existing appverse_software node,
    // so this creates one through the form (as appverse-software-create does),
    // edits it, and deletes it at the end.
    it('saves a picked Topics value and shows it as a chip on reopen', () => {
      const title = `Cypress Choices Software ${Date.now()}`;
      const topics = 'select[name="field_appverse_topics[]"]';

      cy.visit('/node/add/appverse_software', { failOnStatusCode: false });
      cy.get('body').then(($body) => {
        if ($body.text().includes('Page not found')) {
          cy.log('Content type not available - skipping');
          return;
        }

        cy.get('#edit-title-0-value').type(title);
        cy.get('[data-drupal-selector="edit-body-0-value"]').type('Choices.js widget test entry.');
        cy.get('[data-drupal-selector="edit-field-appverse-software-website-0-uri"]').type('https://example.com/software');
        cy.get('[data-drupal-selector="edit-field-appverse-software-doc-0-uri"]').type('https://example.com/docs');
        cy.get('#edit-field-license input[type="radio"]').first().check({ force: true });

        // The Topics select is Choices-enhanced.
        cy.get(topics).closest('.choices').should('exist');

        // Pick the first topic (new node, so none is selected yet) by label.
        cy.get(topics).find('option').then((options) => {
          const first = [...options].find((o) => o.value !== '' && o.value !== '_none');
          expect(first, 'a topic option exists').to.not.equal(undefined);
          const label = first.textContent.trim().replace(/^-+\s*/, '');
          const value = first.value;

          cy.choicesPick(topics, label);
          cy.get(topics).find(`option[value="${value}"]`).should('be.selected');
          cy.get('#edit-submit').click();
          cy.url().should('not.include', '/node/add');

          // Saving redirects to the AppVerse app page (/appverse#/<slug>),
          // not the node, so find the node in the content listing by title
          // and open its edit form from there.
          cy.visit(`/admin/content?title=${encodeURIComponent(title)}&type=appverse_software`);
          cy.contains('tr', title).find('a[href$="/edit"], a[href*="/edit?"]').first()
            .invoke('attr', 'href')
            .then((href) => cy.visit(href));
          cy.url().should('match', /\/node\/\d+\/edit/);
          cy.get(topics).find(`option[value="${value}"]`).should('be.selected');
          cy.get(topics).closest('.choices').find('.choices__list--multiple .choices__item')
            .should('contain.text', label);

          // Cleanup: delete the node created for this test.
          cy.url().then((editUrl) => {
            cy.visit(editUrl.replace(/\/edit.*$/, '/delete'));
            cy.get('#edit-submit').click();
          });
        });
      });
    });
  });
});
