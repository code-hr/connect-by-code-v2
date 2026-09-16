/**
 * Supplier categories tab: search, check-all, row selection count.
 */
( function () {
	'use strict';

	const form = document.getElementById( 'cbc-categories-form' );

	if ( ! form ) {
		return;
	}

	const tbody     = document.getElementById( 'cbc-category-rows' );
	const countEl   = document.getElementById( 'cbc-cat-count' );
	const summaryEl = form.querySelector( '[data-cbc-summary="cats"]' );
	const searchEl  = document.getElementById( 'cbc-cat-search' );
	const checkAll  = document.getElementById( 'cbc-cat-check-all' );

	function rows() {
		return tbody ? tbody.querySelectorAll( 'tr[data-cat-id]' ) : [];
	}

	function selectedBoxes() {
		return tbody ? tbody.querySelectorAll( 'input[type="checkbox"][name*="[selected]"]' ) : [];
	}

	function updateCount() {
		const all = rows();
		const on  = tbody ? tbody.querySelectorAll( 'input[type="checkbox"][name*="[selected]"]:checked' ) : [];
		const text = 'Odabrano ' + on.length + ' od ' + all.length + ' kategorija';

		if ( countEl ) {
			countEl.textContent = text;
		}

		if ( summaryEl ) {
			summaryEl.textContent = on.length + ' od ' + all.length;
		}

		if ( checkAll && all.length ) {
			checkAll.checked = on.length === all.length;
			checkAll.indeterminate = on.length > 0 && on.length < all.length;
		}
	}

	function syncFromCheckbox( box ) {
		const row    = box.closest( 'tr' );
		const toggle = row && row.querySelector( '.cdc-toggle input' );

		if ( row ) {
			row.classList.toggle( 'is-selected', box.checked );

			if ( ! box.checked ) {
				clearRowInvalid( row );
			}
		}

		if ( toggle ) {
			toggle.checked = box.checked;
		}
	}

	function syncFromToggle( toggle ) {
		if ( ! toggle.checked ) {
			return;
		}

		const row = toggle.closest( 'tr' );
		const box = row && row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );

		if ( box ) {
			box.checked = true;
		}

		if ( row ) {
			row.classList.add( 'is-selected' );
		}
	}

	function syncTreeSelection() {
		if ( window.cbcCategoryTree && typeof window.cbcCategoryTree.syncSelection === 'function' ) {
			window.cbcCategoryTree.syncSelection();
		}
	}

	function showError( message ) {
		const errorEl   = document.getElementById( 'cbc-categories-error' );
		const successEl = document.getElementById( 'cbc-categories-success' );
		const textEl    = errorEl && errorEl.querySelector( '[data-cbc-error-text]' );

		if ( successEl ) {
			successEl.style.display = 'none';
		}

		if ( textEl ) {
			textEl.textContent = message;
		}

		if ( errorEl ) {
			errorEl.style.display = 'flex';
		}
	}

	function clearRowInvalid( row ) {
		const trigger = row && row.querySelector( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			trigger.classList.remove( 'is-invalid' );
		}
	}

	function validateMapping() {
		let firstInvalid = null;

		rows().forEach( function ( row ) {
			const box    = row.querySelector( 'input[type="checkbox"][name*="[selected]"]' );
			const term   = row.querySelector( 'input[type="hidden"][name*="[term_id]"]' );
			const trigger = row.querySelector( '.cdc-dropdown__trigger' );
			const missing = box && box.checked && ( ! term || term.value === '0' || term.value === '' );

			if ( trigger ) {
				trigger.classList.toggle( 'is-invalid', !! missing );
			}

			if ( missing && ! firstInvalid ) {
				firstInvalid = row;
			}
		} );

		if ( ! firstInvalid ) {
			return true;
		}

		firstInvalid.hidden = false;
		showError( 'Odaberite WooCommerce kategoriju za svaku odabranu kategoriju.' );
		firstInvalid.scrollIntoView( { behavior: 'smooth', block: 'center' } );

		return false;
	}

	if ( tbody ) {
		tbody.addEventListener( 'change', function ( e ) {
			const box = e.target.closest( 'input[type="checkbox"][name*="[selected]"]' );

			if ( box ) {
				syncFromCheckbox( box );
				updateCount();
				syncTreeSelection();
				return;
			}

			const toggle = e.target.closest( '.cdc-toggle input' );

			if ( toggle ) {
				syncFromToggle( toggle );
				updateCount();
				syncTreeSelection();
			}
		} );
	}

	if ( checkAll ) {
		checkAll.addEventListener( 'change', function () {
			selectedBoxes().forEach( function ( box ) {
				box.checked = checkAll.checked;
				syncFromCheckbox( box );
			} );
			updateCount();
			syncTreeSelection();
		} );
	}

	if ( searchEl ) {
		searchEl.addEventListener( 'input', function () {
			if ( window.cbcCategoryTree ) {
				window.cbcCategoryTree.filter( searchEl.value );
			}
		} );
	}

	form.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '.cdc-notice__close' );

		if ( close ) {
			const notice = close.closest( '.cdc-notice' );

			if ( notice ) {
				notice.style.display = 'none';
			}
		}

		const trigger = e.target.closest( '.cdc-dropdown__trigger' );

		if ( trigger ) {
			e.stopPropagation();
			const dropdown = trigger.closest( '.cdc-dropdown' );
			const wasOpen  = dropdown && dropdown.classList.contains( 'is-open' );

			form.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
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

		if ( option ) {
			const dropdown    = option.closest( '.cdc-dropdown' );
			const menu        = option.closest( '.cdc-dropdown__menu' );
			const hiddenInput = dropdown && dropdown.querySelector( 'input[type="hidden"]' );
			const triggerBtn  = dropdown && dropdown.querySelector( '.cdc-dropdown__trigger' );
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

			if ( triggerBtn ) {
				triggerBtn.classList.toggle( 'is-empty', ( option.dataset.value || '0' ) === '0' );
				triggerBtn.setAttribute( 'aria-expanded', 'false' );

				if ( ( option.dataset.value || '0' ) !== '0' ) {
					triggerBtn.classList.remove( 'is-invalid' );
				}
			}

			if ( dropdown ) {
				window.cbcDropdown.close( dropdown );
			}
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '.cdc-dropdown' ) ) {
			return;
		}

		form.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
			window.cbcDropdown.close( d );
		} );
	} );

	form.addEventListener( 'submit', function ( e ) {
		if ( ! validateMapping() ) {
			e.preventDefault();
		}
	} );

	updateCount();
} )();
