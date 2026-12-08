<?php

namespace Drupal\safety_core;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Form\FormStateInterface;

/**
 * Limits date form elements to today or earlier.
 */
class DateLimit {

  /**
   * Adds a max of today and a matching server-side check to a date element.
   *
   * @param array $element
   *   A date form element.
   *
   * @return array
   *   The element.
   */
  public static function notFuture(array $element): array {
    $element['#attributes']['max'] = static::today();
    $element['#element_validate'][] = [static::class, 'validateNotFuture'];
    // Cron invalidates time:daily, which refreshes the max on cached pages.
    $element['#cache']['tags'][] = 'time:daily';
    return $element;
  }

  /**
   * Element validate callback for notFuture().
   */
  public static function validateNotFuture(array &$element, FormStateInterface $form_state): void {
    if ($element['#value'] && $element['#value'] > static::today()) {
      $form_state->setError($element, t('@title cannot be in the future.', [
        '@title' => $element['#title'],
      ]));
    }
  }

  /**
   * Today's date in Y-m-d format.
   */
  protected static function today(): string {
    return (new DrupalDateTime('today'))->format('Y-m-d');
  }

}
