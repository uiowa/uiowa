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

    // Only administrators can change the option. Webmasters see a notice when
    // it has been set.
    $access = \Drupal::service('uiowa_core.access_checker')->access(\Drupal::currentUser()->getAccount());
    if ($access->isForbidden()) {
      $checkbox = &$form['submit_settings']['submit__full_width'];
      if (!empty($form_state->get('element_properties')['submit__full_width'])) {
        $checkbox['#disabled'] = TRUE;
        $checkbox['#description'] = $this->t('The full-width submit button has been set for this form. Contact an administrator to change it.');
      }
      else {
        $checkbox['#access'] = FALSE;
      }
    }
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
