/**
 * @file
 * Pushes confirmed webform submission events to the dataLayer.
 */
(function (Drupal, drupalSettings, once) {
  const storageKey = 'uiowaWebformDataLayer';

  // Records an event id for this tab. Returns FALSE if it was already pushed,
  // e.g. when back/forward re-runs a page from the browser's history cache.
  function markPushed(id) {
    try {
      const pushed = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
      if (pushed.includes(id)) {
        return false;
      }
      pushed.push(id);
      sessionStorage.setItem(storageKey, JSON.stringify(pushed.slice(-20)));
    }
    catch (e) {
      // Storage unavailable; push anyway.
    }
    return true;
  }

  function push(events) {
    window.dataLayer = window.dataLayer || [];
    events.forEach(({ id, data }) => {
      if (markPushed(id)) {
        window.dataLayer.push(data);
      }
    });
  }

  // Events queued before a full page load.
  Drupal.behaviors.uiowaWebformDataLayer = {
    attach(context) {
      if (once('uiowaWebformDataLayer', 'html', context).length) {
        push(drupalSettings.uiowaWebformDataLayer?.events ?? []);
      }
    }
  };

  // Events delivered in an AJAX response.
  Drupal.AjaxCommands.prototype.uiowaWebformDataLayerPush = function (ajax, response) {
    push(response.events);
  };
}(Drupal, drupalSettings, once));
