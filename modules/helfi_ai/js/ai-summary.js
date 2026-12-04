/**
 * @file
 * Streams the AI summary into the AI summary field.
 */
((Drupal, once) => {

  /**
   * Switches the summary controls between the empty and filled states.
   *
   * @param {HTMLElement} wrapper
   *   The summary widget wrapper.
   * @param {boolean} hasSummary
   *   Whether the editor holds a summary.
   */
  const setSummaryState = (wrapper, hasSummary) => {
    const generate = wrapper.querySelector('[name^="ai_summary_generate_"]');

    generate.value = hasSummary
      ? generate.dataset.aiSummaryLabelRegenerate
      : generate.dataset.aiSummaryLabelGenerate;
    if (hasSummary) {
      generate.dataset.aiSummaryConfirm = generate.dataset.aiSummaryRegenerateConfirm;
    } else {
      delete generate.dataset.aiSummaryConfirm;
    }
    wrapper.querySelector('[data-ai-summary-description="empty"]').classList.toggle('is-hidden', hasSummary);
    wrapper.querySelector('[data-ai-summary-description="filled"]').classList.toggle('is-hidden', !hasSummary);
    wrapper.querySelector('[data-ai-summary-remove]').classList.toggle('is-hidden', !hasSummary);
  };

  Drupal.behaviors.helfiAiSummary = {
    attach(context) {
      // Confirm before replacing an existing summary.
      once('ai-summary-confirm', '[name^="ai_summary_generate_"]', context).forEach((button) => {
        button.addEventListener(
          'click',
          (event) => {
            const message = button.dataset.aiSummaryConfirm;
            if (message && !window.confirm(message)) {
              event.preventDefault();
              event.stopImmediatePropagation();
            }
          },
          true,
        );
      });

      // Empty and hide the summary.
      once('ai-summary-remove', '[data-ai-summary-remove]', context).forEach((button) => {
        button.addEventListener('click', () => {
          const wrapper = button.closest('[id^="ai-summary-"]');
          const textarea = wrapper.querySelector('textarea[data-ckeditor5-id]');

          Drupal.CKEditor5Instances.get(textarea.dataset.ckeditor5Id).setData('');
          wrapper.querySelector('[data-ai-summary-editor]').classList.add('hidden');
          setSummaryState(wrapper, false);
        });
      });
    },
  };

  /**
   * Streams the summary into the editor, showing items as they complete.
   *
   * Core AJAX waits for the returned promise, so the button can't be
   * clicked again while the summary is streaming.
   */
  Drupal.AjaxCommands.prototype.helfiAiSummaryStream = async (_ajax, response) => {
    const wrapper = document.getElementById(response.wrapperId);
    const button = wrapper.querySelector('[name^="ai_summary_generate_"]');
    const remove = wrapper.querySelector('[data-ai-summary-remove]');
    const textarea = wrapper.querySelector('textarea[data-ckeditor5-id]');
    const editor = Drupal.CKEditor5Instances.get(textarea.dataset.ckeditor5Id);
    const hiddenBox = textarea.closest('.hidden');
    const previous = editor.getData();

    wrapper.querySelector('.messages--error')?.remove();
    button.insertAdjacentHTML(
      'afterend',
      Drupal.theme('ajaxProgressThrobber', Drupal.t('Generating summary…', {}, { context: 'Helfi AI' })),
    );
    const throbber = button.nextElementSibling;
    button.disabled = true;
    remove.disabled = true;
    hiddenBox?.classList.remove('hidden');
    editor.enableReadOnlyMode('helfi-ai-summary');

    try {
      const stream = await fetch(response.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': response.csrfToken },
        body: JSON.stringify({ text: response.text, langcode: response.langcode }),
      });
      if (!stream.ok) {
        throw new Error(`Summary request failed: ${stream.status}`);
      }

      let result = null;
      await Drupal.helfiAi.readEvents(stream, (data) => {
        if (data.error) {
          throw new Error('Summary failed.');
        }
        if (data.items) {
          editor.setData(`<ul>${data.items.map((item) => `<li>${Drupal.checkPlain(item)}</li>`).join('')}</ul>`);
        }
        if (data.done) {
          result = data.result;
        }
      });
      if (result === null) {
        throw new Error('Summary stream ended early.');
      }

      editor.setData(result);
      setSummaryState(wrapper, true);
    } catch {
      editor.setData(previous);
      hiddenBox?.classList.add('hidden');
      wrapper.insertAdjacentHTML(
        'afterbegin',
        `<p class="messages messages--error">${Drupal.t('Could not complete the AI request. Please try again.', {}, { context: 'Helfi AI' })}</p>`,
      );
    } finally {
      throbber.remove();
      button.disabled = false;
      remove.disabled = false;
      editor.disableReadOnlyMode('helfi-ai-summary');
    }
  };
})(Drupal, once);
