<?php

declare(strict_types=1);

namespace Drupal\choices_ui\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldWidget\OptionsSelectWidget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A select list enhanced with Choices.js.
 *
 * Replaces Select2's select2_entity_reference widget for fields that pick
 * from an existing list (no autocomplete, no auto-created terms).
 */
#[FieldWidget(
  id: 'options_select_choices',
  label: new TranslatableMarkup('Select list (Choices)'),
  field_types: [
    'entity_reference',
    'list_integer',
    'list_float',
    'list_string',
  ],
  multiple_values: TRUE,
)]
class OptionsSelectChoicesWidget extends OptionsSelectWidget {

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The field values.
   * @param int $delta
   *   The item delta.
   * @param array<string, mixed> $element
   *   The form element.
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The select element, marked for Choices.
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    $element = parent::formElement($items, $delta, $element, $form, $form_state);
    choices_ui_enhance_select($element);
    return $element;
  }

}
