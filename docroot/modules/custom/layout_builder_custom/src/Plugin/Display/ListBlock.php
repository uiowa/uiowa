<?php

namespace Drupal\layout_builder_custom\Plugin\Display;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\SubformState;
use Drupal\Core\Form\SubformStateInterface;
use Drupal\Core\Url;
use Drupal\ctools_views\Plugin\Display\Block as CoreBlock;
use Drupal\link\Plugin\Field\FieldWidget\LinkWidget;
use Drupal\uiowa_core\HeadlineHelper;
use Drupal\uiowa_core\LinkHelper;
use Drupal\views\Plugin\Block\ViewsBlock;

/**
 * Provides a List Block display plugin override.
 *
 * Adapted from Drupal\ctools_views\Plugin\Display\Block and
 * https://www.drupal.org/project/views_block_placement_exposed_form_defaults.
 */
class ListBlock extends CoreBlock {

  /**
   * Maximum number of visitor tag filters per block.
   */
  const MAX_TAG_FILTERS = 5;

  /**
   * The view filter that visitor tag filters are cloned from.
   */
  const TAG_FILTER_BASE = 'field_tags_target_id';

  /**
   * {@inheritdoc}
   */
  public function optionsSummary(&$categories, &$options) {
    parent::optionsSummary($categories, $options);
    $filtered_allow = array_filter($this->getOption('allow'));
    $filter_options = [
      // We have to add the original ones, otherwise we have no
      // way to display them.
      'items_per_page' => $this->t('Items per page'),
      'offset' => $this->t('Pager offset'),
      'pager' => $this->t('Pager type'),
      'hide_fields' => $this->t('Hide fields'),
      'sort_fields' => $this->t('Reorder fields'),
      'configure_filters' => $this->t('Configure filters'),
      'disable_filters' => $this->t('Disable filters'),
      'configure_sorts' => $this->t('Configure sorts'),
      // Add configure_filters_custom option summary.
      'configure_filters_custom' => $this->t('Customize filters in block'),
      // Add tag_filters option summary.
      'tag_filters' => $this->t('Visitor tag filters'),
      // Add use_more option summary.
      'use_more' => $this->t('Display more link'),
      // Add general_help_text field.
      'general_help_text' => $this->t('General help text'),
    ];
    $filter_intersect = array_intersect_key($filter_options, $filtered_allow);

    $options['allow'] = [
      'category' => 'block',
      'title' => $this->t('Allow settings'),
      'value' => empty($filtered_allow) ? $this->t('None') : implode(', ', $filter_intersect),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state) {

    parent::buildOptionsForm($form, $form_state);
    if ($form_state->get('section') !== 'allow') {
      return;
    }
    // Show a text area to add general help text to the list block.
    $general_help_text = $this->getOption('general_help_text');
    $form['general_help_text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('General help text'),
      '#description' => $this->t('Set help text to display below the block title.'),
      '#default_value' => $general_help_text ?: '',
    ];

    // Add configure filters in block option.
    $form['allow']['#options']['configure_filters_custom'] = $this->t('Customize filters in block');
    // Let editors add tag filters for visitors, when the view has a tag filter
    // to clone.
    if ($this->getTagFilterBase()) {
      $form['allow']['#options']['tag_filters'] = $this->t('Visitor tag filters');
    }
    // Add use_more option to allow displaying a link.
    $form['allow']['#options']['use_more'] = $this->t('Display more link');

    $defaults = [];
    if (!empty($form['allow']['#default_value'])) {
      $defaults = array_filter($form['allow']['#default_value']);
    }

    $form['allow']['#default_value'] = $defaults;

    // Add restrict_fields option to prevent editors toggling certain fields.
    $field_keys = array_keys($this->view->getDisplay()->getOption('fields'));
    $fields = array_combine($field_keys, $field_keys);
    $restrict_fields = $this->getOption('restrict_fields');
    $form['restrict_fields'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Restrict fields'),
      '#description' => $this->t('Prevent editor from show/hide fields.'),
      '#options' => $fields,
      '#default_value' => $restrict_fields ?: '',
    ];

    // Show a text area to add custom help text to the display more link.
    $more_link_help_text = $this->getOption('more_link_help_text');
    $form['more_link_help_text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('More link help text'),
      '#description' => $this->t('Set help text to display below more link.'),
      '#default_value' => $more_link_help_text ?: '',
      '#states' => [
        'visible' => [
          [
            "input[name='allow[use_more]']" => [
              'checked' => TRUE,
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function submitOptionsForm(&$form, FormStateInterface $form_state) {
    parent::submitOptionsForm($form, $form_state);
    if ($form_state->get('section') === 'allow') {
      $this->setOption('general_help_text', $form_state->getValue('general_help_text'));
      $this->setOption('more_link_help_text', $form_state->getValue('more_link_help_text'));
      $this->setOption('restrict_fields', $form_state->getValue('restrict_fields'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm(ViewsBlock $block, array &$form, FormStateInterface $form_state) {
    $form = parent::blockForm($block, $form, $form_state);

    $allow_settings = array_filter($this->getOption('allow'));
    $block_configuration = $block->getConfiguration();

    // Hide headline child form elements for table displays.
    $has_children = !($this->view->getStyle()->getPluginId() === 'table');

    // Add general help text (if available) below the block's title.
    if (!empty($this->getOption('general_help_text'))) {
      $form['general_help_text'] = [
        '#type' => 'item',
        '#description' => $this->getOption('general_help_text'),
      ];
    }

    // @todo Possibly wire this up to the views title?
    $form['headline'] = HeadlineHelper::getElement([
      'headline' => $block_configuration['headline']['headline'] ?? NULL,
      'hide_headline' => $block_configuration['headline']['hide_headline'] ?? 0,
      'heading_size' => $block_configuration['headline']['heading_size'] ?? 'h2',
      'headline_style' => $block_configuration['headline']['headline_style'] ?? 'default',
      'headline_alignment' => $block_configuration['headline']['headline_alignment'] ?? 'default',
      'child_heading_size' => $block_configuration['headline']['child_heading_size'] ?? 'h3',
    ], $has_children);
    $form['headline']['#weight'] = 1;

    // Modify "Items per page" block settings form.
    if (!empty($allow_settings['items_per_page'])) {
      // @todo Remove once exposed filters patch is added.
      // Seems to break at high numbers :grimmacing: ..
      $form['override']['items_per_page']['#min'] = 1;
      $form['override']['items_per_page']['#max'] = 50;
      $form['override']['items_per_page']['#title'] = $this->t('Items to display');
      $form['override']['items_per_page']['#description'] = $this->t('Select the number of entries to display. Minimum of 1 and maximum of 50. Show pager to display more than 50.');
    }

    // Provide "Pager offset" block settings form.
    if (!empty($allow_settings['offset'])) {
      $form['override']['pager_offset']['#title'] = $this->t('Offset');
      $form['override']['pager_offset']['#min'] = 0;
    }

    // Provide "Show pager" block setting.
    if (!empty($allow_settings['pager'])) {
      $form['override']['pager'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Show pager'),
        '#default_value' => ($block_configuration['pager'] === 'full'),
      ];
    }

    // Place "Hide fields" block settings inside a details element.
    if (!empty($allow_settings['hide_fields'])) {
      $form['override']['hide_fields'] = [
        '#type' => 'details',
        '#title' => $this->t('Hide fields'),
        '#description' => $this->t('Choose to hide some of the fields.'),
      ];
      $form['override']['hide_fields']['order_fields'] = $form['override']['order_fields'];
      $form['override']['order_fields']['#access'] = FALSE;

      // Remove restricted fields from the hide options.
      $restrict_fields = $this->getOption('restrict_fields');
      if (!empty($restrict_fields)) {
        $fields_to_remove = [];
        foreach ($restrict_fields as $field) {
          if ($field !== 0) {
            $fields_to_remove[$field] = $field;
          }
        }
        $form['override']['hide_fields']['order_fields'] = array_diff_key($form['override']['hide_fields']['order_fields'], $fields_to_remove);
      }
    }

    if (!empty($allow_settings['configure_filters'])) {
      $form['exposed']['#title'] = $this->t('Filters');
      $form['exposed']['#weight'] = 10;
    }

    if (!empty($allow_settings['tag_filters']) && ($tag_base = $this->getTagFilterBase())) {
      $form['override']['tag_filters'] = $this->buildTagFiltersElement($block_configuration['tag_filters'] ?? [], $tag_base['vid'] ?? 'tags');
    }

    // Add exposed filters to be customized in the block.
    if (!empty($allow_settings['configure_filters_custom'])) {

      $exposed_filters = [];

      // Provide "Exposed filters" block settings form.
      $exposed_filter_values = !empty($block_configuration['exposed_filter_values']) ? $block_configuration['exposed_filter_values'] : [];

      $subform_state = SubformState::createForSubform($exposed_filters, $form, $form_state);
      $subform_state->set('exposed', TRUE);

      /** @var \Drupal\views\Plugin\views\filter\FilterPluginBase $handler */
      foreach ($this->getHandlers('filter') as $handler_id => $handler) {
        // We are only interested in exposed filters.
        if (!$handler->canExpose() && !$handler->isExposed()) {
          continue;
        }
        // If an identifier is set for the filter, use that as the $filter_id.
        if (!empty($handler->options['expose']['identifier'])) {
          $handler_id = $handler->options['expose']['identifier'];
        }
        $handler->buildExposedForm($exposed_filters, $subform_state);

        // Set the label and default values of the form element, based on the
        // block configuration.
        $exposed_info = $handler->exposedInfo();
        if ($exposed_info) {
          $exposed_filters[$handler_id]['#title'] = $exposed_info['label'];
          // The following is essentially using this patch:
          // https://www.drupal.org/project/views_block_placement_exposed_form_defaults/issues/3158789
          if ($exposed_filters[$handler_id]['#type'] === 'entity_autocomplete') {
            $exposed_filters[$handler_id]['#default_value'] = EntityAutocomplete::valueCallback(
              $exposed_filters[$handler_id],
              $exposed_filter_values[$handler_id],
              $form_state
            );
          }
          else {
            $exposed_filters[$handler_id]['#default_value'] = !empty($exposed_filter_values[$handler_id]) ? $exposed_filter_values[$handler_id] : [];
          }
        }
      }

      if (!empty($exposed_filters)) {
        $form['override']['exposed_filters'] = [
          '#type' => 'details',
          '#title' => $this->t('Filters'),
          '#description' => $this->t('Set default filters.'),
          '#tree' => TRUE,
        ] + $exposed_filters;

        unset($exposed_filters);
      }
    }

    // Provide "Configure sorts" block settings form.
    if (!empty($allow_settings['configure_sorts'])) {

      $sorts = $this->getHandlers('sort');
      // Sort available sort plugins by their currently configured weight.
      $sorted_sorts = [];
      if (isset($block_configuration['sort'])) {

        uasort($block_configuration['sort'], '\Drupal\ctools_views\Plugin\Display\Block::sortFieldsByWeight');

        foreach (array_keys($block_configuration['sort']) as $sort_name) {
          if (!empty($sorts[$sort_name])) {
            $sorted_sorts[$sort_name] = $sorts[$sort_name];
            unset($sorts[$sort_name]);
          }
        }
        if (!empty($sorts)) {
          foreach ($sorts as $sort_name => $sort_info) {
            $sorted_sorts[$sort_name] = $sort_info;
          }
        }
      }
      else {
        $sorted_sorts = $sorts;
      }

      if (count($sorted_sorts) > 1) {
        $description = $this->t('Choose the order of the available sorts by dragging the drag handle ([icon]) and moving it up or down. For each sort, select "Ascending" to display results from first to last (e.g. A-Z), or "Descending" to display results from last to first (e.g. Z-A).');
      }
      else {
        $description = $this->t('For each sort, select "Ascending" to display results from first to last (e.g. A-Z), or "Descending" to display results from last to first (e.g. Z-A).');
      }

      $form['override']['sort'] = [
        '#type' => 'details',
        '#title' => $this->t('Sort options'),
        '#description' => $description,
      ];
      $options = [
        'ASC' => $this->t('Ascending'),
        'DESC' => $this->t('Descending'),
      ];

      $header = [
        'label' => $this->t('Label'),
        'order' => $this->t('Order'),
        'weight' => $this->t('Weight'),
      ];
      $form['override']['sort']['sort_list'] = [
        '#type' => 'table',
        '#header' => $header,
        '#rows' => [],
      ];
      $form['override']['sort']['sort_list']['#attributes'] = ['id' => 'order-sorts'];

      if (count($sorted_sorts) > 1) {
        $form['override']['sort']['sort_list']['#tabledrag'] = [
          [
            'action' => 'order',
            'relationship' => 'sibling',
            'group' => 'sort-weight',
          ],
        ];
      }

      foreach ($sorted_sorts as $sort_name => $plugin) {
        $sort_label = $plugin->adminLabel();
        if (!empty($plugin->options['label'])) {
          $sort_label .= ' (' . $plugin->options['label'] . ')';
        }
        // Display drag handle if there is more than 1.
        if (count($sorted_sorts) > 1) {
          $form['override']['sort']['sort_list'][$sort_name]['#attributes']['class'][] = 'draggable';
        }

        $form['override']['sort']['sort_list'][$sort_name]['label'] = [
          '#markup' => $sort_label,
        ];

        $form['override']['sort']['sort_list'][$sort_name]['order'] = [
          '#type' => 'radios',
          '#options' => $options,
          '#default_value' => $plugin->options['order'],
        ];

        // Set default values for sorts for this block.
        if (!empty($block_configuration['sort'][$sort_name])) {
          $form['override']['sort']['sort_list'][$sort_name]['order']['#default_value'] = $block_configuration['sort'][$sort_name]['order'];
        }

        $form['override']['sort']['sort_list'][$sort_name]['weight'] = [
          '#type' => 'weight',
          '#title' => $this->t('Weight for @title', ['@title' => $sort_label]),
          '#title_display' => 'invisible',
          '#delta' => 50,
          '#default_value' => !empty($block_configuration['sort'][$sort_name]['weight']) ? $block_configuration['sort'][$sort_name]['weight'] : 0,
          '#attributes' => ['class' => ['sort-weight']],
        ];
      }
    }

    // Provides settings related to displaying a "More" link.
    if (!empty($allow_settings['use_more'])) {

      $more_link_help_text = $this->getOption('more_link_help_text');
      if (empty($more_link_help_text)) {
        $more_link_help_text = $this->t('Start typing to see a list of results. Click to select.');
      }

      $form['override']['use_more'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Display More link'),
        '#description' => $more_link_help_text,
        '#default_value' => !empty($block_configuration['use_more']),
      ];

      $form['override']['use_more_link_url'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Path'),
        '#description' => $this
          ->t('Start typing the title of a piece of content to select it. You can also enter an internal path such as %add-node or an external URL such as %url. Enter %front to link to the front page.', [
            '%front' => '<front>',
            '%add-node' => '/node/add',
            '%url' => 'http://example.com',
          ]),
        '#default_value' => isset($block_configuration['use_more_link_url']) ? LinkHelper::getUriAsDisplayableString($block_configuration['use_more_link_url']) : NULL,
        '#element_validate' => [
          [
            LinkWidget::class,
            'validateUriElement',
          ],
        ],
        // @todo The user should be able to select an entity type. Will be fixed
        //   in https://www.drupal.org/node/2423093.
        '#target_type' => 'node',
        // Disable autocompletion when the first character is '/', '#' or '?'.
        '#attributes' => [
          'data-autocomplete-first-character-blacklist' => '/#?',
        ],
        '#process_default_value' => FALSE,
        '#states' => [
          'visible' => [
            [
              "input[name='settings[override][use_more]']" => [
                'checked' => TRUE,
              ],
            ],
          ],
        ],
      ];

      $form['override']['use_more_text'] = [
        '#type' => 'textfield',
        '#title' => 'Custom text',
        '#default_value' => $block_configuration['use_more_text'] ?? '',
        '#process_default_value' => FALSE,
        '#states' => [
          'visible' => [
            [
              "input[name='settings[override][use_more]']" => [
                'checked' => TRUE,
              ],
            ],
          ],
        ],
      ];
    }

    // Set overrides to show up in the middle of the form.
    $form['override']['#weight'] = 5;

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockValidate(ViewsBlock $block, array $form, FormStateInterface $form_state) {
    parent::blockValidate($block, $form, $form_state);
    // Check that offset is a positive integer.
    if (isset($form['override']['pager_offset'])) {
      $offset = $form_state?->getValue([
        'override',
        'pager_offset',
      ]);
      if (!is_numeric($offset) || $offset < 0) {
        $form_state->setErrorByName('override][pager_offset', $this->t('Offset must be a positive integer.'));
      }
    }

    // Check that items per page is a positive integer between 1 and 50.
    if (isset($form['override']['items_per_page'])) {
      $items_per_page = $form_state->getValue([
        'override',
        'items_per_page',
      ]);
      if (!is_numeric($items_per_page) || $items_per_page < 1 || $items_per_page > 50) {
        $form_state->setErrorByName('override][items_per_page', $this->t('Items per page must be a positive integer between 1 and 50.'));
      }
    }

    // Require a parent tag or specific tags for each visitor tag filter.
    if ($form_state->hasValue(['override', 'tag_filters'])) {
      $values = $form_state->getValue(['override', 'tag_filters']) ?? [];
      $count = min((int) ($values['count'] ?? 0), static::MAX_TAG_FILTERS);
      for ($delta = 0; $delta < $count; $delta++) {
        $group = $values['groups'][$delta] ?? [];
        if (!static::normalizeTagFilterGroups([$group])) {
          $field = ($group['source'] ?? 'parent') === 'terms' ? 'terms' : 'parent';
          $form_state->setErrorByName("override][tag_filters][groups][$delta][$field", $this->t('Filter @number needs a parent tag or at least one tag.', [
            '@number' => $delta + 1,
          ]));
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit(ViewsBlock $block, $form, FormStateInterface $form_state) {
    parent::blockSubmit($block, $form, $form_state);
    $allow_settings = array_filter($this->getOption('allow'));

    // Alter the headline field settings for configuration.
    $block->setConfigurationValue('headline', $form_state->getValue([
      'headline',
      'container',
    ]));

    // Save "Pager type" settings to block configuration.
    $pager = 'some';
    if ($form_state->getValue(['override', 'pager'])) {
      $pager = 'full';
    }
    $block->setConfigurationValue('pager', $pager);

    if (!empty($allow_settings['use_more'])) {

      $block->setConfigurationValue('use_more', $form_state->getValue([
        'override',
        'use_more',
      ]));

      // Save display more link setting.
      $block->setConfigurationValue('use_more_link_url', $form_state->getValue([
        'override',
        'use_more_link_url',
      ]));

      // Save display more link text.
      $block->setConfigurationValue('use_more_text', $form_state->getValue([
        'override',
        'use_more_text',
      ]));
    }

    // Save "Configure sorts" setting.
    if (!empty($allow_settings['configure_sorts'])) {
      if ($sorts = array_filter($form_state->getValue([
        'override',
        'sort',
        'sort_list',
      ]))) {
        $block->setConfigurationValue('sort', $sorts);
      }
    }

    // Save "Hide fields" settings to block configuration.
    if (!empty($allow_settings['hide_fields'])) {
      if ($fields = array_filter($form_state->getValue([
        'override',
        'hide_fields',
        'order_fields',
      ]))) {
        $block->setConfigurationValue('fields', $fields);
      }
    }

    // Save visitor tag filters.
    if (!empty($allow_settings['tag_filters']) && $form_state->hasValue(['override', 'tag_filters'])) {
      $values = $form_state->getValue(['override', 'tag_filters']) ?? [];
      $count = min((int) ($values['count'] ?? 0), static::MAX_TAG_FILTERS);
      $groups = array_slice($values['groups'] ?? [], 0, $count);
      $block->setConfigurationValue('tag_filters', [
        'groups' => static::normalizeTagFilterGroups($groups),
        'auto_apply' => !empty($values['auto_apply']),
      ]);
    }

    // Save "Filter in block" settings to block configuration.
    $block->setConfigurationValue('exposed_filter_values', $form_state->getValue([
      'override',
      'exposed_filters',
    ]));

    // We pass layout builder styles from the block to the view. When the view
    // is refreshed via AJAX (e.g. using a pager), the view is updated but not
    // the block. This means that we don't have the opportunity to pull layout
    // builder styles from the component in SectionComponentSubscriber. Adding
    // the styles to the block configuration below is the only way we have found
    // so far to be able to access them when we need them.
    if ($form_state instanceof SubformStateInterface) {
      $styles = $this->getLayoutBuilderStyles($form, $form_state->getCompleteFormState());
    }
    else {
      $styles = $this->getLayoutBuilderStyles($form, $form_state);
    }

    $block->setConfigurationValue('layout_builder_styles', $styles);
  }

  /**
   * {@inheritdoc}
   */
  public function preBlockBuild(ViewsBlock $block) {
    parent::preBlockBuild($block);
    $this->setOption('exposed_block', FALSE);

    $allow_settings = array_filter($this->getOption('allow'));
    $config = $block->getConfiguration();
    [, $display_id] = explode('-', $block->getDerivativeId(), 2);
    // Add the block config in case we need to reference it later.
    $this->setOption('block_config', $config);

    // We pass layout builder styles from the block to the view. When the view
    // is refreshed via AJAX (e.g. using a pager), the view is updated but not
    // the block. This means that we don't have the opportunity to pull layout
    // builder styles from the component in SectionComponentSubscriber. Adding
    // the styles to the display from the block configuration below is the only
    // way we have found so far to be able to access them when we need them.
    if (!empty($config['layout_builder_styles'])) {
      $this->setOption('layout_builder_styles', $config['layout_builder_styles']);
    }

    // Attach the headline, if configured.
    if (!empty($config['headline'])) {
      $headline = $config['headline'];
      if (!empty($headline['headline'])) {
        $this->view->element['headline'] = [
          '#theme' => 'uiowa_core_headline',
          '#headline' => $headline['headline'],
          '#hide_headline' => $headline['hide_headline'],
          '#heading_size' => $headline['heading_size'],
          '#headline_style' => $headline['headline_style'],
          '#headline_alignment' => $headline['headline_alignment'] ?? 'default',
        ];
      }
      if (empty($headline['headline'])) {
        $child_heading_size = $headline['child_heading_size'] ?? 'h3';
      }
      else {
        $child_heading_size = HeadlineHelper::getHeadingSizeUp($headline['heading_size']);
      }

      $this->setOption('heading_size', $child_heading_size);
    }

    // Change fields output based on block configuration.
    if ($this->view->getStyle()->usesFields() &&
      !empty($allow_settings['hide_fields']) &&
      !empty($config['fields'])) {
      $fields = $this->view->getHandlers('field');
      foreach (array_keys($fields) as $field_name) {
        // Remove each field in sequence and re-add them if not hidden.
        $this->view->removeHandler($display_id, 'field', $field_name);
        if (empty($config['fields'][$field_name]['hide'])) {
          $this->view->addHandler($display_id, 'field', $fields[$field_name]['table'], $fields[$field_name]['field'], $fields[$field_name], $field_name);
        }
      }
    }

    // Change sorts based on block configuration.
    if (!empty($allow_settings['configure_sorts'])) {
      $sorts = $this->view->getHandlers('sort', $display_id);
      // Remove existing sorts from the view.
      foreach ($sorts as $sort_name => $sort) {
        $this->view->removeHandler($display_id, 'sort', $sort_name);
      }
      if (!empty($config['sort'])) {
        uasort($config['sort'], '\Drupal\ctools_views\Plugin\Display\Block::sortFieldsByWeight');
        foreach ($config['sort'] as $sort_name => $sort) {
          if (!empty($config['sort'][$sort_name]) && !empty($sorts[$sort_name])) {
            $sort = $sorts[$sort_name];
            $sort['order'] = $config['sort'][$sort_name]['order'];
            // Re-add sorts in the order that was selected for the block.
            $this->view->setHandler($display_id, 'sort', $sort_name, $sort);
          }
        }
      }
    }

    // Add visitor tag filters. This runs on AJAX requests too, because core's
    // Block::preparePreview() rebuilds the block from its stored configuration
    // and calls preBlockBuild() again.
    if (!empty($allow_settings['tag_filters']) && !empty($config['tag_filters']['groups'])) {
      $this->addTagFilters($config['tag_filters']['groups']);
    }

    // Set view filter based on "Filter" setting.
    if (!empty($allow_settings['configure_filters_custom'])) {
      $exposed_filter_values = !empty($config['exposed_filter_values']) ? $config['exposed_filter_values'] : [];
      $this->view->setExposedInput($exposed_filter_values);
    }

    if (!empty($allow_settings['use_more'])) {
      if (isset($config['use_more']) && $config['use_more']) {
        $this->setOption('use_more', TRUE);
        $this->setOption('use_more_always', TRUE);
        $this->setOption('link_display', 'custom_url');
        if (!empty($config['use_more_link_url'])) {
          $this->setOption('link_url', Url::fromUri($config['use_more_link_url'])->toString());
        }
        if (!empty($config['use_more_text'])) {
          $this->setOption('use_more_text', $config['use_more_text']);
        }
      }
      else {
        // Don't display the more link.
        $this->setOption('use_more', FALSE);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function usesExposed(): bool {
    $filters = $this->getHandlers('filter');
    foreach ($filters as $filter) {
      if ($filter->isExposed() && !empty($filter->exposedInfo())) {
        return TRUE;
      }
    }
    // Hotfix shim to keep these pagers working for now.
    // @todo Remove this exception when these view displays are removed.
    $display = $this->view->getDisplay();
    $exceptions = [
      'block_people_slf',
      'block_people_sfl',
      'block_articles',
    ];
    if (in_array($display->display['id'], $exceptions)) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function displaysExposed(): bool {
    // Hotfix shim to not display exposed blocks, necessary because of
    // the hotfix above.
    // @todo Remove this exception when these view displays are removed.
    $display = $this->view->getDisplay();
    $exceptions = [
      'block_people_slf',
      'block_people_sfl',
      'block_articles',
    ];
    if (in_array($display->display['id'], $exceptions)) {
      return FALSE;
    }
    // If we are not utilizing the filter in block option,
    // then use the default behavior. Otherwise, do not display
    // exposed filters.
    if (empty($this->options['allow']['configure_filters_custom'])) {
      return parent::displaysExposed();
    }
    return FALSE;
  }

  /**
   * Gets the view filter that visitor tag filters are cloned from.
   *
   * @return array|null
   *   The filter options, or NULL if the view has no taxonomy term filter to
   *   clone.
   */
  protected function getTagFilterBase(): ?array {
    $filter = $this->getOption('filters')[static::TAG_FILTER_BASE] ?? NULL;
    if (!$filter || ($filter['plugin_id'] ?? '') !== 'taxonomy_index_tid') {
      return NULL;
    }
    return $filter;
  }

  /**
   * Builds the block form element for visitor tag filters.
   *
   * @param array $config
   *   The block's tag_filters configuration.
   * @param string $vid
   *   The vocabulary that tags are chosen from.
   *
   * @return array
   *   The form element.
   */
  protected function buildTagFiltersElement(array $config, string $vid): array {
    $groups = static::normalizeTagFilterGroups($config['groups'] ?? []);
    $term_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $count_selector = ':input[name="settings[override][tag_filters][count]"]';

    $element = [
      '#type' => 'details',
      '#title' => $this->t('Visitor filters'),
      '#description' => $this->t('Let visitors narrow this list by tag. Each filter shows its tags as checkboxes. Results match any checked tag within a filter, and must match every filter that has a checked tag.'),
      '#open' => !empty($groups),
      '#tree' => TRUE,
    ];

    $element['count'] = [
      '#type' => 'select',
      '#title' => $this->t('Number of filters'),
      '#options' => [0 => $this->t('None')] + array_combine(range(1, static::MAX_TAG_FILTERS), range(1, static::MAX_TAG_FILTERS)),
      '#default_value' => count($groups),
    ];

    for ($delta = 0; $delta < static::MAX_TAG_FILTERS; $delta++) {
      $group = $groups[$delta] ?? [];
      $source = isset($group['terms']) ? 'terms' : 'parent';
      $source_selector = ':input[name="settings[override][tag_filters][groups][' . $delta . '][source]"]';

      // Show this filter when the count is greater than its position.
      $visible = [];
      for ($n = $delta + 1; $n <= static::MAX_TAG_FILTERS; $n++) {
        if ($visible) {
          $visible[] = 'or';
        }
        $visible[] = [$count_selector => ['value' => (string) $n]];
      }

      $element['groups'][$delta] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Filter @number', ['@number' => $delta + 1]),
        '#states' => ['visible' => $visible],
      ];
      $element['groups'][$delta]['source'] = [
        '#type' => 'radios',
        '#title' => $this->t('Options'),
        '#options' => [
          'parent' => $this->t('Child tags of a parent tag'),
          'terms' => $this->t('Specific tags'),
        ],
        '#default_value' => $source,
      ];
      $element['groups'][$delta]['parent'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Parent tag'),
        '#description' => $this->t('Visitors choose from the published tags directly under this one. New child tags appear automatically.'),
        '#target_type' => 'taxonomy_term',
        '#selection_settings' => ['target_bundles' => [$vid => $vid]],
        '#default_value' => isset($group['parent']) ? $term_storage->load($group['parent']) : NULL,
        '#states' => ['visible' => [$source_selector => ['value' => 'parent']]],
      ];
      $element['groups'][$delta]['terms'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Tags'),
        '#description' => $this->t('Separate multiple tags with commas.'),
        '#target_type' => 'taxonomy_term',
        '#selection_settings' => ['target_bundles' => [$vid => $vid]],
        '#tags' => TRUE,
        '#maxlength' => 1024,
        '#default_value' => isset($group['terms']) ? $term_storage->loadMultiple($group['terms']) : NULL,
        '#states' => ['visible' => [$source_selector => ['value' => 'terms']]],
      ];
      $element['groups'][$delta]['label'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Label'),
        '#description' => $this->t('Leave blank to use the parent tag\'s name, or "Tags" for specific tags.'),
        '#default_value' => $group['label'] ?? '',
        '#maxlength' => 128,
      ];
    }

    $element['auto_apply'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Apply filters automatically'),
      '#description' => $this->t('Update results as soon as a visitor changes a filter, without clicking Apply.'),
      '#default_value' => !empty($config['auto_apply']),
      '#states' => ['invisible' => [$count_selector => ['value' => '0']]],
    ];

    return $element;
  }

  /**
   * Normalizes visitor tag filter groups from form values or configuration.
   *
   * @param array $groups
   *   Groups as submitted by the block form, or as stored in configuration.
   *
   * @return array
   *   Up to MAX_TAG_FILTERS groups, each either ['parent' => tid,
   *   'label' => string] or ['terms' => [tid, ...], 'label' => string].
   *   Groups with no parent or terms are dropped.
   */
  public static function normalizeTagFilterGroups(array $groups): array {
    $normalized = [];
    foreach ($groups as $group) {
      if (!is_array($group)) {
        continue;
      }
      $label = trim((string) ($group['label'] ?? ''));
      $source = $group['source'] ?? (isset($group['terms']) ? 'terms' : 'parent');

      if ($source === 'terms') {
        $terms = static::extractTermIds($group['terms'] ?? []);
        if ($terms) {
          $normalized[] = ['terms' => $terms, 'label' => $label];
        }
      }
      elseif ($parent = static::extractTermIds($group['parent'] ?? [])[0] ?? NULL) {
        $normalized[] = ['parent' => $parent, 'label' => $label];
      }

      if (count($normalized) === static::MAX_TAG_FILTERS) {
        break;
      }
    }
    return $normalized;
  }

  /**
   * Extracts unique term IDs from autocomplete values or a list of IDs.
   *
   * @param mixed $value
   *   A term ID, a list of term IDs, or entity autocomplete values.
   *
   * @return int[]
   *   The term IDs, in their original order.
   */
  protected static function extractTermIds($value): array {
    $ids = [];
    foreach ((array) $value as $item) {
      $id = is_array($item) ? ($item['target_id'] ?? NULL) : $item;
      if (is_numeric($id) && (int) $id > 0) {
        $ids[(int) $id] = (int) $id;
      }
    }
    return array_values($ids);
  }

  /**
   * Adds visitor tag filter handlers built from block configuration.
   *
   * Handlers are added straight into the display's handler cache, because
   * ViewExecutable::addHandler() only updates options and the cache may
   * already be built by this point.
   *
   * @param array $groups
   *   The tag filter groups, as stored in block configuration.
   */
  protected function addTagFilters(array $groups): void {
    $base = $this->getTagFilterBase();
    if (!$base) {
      return;
    }
    $vid = $base['vid'] ?? 'tags';

    // Pick up renamed, new or re-parented tags without a cache clear.
    $this->view->element['#cache']['tags'][] = 'taxonomy_term_list:' . $vid;

    $filters = $this->getOption('filters');
    $handlers = &$this->getHandlers('filter');
    $manager = \Drupal::service('plugin.manager.views.filter');

    foreach (static::normalizeTagFilterGroups($groups) as $delta => $group) {
      if (isset($group['parent'])) {
        [$parent_label, $terms] = $this->loadChildTerms($group['parent'], $vid);
        $label = $group['label'] !== '' ? $group['label'] : $parent_label;
      }
      else {
        $terms = $group['terms'];
        $label = $group['label'];
      }
      if (!$terms) {
        continue;
      }

      $id = "tag_filter_$delta";
      $info = static::buildTagFilterOptions($base, $delta, $terms, $label !== '' ? $label : (string) $this->t('Tags'));
      $handler = $manager->getHandler($info);
      $handler->init($this->view, $this, $info);
      // init() drops options the plugin doesn't define, so set these after.
      // ctools_views hides exposed widgets without value_exposed_to_user.
      $handler->options['value_exposed_to_user'] = TRUE;
      // See layout_builder_custom_form_views_exposed_form_alter().
      $handler->options['list_block_checkboxes'] = TRUE;
      $handlers[$id] = $handler;
      $filters[$id] = $info;
    }

    $this->setOption('filters', $filters);
  }

  /**
   * Builds options for one visitor tag filter handler.
   *
   * @param array $base
   *   The options of the view filter to clone.
   * @param int $delta
   *   The filter's position in the block.
   * @param int[] $terms
   *   The term IDs visitors can choose from.
   * @param string $label
   *   The label shown to visitors.
   *
   * @return array
   *   The filter handler options.
   */
  public static function buildTagFilterOptions(array $base, int $delta, array $terms, string $label): array {
    $info = NestedArray::mergeDeep($base, [
      'id' => "tag_filter_$delta",
      'exposed' => TRUE,
      'operator' => 'or',
      'type' => 'select',
      'expose' => [
        'identifier' => "tags_$delta",
        'operator_id' => "tags_{$delta}_op",
        'label' => $label,
        'multiple' => TRUE,
        'required' => FALSE,
        // Limit the options to the selected terms.
        'reduce' => TRUE,
        'use_operator' => FALSE,
        'remember' => FALSE,
      ],
    ]);
    // mergeDeep() would combine the value arrays; the term list must replace.
    $info['value'] = array_combine($terms, $terms);
    return $info;
  }

  /**
   * Loads a parent term's label and its published, viewable direct children.
   *
   * @param int $parent
   *   The parent term ID.
   * @param string $vid
   *   The vocabulary ID.
   *
   * @return array
   *   A two-item array: the parent's label (or '' if it can't be loaded) and
   *   a list of child term IDs, ordered by weight then name.
   */
  protected function loadChildTerms(int $parent, string $vid): array {
    $storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $parent_term = $storage->load($parent);
    if (!$parent_term || $parent_term->bundle() !== $vid || !$parent_term->access('view')) {
      return ['', []];
    }

    $children = [];
    foreach ($storage->loadTree($vid, $parent, 1, TRUE) as $child) {
      if ($child->isPublished() && $child->access('view')) {
        $children[] = (int) $child->id();
      }
    }
    return [$parent_term->label(), $children];
  }

  /**
   * Get Layout Builder Styles from the form state.
   *
   * @see _layout_builder_styles_prepare_styles_for_saving()
   *
   * @return array
   *   Returns layout builder styles for this block form.
   */
  protected function getLayoutBuilderStyles(array $form, FormStateInterface $form_state): array {
    $styles = [];
    foreach ($form as $id => $el) {
      if (strpos($id, 'layout_builder_style_') === 0) {
        $value = $form_state->getValue($id);
        if ($value) {
          if (is_array($value)) {
            $styles += $value;
          }
          else {
            $styles[] = $value;
          }
        }
      }
    }
    return $styles;
  }

}
