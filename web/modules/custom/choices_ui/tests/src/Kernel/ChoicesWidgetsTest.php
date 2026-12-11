<?php

declare(strict_types=1);

namespace Drupal\Tests\choices_ui\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the Choices widgets and that no config still points at Select2.
 *
 * @group choices_ui
 */
class ChoicesWidgetsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'options', 'text', 'entity_test', 'views',
    'better_exposed_filters', 'choices_ui',
  ];

  /**
   * The site's config sync directory, as committed.
   */
  private function syncDirectory(): string {
    return DRUPAL_ROOT . '/sites/default/config/default';
  }

  /**
   * Parses every sync file whose name starts with a prefix.
   *
   * @return array<string, array<mixed>>
   *   Parsed config keyed by config name.
   */
  private function syncConfig(string $prefix): array {
    $files = glob($this->syncDirectory() . '/' . $prefix . '*.yml') ?: [];
    $this->assertNotEmpty($files, "The sync directory has $prefix config.");
    $config = [];
    foreach ($files as $file) {
      $config[basename($file, '.yml')] = Yaml::decode((string) file_get_contents($file)) ?? [];
    }
    return $config;
  }

  /**
   * The BEF widget is found through its #[FiltersWidget] attribute.
   */
  public function testBefWidgetIsDiscovered(): void {
    $definitions = $this->container->get('plugin.manager.better_exposed_filters_filter_widget')->getDefinitions();
    $this->assertArrayHasKey('choices', $definitions);
    $this->assertArrayNotHasKey('bef_select2', $definitions);
  }

  /**
   * The field widget keeps a plain select and marks it for Choices.
   */
  public function testFieldWidgetRendersChoicesSelect(): void {
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('user');
    FieldStorageConfig::create([
      'field_name' => 'field_colors',
      'entity_type' => 'entity_test',
      'type' => 'list_string',
      'cardinality' => -1,
      'settings' => [
        'allowed_values' => ['red' => 'Red', 'blue' => 'Blue & green'],
      ],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_colors',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();
    EntityFormDisplay::create([
      'targetEntityType' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'status' => TRUE,
    ])->setComponent('field_colors', ['type' => 'options_select_choices'])->save();

    $entity = EntityTest::create(['field_colors' => ['blue']]);
    $form = $this->container->get('entity.form_builder')->getForm($entity);
    $element = $form['field_colors']['widget'];

    $this->assertSame('select', $element['#type']);
    $this->assertTrue($element['#multiple']);
    $this->assertContains('js-choices', $element['#attributes']['class']);
    $this->assertContains('choices_ui/choices', $element['#attached']['library']);
    $this->assertSame(['blue'], array_values((array) $element['#default_value']));

    // The label is escaped once by Drupal; Choices reads it back as text.
    $html = (string) $this->container->get('renderer')->renderInIsolation($element);
    $this->assertStringContainsString('<option value="blue" selected="selected">Blue &amp; green</option>', $html);
    $this->assertStringNotContainsString('&amp;amp;', $html);
  }

  /**
   * No exposed filter in the sync directory uses bef_select2.
   */
  public function testNoViewUsesSelect2(): void {
    $found = [];
    foreach ($this->syncConfig('views.view.') as $name => $view) {
      foreach ($view['display'] ?? [] as $display_id => $display) {
        foreach ($display['display_options']['exposed_form']['options']['bef']['filter'] ?? [] as $filter_id => $filter) {
          if (($filter['plugin_id'] ?? NULL) === 'bef_select2') {
            $found[] = "$name:$display_id:$filter_id";
          }
        }
      }
    }
    $this->assertSame([], $found, 'Exposed filters still on bef_select2.');
  }

  /**
   * No form display in the sync directory uses a select2 widget.
   */
  public function testNoFormDisplayUsesSelect2(): void {
    $found = [];
    foreach ($this->syncConfig('core.entity_form_display.') as $name => $display) {
      foreach ($display['content'] ?? [] as $field => $component) {
        if (str_starts_with((string) ($component['type'] ?? ''), 'select2')) {
          $found[] = "$name:$field";
        }
      }
      if (in_array('select2', $display['dependencies']['module'] ?? [], TRUE)) {
        $found[] = "$name:dependencies";
      }
    }
    $this->assertSame([], $found, 'Form display fields still on a select2 widget.');
  }

  /**
   * No webform element in the sync directory sets #select2.
   */
  public function testNoWebformElementUsesSelect2(): void {
    $found = [];
    foreach ($this->syncConfig('webform.webform.') as $name => $webform) {
      $elements = $webform['elements'] ?? [];
      if (is_string($elements)) {
        $elements = Yaml::decode($elements) ?? [];
      }
      // Element keys may contain "select2" (academic_status_select2 stores
      // submission data under that name); only the #select2 property counts.
      $this->collectSelect2($elements, $name, $found);
    }
    $this->assertSame([], $found, 'Webform elements still set #select2.');
  }

  /**
   * The select2 module is uninstalled and choices_ui is enabled.
   */
  public function testSelect2ModuleIsNotEnabled(): void {
    $extension = Yaml::decode((string) file_get_contents($this->syncDirectory() . '/core.extension.yml'));
    $this->assertArrayNotHasKey('select2', $extension['module']);
    $this->assertArrayHasKey('choices_ui', $extension['module']);
  }

  /**
   * Records the path of every element that sets #select2.
   *
   * @param array<mixed> $elements
   *   A webform element tree.
   * @param string $path
   *   The path so far.
   * @param string[] $found
   *   The paths found.
   */
  private function collectSelect2(array $elements, string $path, array &$found): void {
    foreach ($elements as $key => $value) {
      if ($key === '#select2') {
        $found[] = $path;
      }
      elseif (is_array($value)) {
        $this->collectSelect2($value, "$path:$key", $found);
      }
    }
  }

}
