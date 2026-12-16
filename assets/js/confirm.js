(function () {
	const strings = window.cdcConfirm || {};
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
		dialog.className = 'cdc-confirm';
		dialog.setAttribute('aria-labelledby', 'cdc-confirm-title');
		dialog.innerHTML =
			'<form method="dialog" class="cdc-confirm-box">' +
			'<button class="cdc-confirm-close" type="submit" value="cancel" aria-label=""></button>' +
			'<div class="cdc-confirm-head">' +
			'<span class="cdc-confirm-icon dashicons" aria-hidden="true"></span>' +
			'<h1 id="cdc-confirm-title" class="cdc-confirm-title"></h1>' +
			'</div>' +
			'<p class="cdc-confirm-text"></p>' +
			'<div class="cdc-confirm-actions">' +
			'<button class="cdc-btn cdc-btn--ghost cdc-confirm-cancel" type="submit" value="cancel"></button>' +
			'<button class="cdc-btn cdc-confirm-ok" type="button" value="ok"></button>' +
			'</div>' +
			'</form>';

		const closeBtn = dialog.querySelector('.cdc-confirm-close');
		closeBtn.setAttribute('aria-label', strings.close || strings.cancel || 'Zatvori');
		closeBtn.innerHTML = '<span class="dashicons dashicons-no-alt"></span>';

		document.body.appendChild(dialog);

		titleEl = dialog.querySelector('.cdc-confirm-title');
		textEl = dialog.querySelector('.cdc-confirm-text');
		iconEl = dialog.querySelector('.cdc-confirm-icon');
		okBtn = dialog.querySelector('.cdc-confirm-ok');
		const cancelBtn = dialog.querySelector('.cdc-confirm-cancel');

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
		okBtn.classList.toggle('cdc-btn--danger', !!options.danger);
		okBtn.classList.toggle('cdc-btn--primary', !options.danger);
		dialog.classList.toggle('is-danger', !!options.danger);
		iconEl.classList.toggle('dashicons-warning', !!options.danger);
		iconEl.classList.toggle('dashicons-info', !options.danger);
		dialog.showModal();
		okBtn.focus();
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

		trigger.setAttribute('data-cdc-confirmed', '1');

		if (typeof form.requestSubmit === 'function') {
			form.requestSubmit(trigger);
			return;
		}

		trigger.click();
	}

	document.addEventListener(
		'click',
		(event) => {
			const trigger = event.target.closest('[data-cdc-confirm]');

			if (!trigger || trigger.getAttribute('data-cdc-confirmed') === '1') {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			open({
				title: trigger.getAttribute('data-cdc-confirm-title') || '',
				message: trigger.getAttribute('data-cdc-confirm') || '',
				confirm: trigger.getAttribute('data-cdc-confirm-ok') || '',
				danger: trigger.hasAttribute('data-cdc-confirm-danger'),
				onConfirm: () => proceed(trigger),
			});
		},
		true
	);

	window.cdcConfirm = strings;
	window.cdcConfirm.open = open;
})();
