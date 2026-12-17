<?php

namespace Drupal\Tests\layout_builder_custom\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\layout_builder_custom\Plugin\Display\ListBlock;

/**
 * Tests visitor tag filter configuration handling in the list block display.
 *
 * @group layout_builder_custom
 */
class ListBlockTagFiltersTest extends UnitTestCase {

  /**
   * Tests normalizing submitted form values.
   */
  public function testNormalizeFormValues(): void {
    $groups = ListBlock::normalizeTagFilterGroups([
      // Parent tag, as returned by a single entity_autocomplete.
      ['source' => 'parent', 'parent' => '12', 'terms' => NULL, 'label' => ' Guests '],
      // Specific tags, as returned by a #tags entity_autocomplete, with a
      // duplicate. The hidden parent value is ignored.
      [
        'source' => 'terms',
        'parent' => '99',
        'terms' => [['target_id' => '3'], ['target_id' => '4'], ['target_id' => '3']],
        'label' => '',
      ],
      // Empty groups are dropped.
      ['source' => 'parent', 'parent' => NULL, 'terms' => NULL, 'label' => 'Empty'],
      ['source' => 'terms', 'parent' => NULL, 'terms' => NULL, 'label' => ''],
    ]);

    $this->assertSame([
      ['parent' => 12, 'label' => 'Guests'],
      ['terms' => [3, 4], 'label' => ''],
    ], $groups);
  }

  /**
   * Tests that stored configuration normalizes to itself.
   */
  public function testNormalizeStoredConfig(): void {
    $stored = [
      ['parent' => 12, 'label' => ''],
      ['terms' => [3, 4], 'label' => 'Featured'],
    ];
    $this->assertSame($stored, ListBlock::normalizeTagFilterGroups($stored));
  }

  /**
   * Tests that groups beyond the maximum are dropped.
   */
  public function testNormalizeCapsGroups(): void {
    $stored = array_map(fn($tid) => ['parent' => $tid, 'label' => ''], range(1, ListBlock::MAX_TAG_FILTERS + 2));
    $groups = ListBlock::normalizeTagFilterGroups($stored);
    $this->assertCount(ListBlock::MAX_TAG_FILTERS, $groups);
    $this->assertSame(1, $groups[0]['parent']);
  }

  /**
   * Tests building handler options from the base tag filter.
   */
  public function testBuildTagFilterOptions(): void {
    $base = [
      'id' => 'field_tags_target_id',
      'table' => 'node__field_tags',
      'field' => 'field_tags_target_id',
      'plugin_id' => 'taxonomy_index_tid',
      'operator' => 'and',
      'value' => [1 => 1],
      'exposed' => FALSE,
      'type' => 'textfield',
      'vid' => 'tags',
      'expose' => [
        'identifier' => 'field_tags_target_id',
        'label' => 'Tags',
        'multiple' => FALSE,
        'remember_roles' => ['authenticated' => 'authenticated'],
      ],
    ];

    $info = ListBlock::buildTagFilterOptions($base, 2, [7, 5], 'Topic');

    $this->assertSame('tag_filter_2', $info['id']);
    $this->assertSame('node__field_tags', $info['table']);
    $this->assertSame('tags', $info['vid']);
    $this->assertTrue($info['exposed']);
    $this->assertSame('or', $info['operator']);
    $this->assertSame('select', $info['type']);
    // The term list replaces the base value instead of merging with it.
    $this->assertSame([7 => 7, 5 => 5], $info['value']);
    $this->assertSame('tags_2', $info['expose']['identifier']);
    $this->assertSame('tags_2_op', $info['expose']['operator_id']);
    $this->assertSame('Topic', $info['expose']['label']);
    $this->assertTrue($info['expose']['multiple']);
    $this->assertTrue($info['expose']['reduce']);
    $this->assertFalse($info['expose']['required']);
    $this->assertSame(['authenticated' => 'authenticated'], $info['expose']['remember_roles']);
  }

}
