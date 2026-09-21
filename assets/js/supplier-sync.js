/**
 * Shop sync page: interval dropdowns on the schedule table.
 */
( function () {
	'use strict';

	const page = document.getElementById( 'cbc-sync-page' );

	if ( ! page ) {
		return;
	}

	page.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '.cdc-notice__close' );

		if ( close ) {
			const notice = close.closest( '.cdc-notice' );

			if ( notice ) {
				notice.style.display = 'none';
			}

			return;
		}

		if ( e.target.closest( '.cdc-dropdown--icon' ) || e.target.closest( '[data-cbc-sync-run]' ) ) {
			return;
		}

		const trigger = e.target.closest( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			e.stopPropagation();
			const dropdown = trigger.closest( '.cdc-dropdown' );
			const wasOpen = dropdown && dropdown.classList.contains( 'is-open' );

			page.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				if ( d.classList.contains( 'cdc-dropdown--icon' ) ) {
					return;
				}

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

		if ( ! option || option.closest( '.cdc-dropdown--icon' ) ) {
			return;
		}

		const dropdown = option.closest( '.cdc-dropdown' );
		const menu = option.closest( '.cdc-dropdown__menu' );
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
		if ( e.target.closest( '.cdc-dropdown' ) ) {
			return;
		}

		page.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
			if ( d.classList.contains( 'cdc-dropdown--icon' ) ) {
				return;
			}

			window.cbcDropdown.close( d );
		} );
	} );
} )();
