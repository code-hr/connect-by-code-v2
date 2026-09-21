/**
 * Supplier settings tab: notices and delete acknowledgement.
 */
( function () {
	'use strict';

	const root = document.querySelector( '.cdc-settings' );

	if ( ! root ) {
		return;
	}

	root.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '.cdc-notice__close' );

		if ( close ) {
			const notice = close.closest( '.cdc-notice' );

			if ( notice ) {
				notice.style.display = 'none';
			}
		}

		if ( ! window.cbcDropdown ) {
			return;
		}

		const trigger = e.target.closest( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			e.stopPropagation();
			const dropdown = trigger.closest( '.cdc-dropdown' );
			const wasOpen  = dropdown && dropdown.classList.contains( 'is-open' );

			root.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				window.cbcDropdown.close( d );
			} );

			if ( dropdown && ! wasOpen ) {
				dropdown.classList.add( 'is-open' );
				trigger.setAttribute( 'aria-expanded', 'true' );
				window.cbcDropdown.place( dropdown );
			}

			return;
		}

		const option = e.target.closest( '.cdc-dropdown__option' );

		if ( ! option ) {
			return;
		}

		const dropdown    = option.closest( '.cdc-dropdown' );
		const menu        = option.closest( '.cdc-dropdown__menu' );
		const hiddenInput = dropdown && dropdown.querySelector( 'input[type="hidden"]' );
		const triggerText = dropdown && dropdown.querySelector( '.cdc-dropdown__trigger-text' );

		if ( menu ) {
			menu.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( o ) {
				o.classList.remove( 'is-selected' );
				o.setAttribute( 'aria-selected', 'false' );
			} );
		}

		option.classList.add( 'is-selected' );
		option.setAttribute( 'aria-selected', 'true' );

		if ( hiddenInput ) {
			hiddenInput.value = option.dataset.value || '';
		}

		if ( triggerText ) {
			triggerText.textContent = option.textContent.trim();
		}

		if ( dropdown ) {
			window.cbcDropdown.close( dropdown );
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		if ( ! window.cbcDropdown || e.target.closest( '.cdc-dropdown' ) ) {
			return;
		}

		root.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
			window.cbcDropdown.close( d );
		} );
	} );

	const deleteForm = document.getElementById( 'cbc-delete-supplier-form' );
	const deleteBtn  = document.getElementById( 'cbc-delete-supplier' );
	const deleteAck  = document.getElementById( 'cbc-delete-confirm' );

	function syncDelete() {
		if ( deleteBtn ) {
			deleteBtn.disabled = ! ( deleteAck && deleteAck.checked );
		}
	}

	if ( deleteAck ) {
		deleteAck.addEventListener( 'change', syncDelete );
		syncDelete();
	}

	if ( deleteForm && deleteBtn ) {
		deleteForm.addEventListener( 'submit', function ( e ) {
			if ( ! deleteAck || ! deleteAck.checked ) {
				e.preventDefault();
			}
		} );
	}
} )();
