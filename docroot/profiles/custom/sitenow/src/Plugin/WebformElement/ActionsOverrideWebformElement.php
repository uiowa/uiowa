<?php

namespace Drupal\sitenow\Plugin\WebformElement;

use Drupal\Core\Form\FormStateInterface;
use Drupal\webform\Plugin\WebformElement\WebformActions;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Overrides the actions element to offer a full-width submit button option.
 *
 * Replaces custom CSS and attributes on the submit button with a supported
 * option that uses the UIDS button class.
 */
class ActionsOverrideWebformElement extends WebformActions {

  /**
   * {@inheritdoc}
   */
  protected function defineDefaultProperties() {
    return parent::defineDefaultProperties() + [
      'submit__full_width' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);
    $form['submit_settings']['submit__full_width'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Full-width submit button'),
      '#return_value' => TRUE,
      '#weight' => -5,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function prepare(array &$element, ?WebformSubmissionInterface $webform_submission = NULL) {
    parent::prepare($element, $webform_submission);
    if (!empty($element['#submit__full_width'])) {
      $element['#submit__attributes']['class'][] = 'button--full-width';
    }
  }

}
