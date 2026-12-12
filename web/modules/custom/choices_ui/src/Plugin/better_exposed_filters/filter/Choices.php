<?php

declare(strict_types=1);

namespace Drupal\choices_ui\Plugin\better_exposed_filters\filter;

use Drupal\better_exposed_filters\Attribute\FiltersWidget;
use Drupal\better_exposed_filters\Plugin\better_exposed_filters\filter\DefaultWidget;
use Drupal\better_exposed_filters\Plugin\better_exposed_filters\filter\FilterWidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Choices.js widget for select exposed filters.
 *
 * Replaces Select2's bef_select2 widget. It keeps the same
 * advanced.placeholder_text setting, so existing values carry over when a
 * filter's plugin_id changes.
 */
#[FiltersWidget(
  id: 'choices',
  title: new TranslatableMarkup('Choices'),
)]
class Choices extends DefaultWidget {

  /**
   * {@inheritdoc}
   *
   * @param mixed $filter
   *   The Views filter handler.
   * @param array<string, mixed> $filter_options
   *   The filter's options.
   */
  public static function isApplicable(mixed $filter = NULL, array $filter_options = []): bool {
    // DefaultWidget offers itself for every filter. Like bef_select2, this
    // widget only suits the list filters FilterWidgetBase accepts.
    return FilterWidgetBase::isApplicable($filter, $filter_options);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The exposed form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function exposedFormAlter(array &$form, FormStateInterface $form_state): void {
    $field_id = $this->getExposedFilterFieldId();

    parent::exposedFormAlter($form, $form_state);

    if (!empty($form[$field_id]) && ($form[$field_id]['#type'] ?? NULL) === 'select') {
      choices_ui_enhance_select($form[$field_id]);
    }
  }

}
