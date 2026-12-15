/**
 * @file Add the Check tone toolbar button and comparison dialog.
 */

import { Plugin } from 'ckeditor5/src/core';
import { ButtonView } from 'ckeditor5/src/ui';
import { diffArrays } from 'diff';
import icon from '../../../../icons/aiToneCheck.svg';

// Every editor on the page shares one page check.
let pageCheckStarted = false;

// Split HTML into tag, whitespace, and word tokens.
const tokenizeHtml = (html) => {
	return html.match(/<[^>]+>|\s+|[^<\s]+/g) ?? [];
};

export default class aiToneCheckUi extends Plugin {
	static get pluginName() {
		return 'aiToneCheckUi';
	}

	init() {
		const { editor } = this;

		editor.ui.componentFactory.add('aiToneCheck', (locale) => {
			const button = new ButtonView(locale);
			button.set({
				label: Drupal.t('Check tone', {}, { context: 'Helfi AI' }),
				icon,
				tooltip: true,
			});
			this.listenTo(button, 'execute', () => this._checkTone());

			// Disable the button when the editor is empty.
			const updateState = () => {
				button.isEnabled = editor.model.hasContent(editor.model.document.getRoot());
			};
			updateState();
			this.listenTo(editor, 'ready', updateState);
			this.listenTo(editor.model.document, 'change:data', updateState);
			return button;
		});

		if (new URLSearchParams(window.location.search).get('helfi_ai') === 'tone_check') {
			// Run after core has registered the editor instance.
			editor.on('ready', () => setTimeout(() => this._startPageCheck()));
		}
	}

	/**
	 * Check the tone of the current text.
	 */
	_checkTone() {
		if (this.editor.getData().trim()) {
			this._openCheck([this.editor], Drupal.t('Check tone', {}, { context: 'Helfi AI' }));
		}
	}

	/**
	 * Request the rewrite of the text and return it once complete.
	 */
	async _fetchTone(editor, text, controller, onDelta) {
		const config = editor.config.get('aiToneCheck') || {};
		const response = await fetch(config.endpoint, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-CSRF-Token': config.csrfToken,
			},
			body: JSON.stringify({
				text,
				langcode: config.langcode,
			}),
			signal: controller.signal,
		});
		if (!response.ok) {
			throw new Error(`Tone check request failed: ${response.status}`);
		}

		let result = null;
		await Drupal.helfiAi.readEvents(response, (data) => {
			if (data.error) {
				throw new Error('Tone check failed.');
			}
			if (data.delta) {
				onDelta(data.delta);
			}
			if (data.done) {
				result = data.result;
			}
		});
		if (result === null) {
			throw new Error('Tone check stream ended early.');
		}
		return result;
	}

	/**
	 * Check the tone of every text on the page once every editor is ready.
	 */
	_startPageCheck() {
		const ids = [...document.querySelectorAll('[data-ckeditor5-id]')].map((element) => element.dataset.ckeditor5Id);

		if (pageCheckStarted || !ids.every((id) => Drupal.CKEditor5Instances.has(id))) {
			return;
		}
		pageCheckStarted = true;

		// Open the check only once per link.
		const url = new URL(window.location.href);
		url.searchParams.delete('helfi_ai');
		window.history.replaceState(window.history.state, '', url);

		const editors = ids
			.map((id) => Drupal.CKEditor5Instances.get(id))
			.filter(
				(editor) =>
					editor.plugins.has('aiToneCheckUi') &&
					editor.ui.view.element?.offsetParent !== null &&
					editor.getData().trim(),
			);

		if (!editors.length) {
			return;
		}

		this._openCheck(
			editors,
			Drupal.formatPlural(
				editors.length,
				'The tone check suggestions (1 suggestion on this page)',
				'The tone check suggestions (@count suggestions on this page)',
				{},
				{ context: 'Helfi AI' },
			),
			true,
		);
	}

	/**
	 * Open the tone check dialog for the given editors.
	 */
	_openCheck(editors, title, summary = false) {
		this._sections = editors.map((editor) => ({ editor, load: null, suggestion: undefined }));
		this._pageCheck = summary;

		const controller = new AbortController();
		this._controller = controller;
		this._element = document.createElement('div');
		this._element.innerHTML = '<div class="helfi-dialog__layout ai-tone"><div class="ai-tone__section"></div></div>';

		// Stop the running checks when the dialog closes.
		this._element.addEventListener(
			'dialog:afterclose',
			() => {
				controller.abort();
				if (summary) {
					this._showSummary();
				}
				window.jQuery(this._element).remove();
			},
			{ once: true },
		);

		// List the texts when there is more than one.
		if (editors.length > 1) {
			const nav = document.createElement('nav');
			nav.className = 'helfi-dialog__nav';
			editors.forEach((_editor, index) => {
				const link = document.createElement('button');
				link.type = 'button';
				link.className = 'helfi-dialog__nav-link';
				link.autofocus = index === 0;
				link.innerHTML = `<span>${Drupal.t('@number. suggestion', { '@number': index + 1 }, { context: 'Helfi AI' })}</span>`;
				link.addEventListener('click', () => this._selectSection(index));
				nav.append(link);
			});
			this._element.firstElementChild.prepend(nav);
		}

		this._dialog = Drupal.dialog(this._element, {
			title,
			width: '90vw',
			// Keep the height fixed while the suggestions load.
			height: Math.round((window.innerHeight - Drupal.displace.offsets.top - Drupal.displace.offsets.bottom) * 0.95),
			classes: {
				'ui-dialog': 'helfi-dialog',
				'ui-dialog-titlebar': 'helfi-dialog__header',
				'ui-dialog-title': 'helfi-dialog__title',
				'ui-dialog-titlebar-close': 'helfi-dialog__close',
				'ui-dialog-content': 'helfi-dialog__body',
			},
		});
		this._dialog.showModal();

		// Check every text in the background.
		this._sections.forEach((section, index) => {
			section.load = this._loadSection(section, controller);
			section.load.then(() => this._markSection(index)).catch(() => {});
		});
		this._selectSection(0);
	}

	/**
	 * Show the suggestion of a text, checking its tone on first open.
	 */
	async _selectSection(index) {
		const controller = this._controller;
		const root = this._element;
		const container = root.querySelector('.ai-tone__section');
		const section = this._sections[index];
		this._activeSection = index;

		root.querySelectorAll('.helfi-dialog__nav-link').forEach((link, i) => {
			link.classList.toggle('helfi-dialog__nav-link--active', i === index);
		});

		if (section.suggestion === undefined) {
			section.load ??= this._loadSection(section, controller);

			// Show the original and the rewrite while it streams.
			const element = this._comparisonElement();
			const pane = element.querySelector('[data-pane="comparison-suggestion"]');
			element.querySelector('[data-pane="comparison-original"]').innerHTML = section.original;
			element
				.querySelector('.helfi-dialog__actions')
				.append(this._statusElement(Drupal.t('Checking the tone of the content…', {}, { context: 'Helfi AI' }), true));
			container.replaceChildren(element);

			section.onDelta = () => {
				pane.innerHTML = section.streamed;
			};
			section.onDelta();

			try {
				await section.load;
				this._markSection(index);
			} catch {
				section.load = null;
				if (!controller.signal.aborted && this._activeSection === index) {
					container.replaceChildren(
						this._statusElement(
							Drupal.t('Could not complete the AI request. Please try again.', {}, { context: 'Helfi AI' }),
						),
					);
				}
				return;
			}
			if (controller.signal.aborted || this._activeSection !== index) {
				return;
			}
		}

		let element;
		if (section.suggestion) {
			element = this._suggestionElement(index);
		} else {
			// Show the original text without the suggestion column.
			element = this._comparisonElement();
			element.querySelector('[data-pane="comparison-suggestion"]').closest('.helfi-dialog__column').remove();
			element.querySelector('[data-pane="comparison-original"]').innerHTML = section.original;
			const message = document.createElement('span');
			message.className = 'ai-tone__decision';
			message.textContent = Drupal.t('There are no suggestions for improving the tone.', {}, { context: 'Helfi AI' });
			element.querySelector('.helfi-dialog__actions').append(message);
		}
		container.replaceChildren(element);

		// Focus the first action when the dialog has a single text.
		if (this._sections.length === 1) {
			element.querySelector('.helfi-dialog__actions .button')?.focus();
		}
	}

	/**
	 * Check the tone of a text and store the rewrite if it differs.
	 */
	async _loadSection(section, controller) {
		const text = section.editor.getData();
		const original = this._previewHtml(text, section.editor);
		section.original = original;
		section.streamed = '';
		const result = await this._fetchTone(section.editor, text, controller, (delta) => {
			section.streamed += delta;
			section.onDelta?.();
		});
		const rewrite = this._previewHtml(result, section.editor);

		section.suggestion = rewrite === original ? null : { original, suggestion: rewrite, status: 'pending' };
	}

	/**
	 * Show the result of a text in the sidebar.
	 */
	_markSection(index) {
		this._updateDone();
		const { suggestion } = this._sections[index];
		const state = suggestion === null ? 'unchanged' : suggestion?.status;
		const icons = {
			accepted: 'check-circle-fill',
			rejected: 'cross-circle-fill',
			unchanged: 'minus-circle',
		};
		const labels = {
			accepted: Drupal.t('Accepted', {}, { context: 'Helfi AI' }),
			rejected: Drupal.t('Rejected', {}, { context: 'Helfi AI' }),
			unchanged: Drupal.t('No changes', {}, { context: 'Helfi AI' }),
		};

		const link = this._element.querySelectorAll('.helfi-dialog__nav-link')[index];
		link?.querySelector('.ai-tone__section-status')?.remove();
		if (!icons[state] || !link) {
			return;
		}
		link.insertAdjacentHTML(
			'beforeend',
			`<span class="ai-tone__section-status ai-tone__section-status--${state}"><span class="hel-icon hel-icon--${icons[state]}" aria-hidden="true"></span><span class="visually-hidden">${labels[state]}</span></span>`,
		);
	}

	/**
	 * Mark the page tone check done once every text is decided.
	 */
	_updateDone() {
		const input = document.querySelector('input[name="helfi_ai_tone_check_done"]');
		if (!input || !this._pageCheck) {
			return;
		}
		// Texts without suggestions count as decided.
		const decided = this._sections.every(
			({ suggestion }) => suggestion === null || ['accepted', 'rejected'].includes(suggestion?.status),
		);
		input.value = decided ? '1' : '';
	}

	/**
	 * Build the suggestion and original columns with an actions bar.
	 */
	_comparisonElement() {
		const element = document.createElement('div');
		element.className = 'ai-tone__suggestion';
		element.innerHTML = `
			<div class="helfi-dialog__columns">
				<div class="helfi-dialog__column helfi-dialog__column--highlight">
					<h3 class="helfi-dialog__heading">${Drupal.t('Suggestion', {}, { context: 'Helfi AI' })}</h3>
					<div class="ai-tone__pane ck-content" data-pane="comparison-suggestion"></div>
				</div>
				<div class="helfi-dialog__column">
					<h3 class="helfi-dialog__heading">${Drupal.t('Original', {}, { context: 'Helfi AI' })}</h3>
					<div class="ai-tone__pane ck-content" data-pane="comparison-original"></div>
				</div>
			</div>
			<div class="form-actions helfi-dialog__actions"></div>`;
		return element;
	}

	/**
	 * Build a suggestion with its original text and actions.
	 */
	_suggestionElement(index) {
		const { editor, suggestion } = this._sections[index];
		const element = this._comparisonElement();

		const panes = [...element.querySelectorAll('.ai-tone__pane')];
		const [suggestionPane, originalPane] = panes;

		// Show the changes in both texts.
		const renderDiff = () => {
			const diffHtml = this._diffHtml(suggestion.original, suggestion.suggestion);
			suggestionPane.innerHTML = diffHtml;
			originalPane.innerHTML = diffHtml;
		};
		renderDiff();

		// Scroll both texts together. Only the pane the user interacts with
		// drives the sync, so the follower's own scroll events never write back
		// and interrupt the driver's smooth or momentum scrolling.
		let driver = null;
		panes.forEach((pane, i) => {
			const other = panes[1 - i];
			['pointerenter', 'pointerdown', 'wheel', 'touchstart', 'keydown', 'focusin'].forEach((type) => {
				pane.addEventListener(
					type,
					() => {
						driver = pane;
					},
					{ passive: true },
				);
			});
			pane.addEventListener(
				'scroll',
				() => {
					if (driver !== pane) {
						return;
					}
					const range = pane.scrollHeight - pane.clientHeight;
					other.scrollTop = range > 0 ? (pane.scrollTop / range) * (other.scrollHeight - other.clientHeight) : 0;
				},
				{ passive: true },
			);
		});

		const actions = element.querySelector('.helfi-dialog__actions');
		const showStatus = () => {
			const status = document.createElement('span');
			status.className = 'ai-tone__decision';
			status.textContent =
				suggestion.status === 'accepted'
					? Drupal.t('Suggestion accepted.', {}, { context: 'Helfi AI' })
					: Drupal.t('Suggestion rejected.', {}, { context: 'Helfi AI' });

			// Restore the text and show the suggestion actions again.
			const revert = this._actionButton(
				Drupal.t('Revert the suggestion', {}, { context: 'Helfi AI' }),
				'secondary button--revert',
				() => {
					if (suggestion.status === 'accepted') {
						editor.setData(suggestion.previous);
					}
					suggestion.status = 'pending';
					this._markSection(index);
					this._selectSection(index);
				},
				'refresh',
			);
			actions.replaceChildren(status, revert);
		};

		if (suggestion.status !== 'pending') {
			showStatus();
			return element;
		}

		const editButton = document.createElement('button');
		editButton.type = 'button';
		editButton.className = 'button';
		editButton.innerHTML = '<span class="hel-icon hel-icon--pen" aria-hidden="true"></span><span></span>';
		const editLabel = editButton.lastElementChild;
		editLabel.textContent = Drupal.t('Edit suggestion', {}, { context: 'Helfi AI' });

		// Store the edited text through the editor conversion.
		suggestionPane.addEventListener('input', () => {
			suggestion.suggestion = this._previewHtml(suggestionPane.innerHTML, editor);
		});

		const stopEditing = () => {
			if (!suggestionPane.isContentEditable) {
				return;
			}
			suggestionPane.contentEditable = 'false';
			suggestionPane.classList.remove('ai-tone__pane--editing');
			editLabel.textContent = Drupal.t('Edit suggestion', {}, { context: 'Helfi AI' });
			renderDiff();
		};

		editButton.addEventListener('click', () => {
			if (suggestionPane.isContentEditable) {
				stopEditing();
				return;
			}
			suggestionPane.innerHTML = suggestion.suggestion;
			suggestionPane.contentEditable = 'true';
			suggestionPane.classList.add('ai-tone__pane--editing');
			suggestionPane.focus();
			editLabel.textContent = Drupal.t('Done editing', {}, { context: 'Helfi AI' });
		});

		const action = (label, modifier, status, icon) =>
			this._actionButton(
				label,
				modifier,
				() => {
					stopEditing();
					suggestion.status = status;
					if (status === 'accepted') {
						suggestion.previous = editor.getData();
						editor.setData(suggestion.suggestion);
					}
					showStatus();
					this._markSection(index);

					// Open the next unhandled text or close the dialog when none is left.
					const count = this._sections.length;
					const next = Array.from({ length: count }, (_, i) => (index + 1 + i) % count).find((i) => {
						const item = this._sections[i].suggestion;
						return item === undefined || item?.status === 'pending';
					});
					if (next === undefined) {
						this._dialog.close();
					} else {
						this._selectSection(next);
					}
				},
				icon,
			);
		actions.append(
			action(Drupal.t('Accept suggestion', {}, { context: 'Helfi AI' }), 'primary', 'accepted', 'check'),
			action(Drupal.t('Reject suggestion', {}, { context: 'Helfi AI' }), 'secondary', 'rejected'),
			editButton,
		);
		return element;
	}

	/**
	 * Show a page message that lists the texts changed by the tone check.
	 */
	_showSummary() {
		const handled = this._sections.filter(({ suggestion }) => ['accepted', 'rejected'].includes(suggestion?.status));
		if (!handled.length) {
			return;
		}

		const accepted = this._sections.filter(({ suggestion }) => suggestion?.status === 'accepted');
		const links = [];
		this._sections.forEach(({ editor, suggestion }, index) => {
			if (suggestion?.status !== 'accepted') {
				return;
			}
			const element = editor.ui.view.element;
			element.id ||= `${editor.sourceElement.id}-editor`;
			const label = Drupal.t('@number. suggestion', { '@number': index + 1 }, { context: 'Helfi AI' });
			links.push(`<li><a href="#${element.id}" data-ai-tone-editor="${element.id}">${label}</a></li>`);
		});

		const text = accepted.length
			? `<p>${Drupal.formatPlural(
					accepted.length,
					'The tone check changed 1 text. Save the page to keep the change.',
					'The tone check changed @count texts. Save the page to keep the changes.',
					{},
					{ context: 'Helfi AI' },
				)}</p><ul>${links.join('')}</ul>`
			: `<p>${Drupal.t('The tone check made no changes to the content.', {}, { context: 'Helfi AI' })}</p>`;

		const id = new Drupal.Message().add(text, { type: 'status' });
		const message = document.querySelector(`[data-drupal-message-id="${id}"]`);
		if (!message) {
			return;
		}
		message.classList.replace('messages--status', 'messages--info');
		message.scrollIntoView({ behavior: 'smooth', block: 'center' });

		// Scroll to the changed text and focus its editor.
		message.addEventListener('click', (event) => {
			const link = event.target.closest('[data-ai-tone-editor]');
			const section = accepted.find(({ editor }) => editor.ui.view.element.id === link?.dataset.aiToneEditor);
			if (!section) {
				return;
			}
			event.preventDefault();
			section.editor.editing.view.focus();
			section.editor.ui.view.element.scrollIntoView({ behavior: 'smooth', block: 'center' });
		});
	}

	/**
	 * Build a status message for the page level dialog.
	 */
	_statusElement(message, loading = false) {
		const element = document.createElement('p');
		element.className = loading ? 'helfi-dialog__message helfi-dialog__message--loading' : 'helfi-dialog__message';
		element.textContent = message;
		return element;
	}

	/**
	 * Highlight insertions and deletions between original and suggested content.
	 */
	_diffHtml(original, suggestion) {
		const parts = diffArrays(tokenizeHtml(original), tokenizeHtml(suggestion));
		const wrap = (tokens, tag, className) =>
			tokens
				.map((token) => (token.startsWith('<') ? token : `<${tag} class="${className}">${token}</${tag}>`))
				.join('');
		return parts
			.map((part) => {
				if (part.added) {
					return wrap(part.value, 'ins', 'ai-tone__ins');
				}
				if (part.removed) {
					return wrap(part.value, 'del', 'ai-tone__del');
				}
				return part.value.join('');
			})
			.join('');
	}

	/**
	 * Return the HTML through the editor's own conversion.
	 */
	_previewHtml(html, editor = this.editor) {
		const { data } = editor;
		try {
			return data.stringify(data.toModel(data.processor.toView(html)));
		} catch {
			const text = new DOMParser().parseFromString(html, 'text/html').body.textContent || '';
			const div = document.createElement('div');
			div.textContent = text;
			return div.innerHTML;
		}
	}

	/**
	 * Build a dialog action button.
	 */
	_actionButton(label, modifier, onClick, icon = null) {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = `button button--${modifier}`;
		if (icon) {
			button.innerHTML = `<span class="hel-icon hel-icon--${icon}" aria-hidden="true"></span>`;
		}
		button.append(label);
		button.addEventListener('click', onClick);
		return button;
	}
}
