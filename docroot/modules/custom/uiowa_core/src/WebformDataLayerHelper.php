<?php

namespace Drupal\uiowa_core;

use Drupal\Component\Utility\Crypt;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Form\FormStateInterface;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Pushes a dataLayer event when a webform submission is confirmed.
 *
 * @see \Drupal\uiowa_core\EventSubscriber\WebformDataLayerSubscriber
 * @see uiowa_core_page_attachments()
 */
class WebformDataLayerHelper {

  /**
   * The dataLayer event name.
   */
  const EVENT = 'webform_confirmed';

  /**
   * The session key that holds queued events.
   */
  const SESSION_KEY = 'uiowa_core_webform_datalayer';

  /**
   * The webform actions that can complete a submission.
   */
  const COMPLETING_ACTIONS = ['submit', 'wizard_next', 'preview_next'];

  /**
   * Adds the submit handler to webform actions that can complete a submission.
   *
   * @param array $form
   *   The webform submission form.
   */
  public static function formAlter(array &$form): void {
    foreach (static::COMPLETING_ACTIONS as $action) {
      if (isset($form['actions'][$action]['#submit'])) {
        $form['actions'][$action]['#submit'][] = [static::class, 'submit'];
      }
    }
  }

  /**
   * Queues the dataLayer event for a newly completed submission.
   *
   * @param array $form
   *   The webform submission form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function submit(array &$form, FormStateInterface $form_state): void {
    if ($form_state->hasAnyErrors()) {
      return;
    }

    /** @var \Drupal\webform\WebformSubmissionInterface $submission */
    $submission = $form_state->getFormObject()->getEntity();

    // Unsaved covers webforms with results disabled.
    $new_states = [
      WebformSubmissionInterface::STATE_UNSAVED,
      WebformSubmissionInterface::STATE_COMPLETED,
      WebformSubmissionInterface::STATE_CONVERTED,
    ];

    if (!$submission->isCompleted() || !in_array($submission->getState(), $new_states, TRUE)) {
      return;
    }

    // The event can't follow a redirect off this site or to a file, so don't
    // leave it queued for the user's next page view.
    $request = \Drupal::request();
    $response = $form_state->getResponse();
    if ($response instanceof RedirectResponse && !static::isSitePage($response->getTargetUrl(), $request)) {
      return;
    }

    $session = $request->getSession();
    $events = $session->get(static::SESSION_KEY, []);

    // Grab the webform_id to send.
    // Submitted values are deliberately left out to avoid sending PII.
    // The id lets the browser skip events it already pushed, e.g. when
    // back/forward re-renders a page from the browser's history cache.
    $events[] = [
      'id' => Crypt::randomBytesBase64(8),
      'data' => [
        'event' => static::EVENT,
        'webform_id' => $submission->getWebform()->id(),
      ],
    ];

    $session->set(static::SESSION_KEY, $events);
  }

  /**
   * Removes and returns queued events.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   *
   * @return array
   *   The queued dataLayer events.
   */
  public static function pop(Request $request): array {
    // Check the session even without a session cookie, since the submission
    // may have started it during this request. Drupal won't persist an empty
    // session, so this doesn't create one for other anonymous visitors.
    if (!$request->hasSession()) {
      return [];
    }

    $session = $request->getSession();
    $events = $session->get(static::SESSION_KEY, []);

    if ($events) {
      $session->remove(static::SESSION_KEY);
    }

    return $events;
  }

  /**
   * Determines whether a URL is a page on this site.
   *
   * @param string $url
   *   The URL.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   *
   * @return bool
   *   FALSE if the URL is external to this site or points to a file.
   */
  protected static function isSitePage(string $url, Request $request): bool {
    if (UrlHelper::isExternal($url) && !UrlHelper::externalIsLocal($url, $request->getSchemeAndHttpHost())) {
      return FALSE;
    }

    // Drupal page paths don't end in a file extension.
    $path = parse_url($url, PHP_URL_PATH) ?? '';
    return !preg_match('/\.[a-z0-9]{2,5}$/i', $path);
  }

}
