/**
 * @file
 * Reset button for visitor tag filters on list blocks.
 */

((Drupal, once) => {
  Drupal.behaviors.listBlockTagFilterReset = {
    attach(context) {
      once('list-block-tag-filter-reset', '[data-list-block-tag-filter-reset]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const form = button.closest('form');
          form.querySelectorAll('.list-block-tag-filter input[type="checkbox"]').forEach((checkbox) => {
            checkbox.checked = false;
          });
          // Submit through the Apply button so Views handles it, via AJAX
          // when the view uses it.
          form.querySelector('.form-actions [type="submit"]').click();
        });
      });
    },
  };
})(Drupal, once);
