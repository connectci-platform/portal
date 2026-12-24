/**
 * Appverse review page: the reviewer's worklist.
 *
 * Each app's findings are one list with what blocks a decision first. A
 * finding that blocks every app is listed where it lives and as a reference
 * row in the other apps' lists, and a reviewer can add a finding beside the
 * row they are looking at.
 *
 * Fixtures come from fixtures/scripts/appverse-seed.php (a repo with member
 * apps and a review) and appverse-review-findings.php (a verdict per app with
 * findings). Each case starts from a fresh seed.
 */

const ADMIN_EMAIL = 'administrator@amptesting.com';
const ADMIN_PASS = 'b8QW]X9h7#5n';
const SEED_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-seed.php';
const FINDINGS_SCRIPT = '/var/www/html/tests/cypress/cypress/fixtures/scripts/appverse-review-findings.php';

// Seeds a repo with one review and its findings. Yields the review nid and
// the findings script's result: {apps: [verdict pid], findings: {rule: pid}}.
function seedReview(title, shape) {
  const apps = shape === 'multi' ? 2 : 1;
  const seedCmd = `ddev drush php:script ${SEED_SCRIPT} -- '${title}' ready_for_review ${apps} draft review < /dev/null`;
  return cy.exec(seedCmd, { timeout: 90000 }).then((res) => {
    const match = (res.stdout || '').match(/^APPVERSE_SEED_RESULT:(\{.*\})\s*$/m);
    expect(match, `seed output: ${res.stdout} ${res.stderr}`).to.not.equal(null);
    const seeded = JSON.parse(match[1]);
    const cmd = `ddev drush php:script ${FINDINGS_SCRIPT} -- ${seeded.review_nid} ${shape} < /dev/null`;
    return cy.exec(cmd, { timeout: 60000 }).then((out) => {
      const found = (out.stdout || '').match(/^APPVERSE_REVIEW_FINDINGS:(\{.*\})\s*$/m);
      expect(found, `findings output: ${out.stdout} ${out.stderr}`).to.not.equal(null);
      return { reviewNid: seeded.review_nid, ...JSON.parse(found[1]) };
    });
  });
}

describe('Appverse review worklist', () => {
  beforeEach(() => {
    cy.clearCookies();
    cy.loginUser(ADMIN_EMAIL, ADMIN_PASS);
  });

  it('orders blocking items first', () => {
    seedReview('Review Worklist Order', 'single').then((seed) => {
      const list = `#worklist-app-${seed.apps[0]}`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(list).within(() => {
        cy.contains('h3', 'Blocking').should('exist');
        cy.get(`#finding-${seed.findings['OODT-01']}`)
          .should('contain.text', 'At least Request changes');
        cy.get('.finding').then(($rows) => {
          const ids = [...$rows].map((el) => el.id);
          const at = (rule) => ids.indexOf(`finding-${seed.findings[rule]}`);
          expect(at('OODT-01'), 'OODT-01 listed').to.be.at.least(0);
          expect(at('OODT-01')).to.be.lessThan(at('QUA-03'));
          expect(at('QUA-03')).to.be.lessThan(at('QUA-01'));
        });
        // The blocking item sits under "Blocking", the others under "Findings".
        cy.contains('h3', 'Blocking').nextAll('.finding').first()
          .should('have.attr', 'id', `finding-${seed.findings['OODT-01']}`);
        cy.contains('h3', 'Findings').nextAll('.finding').first()
          .should('have.attr', 'id', `finding-${seed.findings['QUA-03']}`);
      });
    });
  });

  it('adds a finding where the reviewer is', () => {
    seedReview('Review Worklist Add', 'single').then((seed) => {
      const list = `#worklist-app-${seed.apps[0]}`;
      const summary = 'Cypress added finding about the docs';
      const near = `#finding-${seed.findings['QUA-01']}`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      // Set on the page: a full reload would lose it.
      cy.window().then((win) => { win.arvNoReload = true; });
      cy.get(near).within(() => {
        cy.contains('button', 'Add a finding here').click();
      });
      cy.get(`${list} details.add-finding`).should('have.attr', 'open');
      cy.get(`${list} select.arv-add-section`).find('option:selected').should('have.text', 'Documentation');
      cy.get(`${list} .arv-add-summary`).type(summary);
      cy.get(`${list} [name="add_finding__app-${seed.apps[0]}"]`).click();
      cy.get(list).contains('.finding', summary).as('added');
      cy.window().its('arvNoReload').should('equal', true);
      cy.get('@added').then(($row) => {
        // Focus is on the new finding.
        cy.focused().should(($el) => {
          expect($row[0].contains($el[0]) || $row[0] === $el[0], 'focus in the new finding').to.equal(true);
        });
        // The rule followed the section: a documentation finding, which
        // blocks nothing, not the first rule of all (STR-01, a gate).
        cy.wrap($row).find('.rule').should('have.text', 'QUA-01');
        cy.wrap($row).prevAll('h3.arv-worklist__heading').first().should('have.text', 'Findings');
        // The confirmation is seen as well as announced.
        cy.wrap($row).find('.arv-saved').should('have.text', 'Finding added.').and('have.attr', 'aria-hidden', 'true');
      });
      // The add form is back where it was, open and empty.
      cy.get(near).next('details.add-finding').should('have.attr', 'open');
      cy.get(`${list} .arv-add-summary`).should('have.value', '');
    });
  });

  it('saves a severity change in place', () => {
    seedReview('Review Worklist Severity', 'single').then((seed) => {
      const pid = seed.findings['OODT-01'];
      const row = `#finding-${pid}`;
      const list = `#worklist-app-${seed.apps[0]}`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.location('href').then((url) => {
        cy.window().then((win) => { win.arvNoReload = true; });
        cy.get(row).find('.expand-hint').click();
        cy.get(row).find(`select[name="override[${pid}][severity]"]`).select('low');
        cy.get(row).find(`textarea[name="prose[${pid}]"]`).type('Only reachable by the reviewer.');
        cy.get(row).find('[name^="save_finding__"]').click();
        cy.get(row).find('.arv-saved').should('have.text', 'Saved.');
        // No reload: same address, and what the page held before is still there.
        cy.window().its('arvNoReload').should('equal', true);
        cy.location('href').should('equal', url);
        // The finding no longer blocks, so it is not under "Blocking".
        cy.get(list).contains('h3', 'Blocking').should('not.exist');
        cy.get(`${list} ${row}`).prevAll('h3.arv-worklist__heading').first().should('have.text', 'Findings');
        // With nothing blocking, the sidebar offers Accept.
        cy.get(`select[name="conclusion[${seed.apps[0]}]"] option[value="accept"]`).should('exist');
      });
    });
  });

  it('keeps what was typed elsewhere when a finding saves', () => {
    seedReview('Review Worklist Save', 'single').then((seed) => {
      const row = `#finding-${seed.findings['QUA-01']}`;
      const letter = 'Thanks for submitting, a few things to fix.';
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.window().then((win) => { win.arvNoReload = true; });
      // Half-typed elsewhere: the letter, the repo's add form, an open fold.
      cy.get('textarea[name="response"]').type(letter);
      cy.get('#fold-repo-add summary').click();
      cy.get('#fold-repo-add .arv-add-summary').type('half typed');
      cy.get(`#fold-app-${seed.apps[0]}-passed > summary`).click();
      cy.get(row).find('.expand-hint').click();
      cy.get(row).find('textarea[name^="prose["]').type('Please document the setup steps.');
      // A second finding's box is open too, and stays open.
      const second = `#finding-${seed.findings['OODT-01']}`;
      cy.get(second).find('.expand-hint').click();
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get(row).find('.finding-note').should('contain.text', 'Please document the setup steps.');
      // Seen as well as announced.
      cy.get(row).find('.arv-saved').should('have.text', 'Saved.').and('have.attr', 'aria-hidden', 'true');
      cy.window().its('arvNoReload').should('equal', true);
      cy.get('#arv-review-form').should('not.have.attr', 'aria-busy');
      cy.get('#fold-repo-add').should('have.attr', 'open');
      cy.get('#fold-repo-add .arv-add-summary').should('have.value', 'half typed');
      cy.get(`#fold-app-${seed.apps[0]}-passed`).should('have.attr', 'open');
      cy.get('textarea[name="response"]').should('have.value', letter);
      // The saved finding's box is closed and focus is on its Edit control;
      // the other open box stays open.
      cy.get(row).find('.fnote').should('have.class', 'collapsed');
      cy.focused().should('have.class', 'expand-hint').closest(row).should('exist');
      cy.get(second).find('.fnote').should('not.have.class', 'collapsed');
      // The letter was saved with the finding.
      cy.reload();
      cy.get('textarea[name="response"]').should('have.value', letter);
    });
  });

  it('locks the rest of the page while a save is out', () => {
    seedReview('Review Worklist Lock', 'single').then((seed) => {
      const row = `#finding-${seed.findings['QUA-01']}`;
      const other = `#finding-${seed.findings['OODT-01']}`;
      cy.intercept('POST', '**/appverse/review/*?ajax_form=1*', (req) => {
        req.on('response', (res) => { res.setDelay(1500); });
      }).as('save');
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(row).find('.expand-hint').click();
      cy.get(row).find('textarea[name^="prose["]').type('Please document the setup steps.');
      cy.get(other).find('.expand-hint').click();
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get(other).find('[name^="save_finding__"]').should('be.disabled');
      cy.get('#arv-review-form').should('have.attr', 'aria-busy', 'true');
      cy.wait('@save');
      cy.get(row).find('.arv-saved').should('have.text', 'Saved.');
      cy.get(other).find('[name^="save_finding__"]').should('not.be.disabled');
    });
  });

  it('shows the error in place', () => {
    seedReview('Review Worklist Error', 'single').then((seed) => {
      const pid = seed.findings['OODT-01'];
      const row = `#finding-${pid}`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.window().then((win) => { win.arvNoReload = true; });
      cy.get(row).find('.expand-hint').click();
      cy.get(row).find(`select[name="override[${pid}][severity]"]`).select('low');
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get('#arv-review-form .alert-danger, #arv-review-form .messages--error')
        .should('contain.text', 'Add a note saying why');
      cy.window().its('arvNoReload').should('equal', true);
      // The announcement speaks the error, so the inserted message is not an alert too.
      cy.get('#arv-review-form .alert-danger, #arv-review-form .messages--error').should('exist');
      cy.get('#arv-review-form [role="alert"]').should('not.exist');
      // The box stays open on the field to fix, and the error is in the row.
      cy.get(row).find('.fnote').should('not.have.class', 'collapsed');
      cy.get(row).find(`textarea[name="prose[${pid}]"]`).should('have.attr', 'aria-invalid', 'true');
      cy.get(row).contains('Add a note saying why').should('be.visible');
      cy.focused().should('have.attr', 'name', `prose[${pid}]`);
      cy.focused().closest(row).should('exist');
    });
  });

  it('shows an error inside a closed fold', () => {
    seedReview('Review Worklist Fold', 'single').then((seed) => {
      const pid = seed.findings['QUA-04'];
      const fold = `#fold-app-${seed.apps[0]}-dismissed`;
      const other = `#finding-${seed.findings['QUA-01']}`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(`${fold} summary`).click();
      cy.get(`${fold} #finding-${pid} .expand-hint`).click();
      cy.get(`${fold} select[name="override[${pid}][severity]"]`).select('medium');
      // The dismissal's own note is cleared, so the change has no note.
      cy.get(`${fold} textarea[name="prose[${pid}]"]`).clear();
      // The fold is closed again with the unsaved change inside it.
      cy.get(`${fold} summary`).click();
      cy.get(fold).should('not.have.attr', 'open');
      cy.get(other).find('.expand-hint').click();
      cy.get(other).find('textarea[name^="prose["]').type('A note on another finding.');
      cy.get(other).find('[name^="save_finding__"]').click();
      // Nothing was saved: the fold is open and its error is showing.
      cy.get(fold).should('have.attr', 'open');
      cy.get(`${fold} #finding-${pid}`).contains('Add a note saying why').should('be.visible');
      cy.get(other).find('.finding-note').should('not.exist');
      // Focus goes to the error that blocked the save, inside QUA-04's finding.
      cy.focused().closest(`#finding-${pid}`).should('exist');
    });
  });

  it('deletes a finding it added, in place', () => {
    seedReview('Review Worklist Delete', 'single').then((seed) => {
      const list = `#worklist-app-${seed.apps[0]}`;
      const summary = 'Cypress finding to delete';
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(`#fold-app-${seed.apps[0]}-add summary`).click();
      cy.get(`${list} .arv-add-summary`).type(summary);
      cy.get(`${list} [name="add_finding__app-${seed.apps[0]}"]`).click();
      cy.get(list).contains('.finding', summary).then(($row) => {
        const id = $row.attr('id');
        cy.get(`#${id} .expand-hint`).click();
        cy.get(`#${id} [name^="delete_finding__"]`).click();
        cy.get(`#${id}`).should('not.exist');
        cy.get(list).find('.arv-saved').should('have.text', 'Finding deleted.');
      });
      cy.focused().closest(`#fold-app-${seed.apps[0]}-add`).should('exist');
    });
  });

  it('lists an every-app blocker in each app', () => {
    seedReview('Review Worklist Multi', 'multi').then((seed) => {
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(`#worklist-app-${seed.apps[1]}`).within(() => {
        // The row links to the finding and says it blocks every app.
        cy.get(`a[href="#finding-${seed.findings['OODT-01']}"]`)
          .should('have.length', 1)
          .parents('.finding--reference').should('contain.text', 'Blocks every app');
      });
    });
  });

  // The text of a duplicate check's line, without its Change button and
  // with its whitespace collapsed, so the copy can be compared exactly.
  function lineText($line) {
    const clone = $line.clone();
    clone.find('button').remove();
    return clone.text().replace(/\s+/g, ' ').trim();
  }

  it('confirms the duplicate check in one click', () => {
    seedReview('Review Worklist Confirm', 'single').then((seed) => {
      const pid = seed.apps[0];
      const slot = `#duplicate-${pid}`;
      const finding = seed.findings['OODT-01'];
      const row = `#finding-${finding}`;
      const line = `Assigned software: ${seed.software}. No other published app implements it.`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.window().then((win) => { win.arvNoReload = true; });
      // The app's software has no other published app, so the slot says so
      // and offers Confirm. The check is not a worklist item.
      cy.get(slot).find('.duplicate-line').then(($l) => {
        expect(lineText($l)).to.equal(`Duplicate check: ${line}`);
      });
      cy.get(slot).find(`[name="confirm_duplicate__${pid}"]`).should('exist');
      cy.get(`#worklist-app-${pid} .finding--duplicate`).should('not.exist');
      // Lower the only floor so Accept is possible.
      cy.get(row).find('.expand-hint').click();
      cy.get(row).find(`select[name="override[${finding}][severity]"]`).select('low');
      cy.get(row).find(`textarea[name="prose[${finding}]"]`).type('Only reachable by the reviewer.');
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get(row).find('.arv-saved').should('have.text', 'Saved.');
      // One click records "No other app" with the line as its rationale.
      cy.get(slot).find(`[name="confirm_duplicate__${pid}"]`).click();
      cy.get(slot).find('.duplicate-line').should(($l) => {
        expect(lineText($l)).to.equal('Duplicate check: No other app for this software');
      });
      cy.get(slot).find('.finding-note').then(($n) => {
        expect($n.text().replace(/\s+/g, ' ').trim()).to.equal(`Rationale Confirmed: ${line}`);
      });
      // The rationale already says what the check found, so the basis line
      // is not repeated, and Confirm is gone.
      cy.get(slot).find('.duplicate-basis').should('not.exist');
      cy.get(slot).find(`[name="confirm_duplicate__${pid}"]`).should('not.exist');
      cy.get(slot).find(`input[name="duplicate[${pid}][outcome]"][value="none"]`).should('be.checked');
      cy.window().its('arvNoReload').should('equal', true);
      // Accepting the app with its check recorded is allowed to send.
      cy.get(`select[name="conclusion[${pid}]"]`).select('accept');
      cy.get('textarea[name="response"]').type('Thanks, this is accepted as is.');
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview and send');
      cy.get('#arv-send-reason').should('not.be.visible');
      // The button was labelled Preview when Confirm saved; it still works
      // under the label it has now.
      cy.get('input[name="preview_decision"]').click();
      cy.get('.arv-email__body').should('contain.text', 'Thanks, this is accepted as is.');
      cy.get('.arv-page input[type="submit"]').invoke('val').should('match', /^Accept, publish and send to /);
    });
  });

  it('lists what is left before sending, and previews the email meanwhile (D8-3193, D8-3213)', () => {
    seedReview('Review Worklist Checklist', 'multi').then((seed) => {
      const [first, second] = seed.apps;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get('input[name="preview_email"]').should('not.exist');
      cy.get('input[name="preview_decision"]').should('be.disabled').and('have.value', 'Preview');
      // The finding holds every app to Request changes until it is lowered.
      const finding = seed.findings['OODT-01'];
      const row = `#finding-${finding}`;
      cy.get(row).find('.expand-hint').click();
      cy.get(row).find(`select[name="override[${finding}][severity]"]`).select('low');
      cy.get(row).find(`textarea[name="prose[${finding}]"]`).type('Only reachable by the reviewer.');
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get(row).find('.arv-saved').should('have.text', 'Saved.');
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(`select[name="conclusion[${first}]"]`).select('request_changes');
      cy.get(`select[name="conclusion[${second}]"]`).select('accept_with_suggestions');
      cy.get('input[name="preview_decision"]').should('not.be.disabled').and('have.value', 'Preview');
      cy.get('#arv-send-reason').should('be.visible').find('li').should('have.length', 2);
      cy.get('textarea[name="response"]').type('Two things to fix.');
      cy.get('#arv-send-reason li').should('have.length', 1).and('contain.text', 'Record the duplicate check for');
      cy.get('.arv-send-status').should('have.text', '1 thing left before you can send.');
      // With something left, the button opens a preview that cannot send.
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview').click();
      cy.get('.arv-email__body').should('contain.text', 'Two things to fix.');
      cy.get('.arv-preview-missing').should('contain.text', 'Record the duplicate check for');
      cy.get('.arv-page input[type="submit"]').should('not.exist');
      cy.contains('a', 'Back to the review').click();
      cy.get('#arv-send-reason li').should('have.length', 1).and('contain.text', 'Record the duplicate check for');
      // The item goes to the check.
      cy.get('#arv-send-reason a').click();
      cy.focused().should('have.attr', 'name', `duplicate[${second}][outcome]`);
      cy.get(`input[name="duplicate[${second}][outcome]"][value="distinct"]`).check();
      cy.get('#arv-send-reason li').should('have.length', 1).and('contain.text', 'Write the rationale');
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview');
      cy.get(`textarea[name="duplicate[${second}][note]"]`).type('Uses containers instead of modules.');
      cy.get('#arv-send-reason').should('not.be.visible');
      cy.get('.arv-send-status').should('have.text', 'Nothing is left. You can send the decision.');
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview and send');

      // With nothing left, the same button's page can send, and its button
      // is named for the decisions.
      cy.get('input[name="preview_decision"]').click();
      cy.get('.arv-email__body').should('contain.text', 'Two things to fix.');
      cy.get('.arv-page input[type="submit"]').invoke('val')
        .should('match', /^Send decisions \(1 accepted with suggestions, 1 changes requested\) to /);
      cy.contains('a', 'Back to the review').click();
      cy.get(`textarea[name="duplicate[${second}][note]"]`).should('have.value', 'Uses containers instead of modules.');
    });
  });

  it('takes the reviewer\'s result for a required check that was not run (D8-2998)', () => {
    seedReview('Review Worklist Unchecked', 'unchecked').then((seed) => {
      const pid = seed.apps[0];
      const finding = seed.findings['STR-01'];
      const row = `#finding-${finding}`;
      const left = 'Check README substantive yourself';
      const open = () => cy.get(row).find('.expand-hint').click();
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(`#duplicate-${pid}`).find(`[name="confirm_duplicate__${pid}"]`).click();
      cy.get(`#duplicate-${pid}`).should('contain.text', 'No other app for this software');
      cy.get(`select[name="conclusion[${pid}]"]`).select('accept');
      cy.get('textarea[name="response"]').type('Thanks, this is accepted.');
      cy.get('#arv-send-reason li').should('have.length', 1).and('contain.text', left);
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview');

      // A result needs its note.
      open();
      cy.get(row).find(`input[name="gate_result[${finding}]"][value="pass"]`).check();
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get(row).find(`textarea[name="prose[${finding}]"]`).should('have.attr', 'aria-invalid', 'true');
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview');

      cy.get(row).find(`textarea[name="prose[${finding}]"]`).type('Covers install and configuration.');
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get(row).find('.arv-saved').should('have.text', 'Saved.');
      cy.get('#arv-send-reason').should('not.be.visible');
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview and send');

      // It can be changed, and Failed takes Accept away.
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(row).should('contain.text', 'Passed by');
      cy.get(`select[name="conclusion[${pid}]"] option[value="accept"]`).should('exist');
      // A passed check is listed in the closed Passed checks fold.
      cy.get(row).parents('details').invoke('attr', 'open', '');
      open();
      cy.get(row).find(`input[name="gate_result[${finding}]"][value="fail"]`).check();
      cy.get('#arv-send-reason li').should('have.length', 1).and('contain.text', 'README substantive failed');
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview');
      cy.get(row).find('.finding-cancel').click();
      cy.get('input[name="preview_decision"]').should('have.value', 'Preview and send');
      open();
      cy.get(row).find(`input[name="gate_result[${finding}]"][value="fail"]`).check();
      cy.get(row).find('[name^="save_finding__"]').click();
      cy.get(row).find('.arv-saved').should('have.text', 'Saved.');
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(row).should('contain.text', 'Failed by');
      cy.get(`select[name="conclusion[${pid}]"] option[value="accept"]`).should('not.exist');
      cy.get(`select[name="conclusion[${pid}]"] option[value="request_changes"]`).should('exist');
    });
  });

  it('asks for a reason when other apps exist', () => {
    seedReview('Review Worklist Compare', 'multi').then((seed) => {
      const pid = seed.apps[1];
      const list = `#worklist-app-${pid}`;
      const item = `${list} #duplicate-${pid}`;
      const line = `Duplicate check: Assigned software: ${seed.software}. 1 other published app implements it:`;
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      // Another published app implements app 2's software, so its check is
      // a worklist item that links the other app.
      cy.get(item).should('have.class', 'finding--duplicate');
      cy.get(item).find('.duplicate-line').then(($l) => {
        expect(lineText($l)).to.equal(line);
      });
      // Domain Access may put the site's host on either URL, so the paths
      // are compared.
      const path = (url) => url.replace(/^https?:\/\/[^/]+/, '');
      cy.get(item).find('.duplicate-apps a')
        .should('have.length', 1)
        .and('have.text', seed.other_app.title)
        .and('have.attr', 'href')
        .then((href) => {
          expect(path(href)).to.equal(path(seed.other_app.url));
        });
      // "No other app" with no rationale is refused.
      cy.get(item).find(`input[name="duplicate[${pid}][outcome]"][value="none"]`).check();
      cy.get('input[value="Save draft"]').click();
      cy.get(item).contains('Give the rationale for the duplicate check').should('be.visible');
      cy.get(item).find(`textarea[name="duplicate[${pid}][note]"]`).should('have.attr', 'aria-invalid', 'true');
      // Nothing was stored: a fresh page has no outcome, and the item is
      // still in the list.
      cy.visit(`/appverse/review/${seed.reviewNid}`);
      cy.get(item).find(`input[name="duplicate[${pid}][outcome]"]`).should('have.length', 3).and('not.be.checked');
      cy.get(item).find('.duplicate-line').then(($l) => {
        expect(lineText($l)).to.equal(line);
      });
    });
  });
});
