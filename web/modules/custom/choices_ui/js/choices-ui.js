/**
 * @file
 * Starts Choices.js on select.js-choices (BEF filters and field widgets).
 *
 * Each instance is stored on its select as $(select).data('choices'), the
 * same place Webform's own Choices behavior keeps it, so other scripts can
 * drive the widget (setChoiceByValue, removeActiveItems). Choices fires a
 * bubbling change event on the select when the user picks or removes an
 * item, so Better Exposed Filters' auto-submit keeps working. Its search box
 * is kept out of auto-submit, which would otherwise submit while typing.
 */
(function ($, Drupal, once) {
  'use strict';

  /**
   * Choices options shared by every enhanced select.
   *
   * @param {HTMLSelectElement} select
   *   The select.
   *
   * @return {object}
   *   The options.
   */
  function choicesOptions(select) {
    const options = {
      // Keep the order Drupal gave the options.
      shouldSort: false,
      // Labels are plain text; never render them as HTML.
      allowHTML: false,
      // Show every match while searching, as Select2 did (the default is 4).
      searchResultLimit: -1,
      itemSelectText: '',
      loadingText: Drupal.t('Loading...'),
      noResultsText: Drupal.t('No results found'),
      noChoicesText: Drupal.t('No choices to choose from'),
    };
    if (select.multiple) {
      // Keyboard and screen reader users need a way to remove an item.
      options.removeItemButton = true;
      if (select.dataset.placeholder) {
        options.placeholder = true;
        options.placeholderValue = select.dataset.placeholder;
      }
    }
    return options;
  }

  Drupal.behaviors.choicesUi = {
    attach(context) {
      if (!window.Choices) {
        return;
      }
      once('choices-ui', 'select.js-choices', context).forEach(function (select) {
        const choices = new window.Choices(select, choicesOptions(select));
        $(select).data('choices', choices);
        if (choices.input && choices.input.element) {
          choices.input.element.setAttribute('data-bef-auto-submit-exclude', '');
        }
      });
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }
      once.remove('choices-ui', 'select.js-choices', context).forEach(function (select) {
        const choices = $(select).data('choices');
        if (choices) {
          choices.destroy();
          $(select).removeData('choices');
        }
      });
    },
  };
}(jQuery, Drupal, once));
