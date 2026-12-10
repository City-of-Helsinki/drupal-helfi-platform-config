((Drupal, once) => {
  /**
   * Switches between the similar content tabs.
   */
  Drupal.behaviors.helfiSearchSimilarContent = {
    attach(context) {
      // Include the context, which is the root element in the dialog.
      const roots = context.matches?.('[data-similar-content]') ? [context] : context.querySelectorAll('[data-similar-content]');

      once('similar-content', roots).forEach((root) => {
        const tabs = root.querySelectorAll('[data-similar-content-tab]');

        tabs.forEach((tab) => {
          tab.addEventListener('click', () => {
            const index = tab.dataset.similarContentTab;

            tabs.forEach((other) => {
              other.setAttribute('aria-selected', String(other === tab));
              other.classList.toggle('helfi-dialog__nav-link--active', other === tab);
            });
            root.querySelectorAll('[data-similar-content-panel]').forEach((panel) => {
              panel.hidden = panel.dataset.similarContentPanel !== index;
            });
          });
        });
      });
    },
  };
})(Drupal, once);
