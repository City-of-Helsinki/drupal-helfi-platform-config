((Drupal, once) => {
  const markClass = 'similar-content__mark';

  /**
   * Removes the marks from an element.
   */
  const unmark = (element) => {
    element.querySelectorAll(`.${markClass}`).forEach((mark) => {
      mark.replaceWith(...mark.childNodes);
    });
    element.normalize();
  };

  /**
   * Marks the texts in an element.
   */
  const mark = (element, texts) => {
    texts.forEach((text) => {
      const needle = text.replace(/\s+/g, '');
      if (!needle) {
        return;
      }

      // Compare the text without whitespace and headings.
      const characters = [];
      const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
      while (walker.nextNode()) {
        const node = walker.currentNode;
        if (!node.parentElement.closest('h1, h2, h3, h4, h5, h6')) {
          for (let offset = 0; offset < node.data.length; offset++) {
            if (!/\s/.test(node.data[offset])) {
              characters.push({ node, offset });
            }
          }
        }
      }

      const start = characters.map(({ node, offset }) => node.data[offset]).join('').indexOf(needle);
      if (start === -1) {
        return;
      }

      const ranges = new Map();
      characters.slice(start, start + needle.length).forEach(({ node, offset }) => {
        ranges.set(node, { start: ranges.get(node)?.start ?? offset, end: offset + 1 });
      });

      ranges.forEach(({ start: from, end }, node) => {
        // Skip text that is already marked.
        if (node.parentElement.closest(`.${markClass}`)) {
          return;
        }

        const range = document.createRange();
        range.setStart(node, from);
        range.setEnd(node, end);
        const wrapper = document.createElement('mark');
        wrapper.className = markClass;
        range.surroundContents(wrapper);
      });
    });
  };

  /**
   * Scrolls the first mark of an element into view.
   */
  const scrollToMark = (element) => {
    const first = element.querySelector(`.${markClass}`);
    const content = element.closest('.similar-content__content');
    if (!first || !content) {
      return;
    }

    const markRect = first.getBoundingClientRect();
    const contentRect = content.getBoundingClientRect();
    if (markRect.top < contentRect.top || markRect.bottom > contentRect.bottom) {
      content.scrollTop += markRect.top - contentRect.top;
    }
  };

  /**
   * Shows a similar page and marks the matching texts.
   */
  const show = (root, index, scroll = true) => {
    root.querySelectorAll('[data-similar-content-tab]').forEach((tab) => {
      const active = tab.dataset.similarContentTab === index;
      tab.setAttribute('aria-selected', String(active));
      tab.classList.toggle('helfi-dialog__nav-link--active', active);
    });

    const panels = [...root.querySelectorAll('[data-similar-content-panel]')];
    panels.forEach((other) => {
      other.hidden = other.dataset.similarContentPanel !== index;
    });
    const panel = panels.find((other) => !other.hidden);
    if (!panel) {
      return;
    }

    const matches = JSON.parse(panel.dataset.similarContentMatches || '[]');
    const page = root.querySelector('[data-similar-content-page]');
    const text = panel.querySelector('.similar-content__text');

    [
      [page, matches.map((match) => match.source)],
      [text, matches.map((match) => match.target)],
    ].forEach(([element, texts]) => {
      if (element) {
        unmark(element);
        mark(element, texts);
        if (scroll) {
          scrollToMark(element);
        }
      }
    });
  };

  /**
   * Switches between the similar content tabs.
   */
  Drupal.behaviors.helfiSearchSimilarContent = {
    attach(context) {
      // Include the context, which is the root element in the dialog.
      const roots = context.matches?.('[data-similar-content]') ? [context] : context.querySelectorAll('[data-similar-content]');

      once('similar-content', roots).forEach((root) => {
        root.querySelectorAll('[data-similar-content-tab]').forEach((tab) => {
          tab.addEventListener('click', () => show(root, tab.dataset.similarContentTab));
        });

        show(root, '0', false);

        root.parentElement?.addEventListener('dialogContentResize', () => {
          root.querySelectorAll('[data-similar-content-page], [data-similar-content-panel]:not([hidden]) .similar-content__text').forEach(scrollToMark);
        }, { once: true });
      });
    },
  };
})(Drupal, once);
