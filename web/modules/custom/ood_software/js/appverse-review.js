/**
 * @file
 * Review page: per-finding note boxes, the per-axis override box, and the
 * worklists' add forms. Everything is plain markup that works without JS (all
 * boxes open, each add form at the end of its list); JS only collapses and
 * moves.
 *
 * A finding's Save, Add and Delete post over AJAX and replace the whole form
 * (#arv-review-form). What the reviewer had open is recorded when one is
 * pressed and put back on the new form, and while the request is out the
 * text fields are read-only, so nothing typed meanwhile is lost.
 */
(function (Drupal, once) {
  'use strict';

  const WRAPPER = 'arv-review-form';
  const ERROR = '.error, [aria-invalid="true"]';

  // What was open when a save was pressed, for the form that replaces it.
  let pending = null;
  // The findings whose edit box the arv-note behavior opens on this attach.
  let reopen = new Set();

  /**
   * The open folds and edit boxes, and where a moved add form sits.
   *
   * @param {HTMLElement} wrapper
   *   The form's wrapper.
   * @param {HTMLElement} [pressed]
   *   The button pressed. A duplicate check it confirms closes again.
   *
   * @return {object}
   *   The state, by element id.
   */
  function record(wrapper, pressed) {
    const state = { folds: [], boxes: [], after: {} };
    wrapper.querySelectorAll('details[id^="fold-"]').forEach((fold) => {
      if (fold.open) {
        state.folds.push(fold.id);
      }
      // Moved by "Add a finding here": put back after the same row.
      if (fold.dataset.arvAfter) {
        state.after[fold.id] = fold.dataset.arvAfter;
      }
    });
    wrapper.querySelectorAll('.finding[id]').forEach((finding) => {
      const box = finding.querySelector('.fnote');
      if (box && !box.classList.contains('collapsed')) {
        state.boxes.push(finding.id);
      }
    });
    // A duplicate check opened with Change.
    wrapper.querySelectorAll('.duplicate-check-block[id]').forEach((block) => {
      const fields = block.querySelector('[data-duplicate-toggle]');
      if (fields && !fields.classList.contains('collapsed') && !(pressed && block.contains(pressed))) {
        state.boxes.push(block.id);
      }
    });
    return state;
  }

  /**
   * Puts the recorded state back on the form that replaced it.
   *
   * @param {object} state
   *   From record().
   */
  function restore(state) {
    Object.keys(state.after).forEach((id) => {
      const fold = document.getElementById(id);
      const row = document.getElementById(state.after[id]);
      if (fold && row) {
        row.after(fold);
        fold.dataset.arvAfter = row.id;
      }
    });
    state.folds.forEach((id) => {
      const fold = document.getElementById(id);
      if (fold) {
        fold.open = true;
      }
    });
    reopen = new Set(state.boxes);
  }

  /**
   * Marks the form busy and its text read-only while a save is out.
   *
   * @param {HTMLElement} wrapper
   *   The form's wrapper.
   * @param {boolean} busy
   *   Whether a save is in flight.
   */
  function lock(wrapper, busy) {
    if (busy) {
      wrapper.setAttribute('aria-busy', 'true');
    }
    else {
      wrapper.removeAttribute('aria-busy');
    }
    wrapper.querySelectorAll('input[type="text"], textarea').forEach((field) => {
      if (busy && !field.readOnly) {
        field.readOnly = true;
        field.dataset.arvLocked = 'true';
      }
      else if (!busy && field.dataset.arvLocked) {
        field.readOnly = false;
        delete field.dataset.arvLocked;
      }
    });
    // Nothing else can be pressed or changed while the save is out. The
    // request is serialized before beforeSend runs, so disabling here does
    // not drop any value, and the pressed button travels as extra data.
    wrapper.querySelectorAll('select, input[type="checkbox"], input[type="radio"], input[type="submit"], button[type="submit"]').forEach((control) => {
      if (busy && !control.disabled) {
        control.disabled = true;
        control.dataset.arvDisabled = 'true';
      }
      else if (!busy && control.dataset.arvDisabled) {
        control.disabled = false;
        delete control.dataset.arvDisabled;
      }
    });
  }

  /**
   * Hooks Drupal's AJAX for the form's own buttons, once per page.
   */
  function hookAjax() {
    if (!Drupal.Ajax || Drupal.Ajax.prototype.arvHooked) {
      return;
    }
    const proto = Drupal.Ajax.prototype;
    const { beforeSend, success, error } = proto;
    proto.arvHooked = true;
    proto.beforeSend = function arvBeforeSend(...args) {
      const wrapper = this.element && this.element.closest ? this.element.closest(`#${WRAPPER}`) : null;
      if (wrapper) {
        pending = record(wrapper, this.element);
        lock(wrapper, true);
        this.arvWrapper = wrapper;
      }
      return beforeSend.apply(this, args);
    };
    proto.success = function arvSuccess(...args) {
      const result = success.apply(this, args);
      if (this.arvWrapper) {
        const old = this.arvWrapper;
        this.arvWrapper = null;
        // The form is normally replaced; if it was not, unlock it.
        const done = () => {
          lock(old, false);
          pending = null;
        };
        Promise.resolve(result).then(done, done);
      }
      return result;
    };
    proto.error = function arvError(...args) {
      if (this.arvWrapper) {
        lock(this.arvWrapper, false);
        this.arvWrapper = null;
        pending = null;
      }
      return error.apply(this, args);
    };
  }

  /**
   * Keeps the reviewer's editing claim alive while the page is open (D8-3094).
   *
   * The server gives the settings only to the reviewer who holds the claim.
   * The page pings every minute while it is visible, and once when it comes
   * back to the foreground, since a hidden tab's timers are throttled and
   * the claim may have lapsed meanwhile. A ping that finds someone else
   * holding the review stops the pings and warns, above the form so a save
   * that replaces the form does not remove the warning. Closing the page
   * gives the claim up, but not when the page goes away because the form was
   * submitted: that page comes straight back, and the decision's confirm page
   * is still the reviewer's work.
   *
   * @param {object} config
   *   drupalSettings.oodReviewClaim: heartbeatUrl, releaseUrl, interval.
   */
  function keepClaim(config) {
    let stopped = false;
    let submitting = false;
    let timer = null;

    function stop() {
      stopped = true;
      if (timer !== null) {
        window.clearInterval(timer);
        timer = null;
      }
    }

    function lost(name) {
      stop();
      const wrapper = document.getElementById(WRAPPER);
      if (!wrapper || document.getElementById('arv-claim-lost')) {
        return;
      }
      const alert = document.createElement('div');
      alert.id = 'arv-claim-lost';
      alert.className = 'arv-claim-lost';
      alert.setAttribute('role', 'alert');
      alert.setAttribute('aria-live', 'assertive');
      // Drupal.t() escapes the @name placeholder, so this is safe as HTML.
      alert.innerHTML = Drupal.t('@name took over editing. Your changes will not be saved; copy anything you need, then reload.', {
        '@name': name || Drupal.t('Another reviewer'),
      });
      wrapper.parentNode.insertBefore(alert, wrapper);
    }

    function beat() {
      if (stopped) {
        return;
      }
      fetch(config.heartbeatUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      })
        .then((response) => (response.ok ? response.json() : null))
        .then((data) => {
          if (data && data.held === false) {
            lost(data.name);
          }
        })
        .catch(() => {
          // A missed ping is not a lost claim: the next one tries again.
        });
    }

    timer = window.setInterval(() => {
      if (document.visibilityState === 'visible') {
        beat();
      }
    }, config.interval * 1000);
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') {
        beat();
      }
    });
    // A page restored from the back/forward cache missed its pings.
    window.addEventListener('pageshow', (event) => {
      if (event.persisted) {
        beat();
      }
    });
    // A real submit navigates away; an AJAX save raises no submit event.
    document.addEventListener('submit', (event) => {
      if (event.target && event.target.querySelector && event.target.querySelector(`#${WRAPPER}`)) {
        submitting = true;
      }
      else if (event.target && event.target.closest && event.target.closest(`#${WRAPPER}`)) {
        submitting = true;
      }
    }, true);
    window.addEventListener('pagehide', () => {
      if (!stopped && !submitting && navigator.sendBeacon) {
        navigator.sendBeacon(config.releaseUrl);
      }
    });
  }

  Drupal.behaviors.appverseReview = {
    attach(context) {
      hookAjax();
      // The form a save replaced: open what was open.
      const wrapper = context.id === WRAPPER ? context : (context.querySelector && context.querySelector(`#${WRAPPER}`));
      reopen = new Set();
      if (pending && wrapper) {
        restore(pending);
        pending = null;
      }
      // An error is never hidden: open every fold that holds one. The edit
      // boxes holding one open below.
      if (context.querySelectorAll) {
        context.querySelectorAll(ERROR).forEach((field) => {
          let fold = field.closest('details');
          while (fold) {
            fold.open = true;
            fold = fold.parentElement ? fold.parentElement.closest('details') : null;
          }
        });
      }

      // The list by the send button says what sending would change, for the
      // decisions picked now and not only the saved ones (D8-3195). The words
      // for every set of decisions come with the page. Drawn on every attach,
      // because a save in place redraws the list from what is saved while the
      // decision controls keep what the reviewer picked, and listened for on
      // the document, because that same save can replace the controls.
      const drawEffect = () => {
        const effect = document.getElementById('arv-send-effect');
        const form = effect ? effect.closest('form') : null;
        const selects = form ? form.querySelectorAll('select[name^="conclusion["]') : [];
        if (!selects.length) {
          return;
        }
        const data = JSON.parse(effect.dataset.effects || '{}');
        const order = ['accept', 'accept_with_suggestions', 'request_changes', 'reject'];
        const chosen = Array.from(selects, (s) => s.value);
        let lines = [data.undecided];
        if (chosen.every((v) => order.includes(v))) {
          const distinct = order.filter((d) => chosen.includes(d));
          lines = [...((data.sets || {})[distinct.join('+')] || [])];
          // As ReviewPageForm::effectLines(): a first send names each app
          // when they differ; an update names the apps that move on their
          // own, which is whenever the repo stays in the catalog.
          const each = data.moved
            ? distinct.includes('accept') || distinct.includes('accept_with_suggestions')
            : distinct.length > 1;
          if (each) {
            selects.forEach((s) => {
              const pid = (s.name.match(/^conclusion\[(\d+)\]$/) || [])[1];
              const line = ((data.apps || {})[pid] || {})[s.value];
              if (line) {
                lines.push(line);
              }
            });
          }
        }
        let list = effect.querySelector('ul');
        if (!list) {
          list = document.createElement('ul');
          effect.append(list);
        }
        // Redrawn only when it changes, so a screen reader is not told twice.
        if (JSON.stringify(Array.from(list.children, (li) => li.textContent)) !== JSON.stringify(lines)) {
          list.replaceChildren(...lines.map((text) => {
            const item = document.createElement('li');
            item.textContent = text;
            return item;
          }));
        }
      };
      drawEffect();
      once('arv-send-effect', 'html').forEach(() => {
        document.addEventListener('change', (event) => {
          if (event.target instanceof HTMLSelectElement && event.target.name.startsWith('conclusion[')) {
            drawEffect();
          }
        });
      });

      // The button opens the email once every app has a decision. It says
      // Preview while anything is left to do, and Preview and send once
      // nothing is (D8-3213). The server sets the same from the saved page;
      // this keeps it current as the reviewer works.
      once('arv-send', '.arv-page .arv-send', context).forEach((button) => {
        const form = button.form;
        const labels = JSON.parse(button.dataset.labels || '{}');
        const { apps = {}, gates = [], texts = {} } = JSON.parse(button.dataset.checklist || '{}');
        let shown = null;
        // The button is described by this list and by what sending changes.
        const reason = document.getElementById('arv-send-reason');
        const status = form.querySelector('.arv-send-status');
        const selects = form.querySelectorAll('select[name^="conclusion["]');
        const response = form.querySelector('textarea[name="response"]');
        const order = ['accept', 'accept_with_suggestions', 'request_changes', 'reject'];
        // Drupal renders the submit as an input, whose label is its value.
        const setLabel = (text) => {
          if (button.tagName === 'INPUT') {
            button.value = text;
          }
          else {
            button.textContent = text;
          }
        };
        const update = () => {
          const chosen = Array.from(selects, (s) => s.value);
          const decided = chosen.filter((v) => order.includes(v));
          const distinct = [...new Set(decided)];
          // What is left, in SendChecklist::missing()'s order and words.
          const items = [];
          const add = (target, key, app) => items.push({ target, text: texts[key].replace('@app', app) });
          const each = (callback) => selects.forEach((s) => {
            const pid = (s.name.match(/^conclusion\[(\d+)\]$/) || [])[1];
            if (apps[pid]) {
              callback(pid, apps[pid], s.value);
            }
          });
          each((pid, app, decision) => {
            if (!order.includes(decision)) {
              add(`decision-${pid}`, 'decision', app.name);
            }
          });
          if (distinct.some((d) => d !== 'accept') && (!response || response.value.trim() === '')) {
            add('arv-response', 'response', '');
          }
          // A check the reviewer has to make, for an app being accepted.
          gates.forEach((gate) => {
            const accepting = gate.apps.find((pid) => Array.from(selects).some((s) => s.name === `conclusion[${pid}]`
              && ['accept', 'accept_with_suggestions'].includes(s.value)));
            const result = form.querySelector(`input[name="gate_result[${gate.pid}]"]:checked`);
            const note = form.querySelector(`textarea[name="prose[${gate.pid}]"]`);
            if (accepting && !(result && note && note.value.trim() !== '')) {
              add(gate.target, 'gate', gate.name);
            }
            // The choice goes once this is saved; until then, say so.
            else if (accepting && result.value === 'fail') {
              add(`decision-${accepting}`, 'gate_failed', gate.name);
            }
          });
          each((pid, app, decision) => {
            const checked = form.querySelector(`input[name="duplicate[${pid}][outcome]"]:checked`);
            const note = form.querySelector(`textarea[name="duplicate[${pid}][note]"]`);
            if (!checked) {
              if (['accept', 'accept_with_suggestions'].includes(decision)) {
                add(`duplicate-${pid}`, app.backed ? 'duplicate' : 'duplicate_rationale', app.name);
              }
              return;
            }
            const needed = checked.value !== 'none' || (!app.backed && !app.kept);
            if (needed && (!note || note.value.trim() === '')) {
              add(`duplicate-${pid}`, 'rationale', app.name);
            }
          });
          const undecided = selects.length === 0 || decided.length < chosen.length;
          button.disabled = undecided;
          setLabel(items.length > 0 || undecided ? labels.preview : labels.send);
          // Redrawn only when it changes, so a link keeps its focus.
          const key = JSON.stringify(items);
          if (reason && selects.length && key !== shown) {
            // Not on the first pass, which only draws what the page has.
            if (status && shown !== null) {
              status.textContent = items.length
                ? Drupal.formatPlural(items.length, '1 thing left before you can send.', '@count things left before you can send.')
                : Drupal.t('Nothing is left. You can send the decision.');
            }
            shown = key;
            let list = reason.querySelector('ul');
            if (!list) {
              list = document.createElement('ul');
              reason.append(list);
            }
            list.replaceChildren(...items.map(({ target, text }) => {
              const item = document.createElement('li');
              const link = document.createElement('a');
              link.href = `#${target}`;
              link.textContent = text;
              item.append(link);
              return item;
            }));
            reason.hidden = items.length === 0;
          }
        };
        selects.forEach((s) => s.addEventListener('change', update));
        if (response) {
          response.addEventListener('input', update);
        }
        form.querySelectorAll('input[name^="duplicate["]').forEach((r) => r.addEventListener('change', update));
        form.querySelectorAll('textarea[name^="duplicate["]').forEach((n) => n.addEventListener('input', update));
        gates.forEach(({ pid }) => {
          form.querySelectorAll(`input[name="gate_result[${pid}]"]`).forEach((r) => r.addEventListener('change', update));
          const note = form.querySelector(`textarea[name="prose[${pid}]"]`);
          if (note) {
            note.addEventListener('input', update);
          }
        });
        // An item goes to its field, opening whatever it is folded in.
        if (reason) {
          reason.addEventListener('click', (event) => {
            const link = event.target.closest('a[href^="#"]');
            const target = link && document.getElementById(link.getAttribute('href').slice(1));
            if (!target) {
              return;
            }
            event.preventDefault();
            for (let fold = target.closest('details'); fold; fold = fold.parentElement && fold.parentElement.closest('details')) {
              fold.open = true;
            }
            const edit = target.querySelector('.expand-hint[aria-expanded="false"]');
            if (edit) {
              edit.click();
            }
            const fields = Array.from(target.querySelectorAll('select, textarea, input:not([type="hidden"])')).filter((f) => f.offsetParent !== null);
            // The rationale is what is missing once an outcome is chosen.
            const chosen = target.querySelector('input[type="radio"]:checked');
            const field = (chosen && fields.find((f) => f.tagName === 'TEXTAREA')) || fields[0] || target.querySelector('button, input[type="submit"]');
            target.scrollIntoView({ block: 'center' });
            if (field) {
              field.focus({ preventScroll: true });
            }
          });
        }
        // The server disables the button from the saved review, so after a
        // failed send it can be stale against what the reviewer posted.
        update();
      });

      // On a sent review the summary and the note are saved by Save or Start
      // the next round; Publish, Update decision and every other way off the
      // page are links, so the browser asks before either is lost (D8-3192).
      // One listener for the window, which reads the fields as they are then:
      // a Confirm replaces the whole form.
      once('arv-unsaved', 'html', context).forEach(() => {
        const noteField = 'textarea[name="new_note"]';
        let submitting = false;
        document.addEventListener('submit', (event) => {
          if (event.target.querySelector(noteField)) {
            // Not when another script stopped it.
            submitting = !event.defaultPrevented;
          }
        });
        // Back can show the page as it was left.
        window.addEventListener('pageshow', () => {
          submitting = false;
        });
        window.addEventListener('beforeunload', (event) => {
          const page = document.querySelector('.arv-page');
          if (submitting || !page || !page.querySelector('.decision-sent-panel')) {
            return;
          }
          const note = page.querySelector(noteField);
          const summary = page.querySelector('textarea[name="assessment"]');
          // Against what is saved, not the field's first value: a refused
          // save shows what was typed again.
          const saved = summary ? (summary.dataset.arvSaved || '').replace(/\r\n?/g, '\n') : '';
          if ((note && note.value.trim() !== '') || (summary && summary.value.trim() !== saved.trim())) {
            event.preventDefault();
            // Older browsers ask only when this is set.
            event.returnValue = '';
          }
        });
      });

      // Long evidence clamps to two lines with a toggle. OODT-05 cites a
      // dozen file:line references and filled a third of its card
      // (appverse-planning#53). The threshold is characters rather than
      // measured height: it reads the same before and after layout, and
      // avoids a reflow on every finding.
      once('arv-evidence', '.arv-page .frow .ev', context).forEach((ev) => {
        if (ev.textContent.trim().length <= 90) {
          return;
        }
        ev.classList.add('ev--clamped');
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'ev-toggle';
        toggle.textContent = Drupal.t('Show all');
        toggle.setAttribute('aria-expanded', 'false');
        ev.after(toggle);
        toggle.addEventListener('click', () => {
          const clamped = ev.classList.toggle('ev--clamped');
          toggle.textContent = clamped ? Drupal.t('Show all') : Drupal.t('Show less');
          toggle.setAttribute('aria-expanded', clamped ? 'false' : 'true');
        });
      });

      // A finding's edit box starts closed; the note and any change show in
      // the row itself. It stays open when it holds a validation error, or
      // was open when a save replaced the form.
      once('arv-note', '.arv-page .finding', context).forEach((finding) => {
        const box = finding.querySelector('.fnote');
        const hint = finding.querySelector('.expand-hint');
        if (!box || !hint) {
          return;
        }
        const fields = box.querySelectorAll('input, select, textarea');
        const setOpen = (open) => {
          box.classList.toggle('collapsed', !open);
          hint.setAttribute('aria-expanded', open ? 'true' : 'false');
        };
        // A save that went through leaves its own row's box closed (.arv-saved
        // renders only there); a refused one keeps it open.
        setOpen(box.querySelector(ERROR) !== null || (reopen.has(finding.id) && !finding.querySelector('.arv-saved')));
        hint.addEventListener('click', (e) => {
          e.stopPropagation();
          const open = box.classList.contains('collapsed');
          setOpen(open);
          if (open && fields.length) {
            fields[0].focus();
          }
        });
        // Cancel puts every field back as the page loaded it, so a later
        // Save draft does not save what was cancelled.
        const cancel = box.querySelector('.finding-cancel');
        if (cancel) {
          cancel.addEventListener('click', () => {
            fields.forEach((el) => {
              if (el.type === 'checkbox' || el.type === 'radio') {
                el.checked = el.defaultChecked;
              }
              else if (el.tagName === 'SELECT') {
                Array.from(el.options).forEach((o) => { o.selected = o.defaultSelected; });
              }
              else if (el.type !== 'submit' && el.type !== 'button') {
                el.value = el.defaultValue;
              }
            });
            // The send checklist reads a required check's result.
            const result = box.querySelector('input[name^="gate_result["]');
            if (result) {
              result.dispatchEvent(new Event('change'));
            }
            setOpen(false);
            hint.focus();
          });
        }
      });

      // A duplicate check with an outcome, or a one-click Confirm, shows its
      // line; Change reveals the radios and the note. Without JS they show
      // under the line and Change stays hidden. They stay open when they
      // hold an error, or were open when a save replaced the form.
      once('arv-duplicate', '.arv-page .duplicate-check-block', context).forEach((block) => {
        const fields = block.querySelector('[data-duplicate-toggle]');
        const change = block.querySelector('.duplicate-change');
        if (!fields || !change) {
          return;
        }
        const setOpen = (open) => {
          fields.classList.toggle('collapsed', !open);
          change.setAttribute('aria-expanded', String(open));
        };
        change.removeAttribute('hidden');
        setOpen(Boolean(fields.querySelector(ERROR)) || reopen.has(block.id));
        change.addEventListener('click', () => {
          const open = fields.classList.contains('collapsed');
          setOpen(open);
          const first = fields.querySelector('input:checked, input, textarea');
          if (open && first) {
            first.focus();
          }
        });
      });

      // The rating shows as a badge until the edit icon is clicked, which
      // swaps in the dropdown and the note (appverse-planning#54). The markup
      // carries both and starts with the dropdown shown, so without this the
      // page still works; the class added here is what hides one of them.
      // Each rating in a list's ratings line has its own icon.
      once('arv-override', '.arv-page .arv-ratings .arv-rating', context).forEach((block) => {
        const btn = block.querySelector('.edit-icon-btn');
        const box = block.querySelector('.override-box');
        const readonly = block.querySelector('.level-readonly');
        const control = block.querySelector('.level-control');
        if (!btn) {
          return;
        }
        const textarea = box ? box.querySelector('textarea') : null;
        // Already changed, or carrying a note: leave it open, because that is
        // the reviewer's own work and hiding it would lose them.
        const changed = block.classList.contains('level-changed')
          || (textarea && textarea.value.trim() !== '');
        if (!changed) {
          if (box) {
            box.classList.add('collapsed');
          }
          if (readonly && control) {
            block.classList.add('level-collapsed');
          }
        }
        btn.addEventListener('click', (e) => {
          e.preventDefault();
          if (box) {
            box.classList.toggle('collapsed');
          }
          block.classList.toggle('level-collapsed');
          const select = control ? control.querySelector('select') : null;
          if (select && !block.classList.contains('level-collapsed')) {
            select.focus();
          }
        });
      });

      // The add form's rule and section follow each other. Picking a rule
      // moves the section to the rule's own, so an OODT code is not filed
      // under Code quality by accident; moving the section (by hand or by
      // "Add a finding here") starts the rule on that section's first, unless
      // the rule is already one of its own or Other.
      once('arv-add-rule', '.arv-page select[data-rule-sections]', context).forEach((rule) => {
        const map = JSON.parse(rule.dataset.ruleSections || '{}');
        const fields = rule.closest('.finding-fields');
        const section = fields ? fields.querySelector('select.arv-add-section') : null;
        if (!section) {
          return;
        }
        rule.addEventListener('change', () => {
          if (map[rule.value]) {
            section.value = map[rule.value];
          }
        });
        section.addEventListener('change', () => {
          if (!map[rule.value] || map[rule.value] === section.value) {
            return;
          }
          const first = Object.keys(map).find((code) => map[code] === section.value);
          rule.value = first || '_other';
          rule.dispatchEvent(new Event('change', { bubbles: true }));
        });
      });

      // "Add a finding here": the list's add form moves under the row, on the
      // row's section, open, with the summary focused. Without JS the button
      // stays hidden and the form sits at the end of the list.
      once('arv-add-here', '.arv-page .arv-add-here', context).forEach((btn) => {
        const list = btn.closest('.arv-worklist');
        const fold = list ? list.querySelector('details.add-finding') : null;
        const row = btn.closest('.finding');
        if (!fold || !row) {
          return;
        }
        btn.hidden = false;
        btn.addEventListener('click', () => {
          const section = fold.querySelector('select.arv-add-section');
          if (section && Array.from(section.options).some((o) => o.value === btn.dataset.section)) {
            section.value = btn.dataset.section;
            // So the rule follows the section.
            section.dispatchEvent(new Event('change', { bubbles: true }));
          }
          row.after(fold);
          // So a save that replaces the form puts it back here.
          fold.dataset.arvAfter = row.id;
          fold.open = true;
          const summary = fold.querySelector('.arv-add-summary');
          if (summary) {
            summary.focus();
          }
        });
      });
    },
  };

  Drupal.behaviors.appverseReviewClaim = {
    attach(context, settings) {
      const config = settings.oodReviewClaim;
      if (!config || !config.heartbeatUrl || !config.releaseUrl) {
        return;
      }
      // Once for the page: the heartbeat outlives the form's AJAX replacements.
      once('arv-claim', 'body', context).forEach(() => keepClaim(config));
    },
  };
})(Drupal, once);
