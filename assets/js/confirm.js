(function () {
	const strings = window.cbcConfirm || {};
	let dialog;
	let titleEl;
	let textEl;
	let iconEl;
	let okBtn;
	let pending = null;

	function fallback(message, onConfirm) {
		if (window.confirm(message)) {
			onConfirm();
		}
	}

	function ensure() {
		if (dialog) {
			return true;
		}

		if (typeof HTMLDialogElement === 'undefined') {
			return false;
		}

		dialog = document.createElement('dialog');
		dialog.className = 'confirm';
		dialog.setAttribute('aria-labelledby', 'cbc-confirm-title');
		dialog.innerHTML =
			'<form method="dialog" class="confirm__box">' +
			'<button class="confirm__close" type="submit" value="cancel" aria-label=""></button>' +
			'<div class="confirm__head">' +
			'<span class="confirm__icon" aria-hidden="true" data-confirm-icon></span>' +
			'<h1 id="cbc-confirm-title"></h1>' +
			'</div>' +
			'<p data-confirm-text></p>' +
			'<div class="confirm__actions">' +
			'<button class="btn btn--ghost" type="submit" value="cancel" data-confirm-cancel></button>' +
			'<button class="btn" type="button" value="ok" data-confirm-ok></button>' +
			'</div>' +
			'</form>';

		dialog.querySelector('button[value="cancel"]').setAttribute('aria-label', strings.close || strings.cancel || 'Zatvori');

		// Inside the plugin root, so its styles reach the dialog and nothing outside it.
		(document.querySelector('[data-cbc-root]') || document.body).appendChild(dialog);

		titleEl = dialog.querySelector('#cbc-confirm-title');
		textEl = dialog.querySelector('[data-confirm-text]');
		iconEl = dialog.querySelector('[data-confirm-icon]');
		okBtn = dialog.querySelector('[data-confirm-ok]');
		const cancelBtn = dialog.querySelector('[data-confirm-cancel]');

		cancelBtn.textContent = strings.cancel || 'Odustani';

		okBtn.addEventListener('click', () => {
			const run = pending;
			pending = null;
			dialog.close();
			if (run) {
				run();
			}
		});

		dialog.addEventListener('close', () => {
			pending = null;
		});

		dialog.addEventListener('click', (event) => {
			if (event.target === dialog) {
				dialog.close();
			}
		});

		return true;
	}

	function open(options) {
		const onConfirm = options.onConfirm;
		const message = options.message || '';

		if (!ensure()) {
			fallback(message, onConfirm);
			return;
		}

		pending = onConfirm;
		titleEl.textContent = options.title || strings.title || '';
		textEl.textContent = message;
		okBtn.textContent = options.confirm || strings.ok || 'Potvrdi';
		okBtn.classList.toggle('btn--danger', !!options.danger);
		okBtn.classList.toggle('btn--primary', !options.danger);
		dialog.classList.toggle('confirm--danger', !!options.danger);
		iconEl.classList.toggle('confirm__icon--warning', !!options.danger);
		show(dialog);
	}

	/*
	 * Every plugin dialog opens here: no button is focused (nothing looks hovered, Enter confirms
	 * nothing), the dialog itself is, without an outline. Tab reaches the buttons (:focus-visible);
	 * the modal keeps the focus inside, Escape closes, and closing returns the focus to the opener.
	 */
	function show(target) {
		target.setAttribute('tabindex', '-1');
		target.showModal();
		target.focus();
	}

	function proceed(trigger) {
		if (trigger.tagName === 'A') {
			window.location.href = trigger.href;
			return;
		}

		const form = trigger.form || trigger.closest('form');

		if (!form) {
			return;
		}

		trigger.setAttribute('data-cbc-confirmed', '1');

		if (typeof form.requestSubmit === 'function') {
			form.requestSubmit(trigger);
		} else {
			trigger.click();
		}

		// data-cbc-confirm-once: the form leaves the page, so a second click cannot send it again.
		if (trigger.hasAttribute('data-cbc-confirm-once')) {
			trigger.disabled = true;
		}
	}

	document.addEventListener(
		'click',
		(event) => {
			const trigger = event.target.closest('[data-cbc-confirm]');

			if (!trigger || trigger.getAttribute('data-cbc-confirmed') === '1') {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			open({
				title: trigger.getAttribute('data-cbc-confirm-title') || '',
				message: trigger.getAttribute('data-cbc-confirm') || '',
				confirm: trigger.getAttribute('data-cbc-confirm-ok') || '',
				danger: trigger.hasAttribute('data-cbc-confirm-danger'),
				onConfirm: () => proceed(trigger),
			});
		},
		true
	);

	window.cbcConfirm = strings;
	window.cbcConfirm.open = open;
	window.cbcConfirm.show = show;
})();
