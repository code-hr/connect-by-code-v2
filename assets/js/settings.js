/**
 * Postavke, Sinkronizacija and the supplier's prices in the wizard: dropdowns that fill a hidden input,
 * and notices that close.
 */
( function () {
	'use strict';

	const roots = document.querySelectorAll( '#cbc-settings-page, #cbc-sync-page, #cbc-supplier-pricing' );

	if ( ! roots.length || ! window.cbcDropdown ) {
		return;
	}

	function closeAll( root ) {
		root.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( dropdown ) {
			window.cbcDropdown.close( dropdown );
		} );
	}

	function choose( option ) {
		const dropdown = option.closest( '.cdc-dropdown' );
		const input    = dropdown.querySelector( 'input[type="hidden"]' );
		const text     = dropdown.querySelector( '.cdc-dropdown__trigger-text' );

		dropdown.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( other ) {
			other.classList.toggle( 'is-selected', other === option );
			other.setAttribute( 'aria-selected', other === option ? 'true' : 'false' );
		} );

		if ( input ) {
			input.value = option.dataset.value || '';
		}

		if ( text ) {
			text.textContent = option.textContent.trim();
		}

		window.cbcDropdown.close( dropdown );
	}

	roots.forEach( function ( root ) {
		root.addEventListener( 'click', function ( e ) {
			const close = e.target.closest( '.cdc-notice__close' );

			if ( close ) {
				close.closest( '.cdc-notice' ).hidden = true;
				return;
			}

			const trigger = e.target.closest( '.cdc-dropdown__trigger' );

			if ( trigger ) {
				if ( trigger.disabled ) {
					return;
				}

				e.stopPropagation();

				const dropdown = trigger.closest( '.cdc-dropdown' );
				const open     = dropdown.classList.contains( 'is-open' );

				closeAll( root );

				if ( ! open ) {
					dropdown.classList.add( 'is-open' );
					trigger.setAttribute( 'aria-expanded', 'true' );
					window.cbcDropdown.place( dropdown );
				}

				return;
			}

			const option = e.target.closest( '.cdc-dropdown__option' );

			if ( option ) {
				choose( option );
			}
		} );
	} );

	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '.cdc-dropdown' ) ) {
			return;
		}

		roots.forEach( closeAll );
	} );

	const settingsPage = document.getElementById( 'cbc-settings-page' );

	if ( settingsPage ) {
		function syncWhen() {
			settingsPage.querySelectorAll( '[data-cdc-when]' ).forEach( function ( row ) {
				const box     = settingsPage.querySelector( 'input[type="checkbox"][name="' + row.getAttribute( 'data-cdc-when' ) + '"]' );
				const on      = ! ! ( box && box.checked );
				const trigger = row.querySelector( '.cdc-dropdown__trigger' );

				row.classList.toggle( 'is-disabled', ! on );

				if ( trigger ) {
					trigger.disabled = ! on;
				}
			} );
		}

		settingsPage.addEventListener( 'change', function ( e ) {
			if ( e.target.matches( 'input[type="checkbox"]' ) ) {
				syncWhen();
			}
		} );

		syncWhen();
	}
} )();
