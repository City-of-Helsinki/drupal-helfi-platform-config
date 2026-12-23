((Drupal, once, LocalStorageManager) => {
  const STORAGE_KEY = 'hidden-helfi-admin-notifications';
  const storageManager = new LocalStorageManager('helfi-settings');

  const hideNotificationElement = (item) => {
    const list = item.closest('.entity-notification');
    item.remove();
    if (list && !list.querySelector('.entity-notifications__item')) {
      list.remove();
    }
  };

  const updateLocalStorage = (key) => {
    const [entityType, id, langcode, _, noticeType] = key.split(':');

    // Remove the old item from localstorage if one exists.
    const hidden = storageManager.getValues(STORAGE_KEY) ?? [];
    const match = hidden.filter((item) => {
      if (item.split(':').length !== 5) {
        return false;
      }
      const parts = item.split(':');
      return parts[0] === entityType && parts[1] === id && parts[2] === langcode && parts[4] === noticeType;
    });
    console.log('mmm', match);
    match.length > 0 && storageManager.removeValue(STORAGE_KEY, match[0]);

    storageManager.addValue(STORAGE_KEY, key);
  };

  Drupal.behaviors.helfiEntityNotifications = {
    attach(context) {
      const hidden = storageManager.getValues(STORAGE_KEY) ?? [];
      once('helfi-entity-notification', '[data-notification-key]', context).forEach((item) => {
        const { notificationKey } = item.dataset;
        if (hidden.includes(notificationKey)) {
          hideNotificationElement(item);
          return;
        }

        const button = item.querySelector('.entity-notifications__hide');
        if (!button) {
          return;
        }
        button.hidden = false;

        button.addEventListener('click', () => {
          updateLocalStorage(notificationKey);
          hideNotificationElement(item);
        });
      });
    },
  };
})(Drupal, once, Drupal.LocalStorageManager);
