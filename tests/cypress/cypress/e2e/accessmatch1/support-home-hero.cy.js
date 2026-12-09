/*
    Checks the hero search on the ACCESS Support homepage (/support-home): the
    Ask form attributes, empty-submit behavior, that submitting the form or
    clicking a suggested-prompt chip fires a "qa-bot:ask" event with the
    question (opening the on-page chat widget) instead of navigating, that
    nothing in the hero links or submits to the full-page assistant, and that
    the floating ACCESS Assistant opens with the submitted question as the
    visitor's message. Also checks that the "Open a help ticket" link points
    to /help-ticket.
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

  it("Should have a required q input", () => {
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
      cy.get(".homepage-hero__prompts button")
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

  // The floating ACCESS Assistant renders inside a shadow root on #qa-bot.
  // It only mounts when the page carries the QA bot API key, which CI does not
  // have, so the test adds a placeholder key to the page's drupalSettings. The
  // answer is stubbed so the test never queries the live assistant.
  it(
    "Should open the assistant with the typed question as the visitor's message",
    { includeShadowDom: true },
    () => {
      const question = "What is an allocation?";
      const settingsScript =
        /(<script type="application\/json" data-drupal-selector="drupal-settings-json">)([\s\S]*?)(<\/script>)/;

      cy.intercept("GET", "/support-home", (req) => {
        // A cached page would skip the rewrite below.
        delete req.headers["if-none-match"];
        delete req.headers["if-modified-since"];
        req.continue((res) => {
          res.body = res.body.replace(settingsScript, (all, open, json, close) => {
            const settings = JSON.parse(json);
            settings.access = { ...settings.access, qaApiKey: "cypress-key" };
            return open + JSON.stringify(settings) + close;
          });
        });
      }).as("page");
      cy.intercept("POST", /qa-bot-proxy|\/api\/v1\/query|\/access\/chat/, {
        statusCode: 200,
        body: { response: "Stubbed answer." },
      }).as("query");

      // TEMP diagnostics for CI: remove once the test passes there.
      cy.visit("/support-home", {
        onBeforeLoad(win) {
          win.__errs = [];
          const error = win.console.error;
          const warn = win.console.warn;
          win.console.error = (...a) => { win.__errs.push("E " + a.map(String).join(" ").slice(0, 300)); error.apply(win.console, a); };
          win.console.warn = (...a) => { win.__errs.push("W " + a.map(String).join(" ").slice(0, 300)); warn.apply(win.console, a); };
          win.addEventListener("error", (e) => win.__errs.push("ERR " + e.message + " " + (e.filename || "")));
          win.addEventListener("unhandledrejection", (e) => win.__errs.push("REJ " + String(e.reason).slice(0, 300)));
        },
      });
      cy.wait("@page");
      cy.wait(10000);
      cy.window().then((win) => {
        const t = win.document.getElementById("qa-bot");
        const hosts = t ? [...t.querySelectorAll("*")].filter((e) => e.shadowRoot) : [];
        const root = hosts[0] && hosts[0].shadowRoot;
        cy.task("log", "DIAG " + JSON.stringify({
          target: !!t,
          init: t && t.getAttribute("data-initialized"),
          children: t && t.children.length,
          hosts: hosts.length,
          rootLen: root ? root.innerHTML.length : -1,
          launcher: root ? !!root.querySelector(".rcb-toggle-button") : null,
          key: win.drupalSettings && win.drupalSettings.access && win.drupalSettings.access.qaApiKey,
          header: (win.document.getElementById("header") || {}).childElementCount,
          scripts: [...win.document.scripts].map((x) => x.src).filter((x) => /headerfooter|homepage-hero/.test(x)),
          errs: win.__errs,
        }));
      });
      cy.get(".homepage-hero__search[data-once~='homepage-hero-ask']").should(
        "exist",
      );

      // A selector cannot reach across the shadow boundary in one step, so
      // start from the host and find inside it.
      const inBot = (selector, options) =>
        cy.get("#qa-bot").find(selector, options);

      // The widget loads from a CDN after the page; wait for its launcher.
      inBot(".rcb-toggle-button", { timeout: 30000 }).should("exist");
      inBot(".rcb-window-open").should("not.exist");

      cy.get(".homepage-hero__search input[name='q']").type(question);
      cy.get(".homepage-hero__search button[type='submit']").click();

      inBot(".rcb-window-open", { timeout: 10000 }).should("exist");
      inBot(".rcb-user-message")
        .should("have.length", 1)
        .and("contain.text", question);
      cy.get("@query.all").should("have.length", 1);
    },
  );

  // The documentation is still in Confluence; the link is a block setting.
  it("Should link Search the documentation to the configured URL", () => {
    cy.get(".homepage-hero__browse a")
      .should("have.attr", "href")
      .and("match", /^https:\/\/access-ci\.atlassian\.net\/wiki\//);
  });

  it("Should say so when the assistant cannot take the question", () => {
    cy.get(".homepage-hero__notice").should("not.be.visible");

    cy.window().then((win) => {
      win.dispatchEvent(new win.CustomEvent("qa-bot:ask-failed"));
    });

    cy.get(".homepage-hero__notice")
      .should("be.visible")
      .and("contain.text", "couldn't take your question");
  });

  // The full-page assistant is not approved yet, so nothing in the hero may
  // link or submit to it, with or without JavaScript.
  it("Should not link or submit to the full-page assistant", () => {
    cy.get(".homepage-hero__search").should("not.have.attr", "action");
    cy.get(".homepage-hero__prompts button")
      .should("have.length.at.least", 1)
      .each(($button) => {
        expect($button.attr("type")).to.eq("button");
      });
    cy.get(".homepage-hero__prompts a").should("not.exist");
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
