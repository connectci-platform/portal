/*
    Checks the hero search on the ACCESS Support homepage (/support-home): the
    Ask form attributes, empty-submit behavior, that submitting the form or
    clicking a suggested-prompt chip fires a "qa-bot:ask" event with the
    question (opening the on-page chat widget) instead of navigating, and that
    the form and chips keep their no-JavaScript fallback (GET to the configured
    URL with the question as q). Also checks that the "Open a help ticket" link
    points to /help-ticket.
*/
describe("Support homepage hero", () => {
  // Records every qa-bot:ask event on the page under test into
  // window.__askEvents (an array of event.detail objects).
  const recordAskEvents = () => {
    cy.window().then((win) => {
      win.__askEvents = [];
      win.addEventListener("qa-bot:ask", (event) => {
        win.__askEvents.push(event.detail);
      });
    });
  };

  const askEvents = () => cy.window().its("__askEvents");

  beforeEach(() => {
    cy.visit("/support-home");
    // The behavior attaches on DOMContentLoaded; wait for it via the page
    // marker it leaves on processed elements rather than a fixed delay.
    cy.get(".homepage-hero__search[data-once~='homepage-hero-ask']").should(
      "exist",
    );
    recordAskEvents();
  });

  it("Should have a required q input and submit with GET", () => {
    cy.get(".homepage-hero__search").should("have.attr", "method", "get");
    cy.get(".homepage-hero__search input[name='q']")
      .should("have.attr", "required")
      .and("not.be.undefined");
    cy.get(".homepage-hero__search input[name='q']").should(
      "have.attr",
      "maxlength",
      "500",
    );
  });

  it("Should do nothing when Ask is clicked with an empty box", () => {
    // /support-home may redirect (e.g. to / when it is the front page), so
    // compare against wherever the visit landed.
    cy.location("pathname").then((pathname) => {
      cy.get(".homepage-hero__search input[name='q']").should("have.value", "");
      cy.get(".homepage-hero__search button[type='submit']").click();
      cy.location("pathname").should("eq", pathname);
      cy.location("search").should("eq", "");
      askEvents().should("have.length", 0);
    });
  });

  it("Should fire qa-bot:ask with the typed question and not navigate", () => {
    const question = "What is an allocation? Cost & time";

    cy.location("pathname").then((pathname) => {
      cy.get(".homepage-hero__search input[name='q']").type(question);
      cy.get(".homepage-hero__search button[type='submit']").click();

      askEvents().should("have.length", 1);
      askEvents().its(0).its("question").should("eq", question);
      cy.location("pathname").should("eq", pathname);
      cy.location("search").should("eq", "");
    });
  });

  it("Should fire no event when only whitespace is submitted", () => {
    cy.location("pathname").then((pathname) => {
      cy.get(".homepage-hero__search input[name='q']").type("   {enter}");
      cy.location("pathname").should("eq", pathname);
      cy.location("search").should("eq", "");
      askEvents().should("have.length", 0);
    });
  });

  it("Should link Open a help ticket to /help-ticket", () => {
    cy.get(".homepage-hero__help")
      .contains("a", "Open a help ticket")
      .should("have.attr", "href", "/help-ticket");
  });

  it("Should fire qa-bot:ask with the chip's question when a prompt is clicked", () => {
    cy.location("pathname").then((pathname) => {
      cy.get(".homepage-hero__prompts a")
        .should("have.length.at.least", 1)
        .each(($a, index) => {
          const question = $a.text().trim();
          expect($a.attr("data-qa-question")).to.eq(question);

          cy.wrap($a).click();

          askEvents().should("have.length", index + 1);
          askEvents().its(index).its("question").should("eq", question);
          cy.location("pathname").should("eq", pathname);
          cy.location("search").should("eq", "");
        });
    });
  });

  it("Should keep the no-JavaScript fallback on the form and chips", () => {
    cy.get(".homepage-hero__search")
      .should("have.attr", "method", "get")
      .invoke("attr", "action")
      .then((action) => {
        const actionUrl = new URL(action);

        cy.get(".homepage-hero__search input[name='q']")
          .should("have.attr", "required")
          .and("not.be.undefined");

        cy.get(".homepage-hero__prompts a")
          .should("have.length.at.least", 1)
          .each(($a) => {
            const url = new URL($a.attr("href"), actionUrl);
            expect(url.origin + url.pathname).to.eq(
              actionUrl.origin + actionUrl.pathname,
            );
            expect(url.searchParams.get("q")).to.eq($a.text().trim());
            expect($a.attr("target")).to.be.undefined;
          });
      });
  });
});

/*
    Checks the breadcrumb on the Support front page: the home icon links to the
    top ACCESS site, followed by the "Support" segment for this site's homepage.
*/
describe("Support front page breadcrumb", () => {
  it("Should show the ACCESS Home link followed by Support", () => {
    cy.visit("/");

    cy.get("nav.breadcrumb").should("exist");
    cy.get("nav.breadcrumb li.home a").should(
      "have.attr",
      "href",
      "https://access-ci.org/",
    );
    cy.get("nav.breadcrumb ol > li").should("have.length", 2);
    cy.get("nav.breadcrumb ol > li")
      .eq(1)
      .invoke("text")
      .should("match", /^\s*Support\s*$/);
  });
});
