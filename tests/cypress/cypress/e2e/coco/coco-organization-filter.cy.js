describe("Organization type filter", () => {
  const pills = '#edit-card-filter--2 .bef-link';
  const cards = '.views-view-grid .card';

  // Finds the first non-"Any" type that has organizations, using the pills'
  // data-url values (no hard-coded term IDs), and yields { label, value }.
  const findTypeWithResults = (urls, index = 0) => {
    const { url } = urls[index];
    return cy.request(url).then((response) => {
      if (response.body.includes('class="card')) {
        return cy.wrap(urls[index]);
      }
      expect(index + 1, 'a type with organizations exists').to.be.lessThan(urls.length);
      return findTypeWithResults(urls, index + 1);
    });
  };

  it("Renders the type pills as buttons with Any selected", () => {
    cy.visit('/organizations');
    cy.get(pills).should('have.length.greaterThan', 1);
    cy.get(pills).each(($pill) => {
      expect($pill.prop('tagName')).to.eq('BUTTON');
    });
    cy.get(pills).first()
      .should('have.class', 'bef-link--selected')
      .and('have.attr', 'aria-pressed', 'true')
      .and('contain.text', 'Any');
  });

  it("Styles the pills with their background color", () => {
    cy.visit('/organizations');
    cy.get(pills).eq(1)
      .should('not.have.css', 'background-color', 'rgba(0, 0, 0, 0)')
      .and('have.css', 'text-decoration-line', 'none');
    cy.get(pills).first()
      .should('have.class', 'bef-link--selected')
      .and('not.have.css', 'background-color', 'rgba(0, 0, 0, 0)');
  });

  it("Filters the list by type and restores it with Any", () => {
    cy.visit('/organizations');
    cy.get(cards).should('have.length.greaterThan', 0);
    cy.get(cards).its('length').as('unfilteredCount');

    cy.get(pills).then(($pills) => {
      const options = $pills.toArray().slice(1).map((el) => ({
        label: el.textContent.trim(),
        value: el.getAttribute('data-bef-value'),
        url: el.getAttribute('data-url'),
      }));
      findTypeWithResults(options).as('type');
    });

    cy.get('@type').then((type) => {
      cy.contains(pills, type.label).click();
      cy.url().should('include', `card_filter=${type.value}`);

      cy.contains(pills, type.label)
        .should('have.class', 'bef-link--selected')
        .and('have.attr', 'aria-pressed', 'true');
      cy.get(pills).first()
        .should('not.have.class', 'bef-link--selected')
        .and('have.attr', 'aria-pressed', 'false');

      // Every card shows the chosen type, so a broken filter fails here.
      cy.get(cards).should('have.length.greaterThan', 0);
      cy.get(cards).each(($card) => {
        expect($card.find('.type-outline').text()).to.contain(type.label);
      });
      cy.get('@unfilteredCount').then((unfilteredCount) => {
        cy.get(cards).its('length').should('be.at.most', unfilteredCount);
      });
    });

    cy.get(pills).first().click();
    cy.get('@type').then((type) => {
      cy.url().should('not.include', `card_filter=${type.value}`);
    });
    cy.get(pills).first()
      .should('have.class', 'bef-link--selected')
      .and('have.attr', 'aria-pressed', 'true');
    cy.get('@unfilteredCount').then((unfilteredCount) => {
      cy.get(cards).should('have.length', unfilteredCount);
    });
  });
});
