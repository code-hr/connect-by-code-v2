( function () {
	'use strict';

	const form    = document.getElementById( 'cbc-brands-form' );
	const search  = document.getElementById( 'cbc-brand-search' );
	const refresh = document.getElementById( 'cbc-brand-refresh' );
	const body    = document.getElementById( 'cbc-brand-rows' );
	const cfg     = window.cbcBrands || {};

	if ( ! form || ! search || ! refresh || ! body ) {
		return;
	}

	function escapeHtml( value ) {
		return String( value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	function filterRows() {
		const needle = search.value.trim().toLowerCase();

		body.querySelectorAll( 'tr[data-key]' ).forEach( function ( row ) {
			const label = ( row.getAttribute( 'data-label' ) || '' ).toLowerCase();
			row.hidden = '' !== needle && -1 === label.indexOf( needle );
		} );
	}

	function currentMargins() {
		const kept = {};

		body.querySelectorAll( 'tr[data-key]' ).forEach( function ( row ) {
			const input = row.querySelector( 'input[type="number"]' );
			kept[ row.getAttribute( 'data-key' ) ] = input ? input.value : '';
		} );

		return kept;
	}

	function brandUsesOwn( value ) {
		return '' !== value && ! isNaN( Number( value.replace( ',', '.' ) ) );
	}

	function brandOwnLabel( value ) {
		return 'Koristi se ' + value.replace( '.', ',' ) + '%';
	}

	function applyBrandRow( row ) {
		const input = row.querySelector( 'input[type="number"]' );
		const cell  = row.querySelector( '.cdc-data-table__type' );
		const value = input ? input.value.trim() : '';
		const own   = brandUsesOwn( value );

		if ( cell ) {
			cell.textContent = own ? brandOwnLabel( value ) : ( row.getAttribute( 'data-inherit' ) || '' );
		}

		row.classList.toggle( 'is-selected', own );

		return own;
	}

	function render( brands ) {
		const kept = currentMargins();

		if ( ! brands || ! brands.length ) {
			body.innerHTML = '<tr class="cbc-brand-empty"><td colspan="5">Nema brendova u označenim kategorijama.</td></tr>';
			updateSummary();
			return;
		}

		body.innerHTML = brands.map( function ( brand ) {
			const key    = String( brand.key || '' );
			const label  = String( brand.label || key );
			const margin = Object.prototype.hasOwnProperty.call( kept, key ) ? kept[ key ] : '';
			const name   = 'cbc_brand[' + key + ']';

			const inherit = String( brand.inherit || '' );

			return '<tr data-key="' + escapeHtml( key ) + '" data-label="' + escapeHtml( label ) + '" data-inherit="' + escapeHtml( inherit ) + '">' +
				'<td>' + escapeHtml( label ) +
				'<input type="hidden" name="' + escapeHtml( name ) + '[label]" value="' + escapeHtml( label ) + '"></td>' +
				'<td class="cdc-data-table__products">' + escapeHtml( brand.count || 0 ) + '</td>' +
				'<td class="cdc-data-table__type"></td>' +
				'<td class="cdc-data-table__mapping"><div class="cdc-form-input-group">' +
				'<input type="number" class="cdc-form-input is-small" step="any" name="' + escapeHtml( name ) + '[margin]" value="' + escapeHtml( margin ) + '" placeholder="0">' +
				'<span class="cdc-form-input-suffix">%</span></div></td>' +
				'<td class="cbc-article-actions"><button type="button" class="cbc-article-remove" data-cbc-brand-reset data-tooltip="Obriši upisanu maržu za ovaj brend." aria-label="Obriši upisanu maržu za ovaj brend.">' +
				'<span class="dashicons dashicons-image-rotate" aria-hidden="true"></span></button></td></tr>';
		} ).join( '' );

		filterRows();
		updateSummary();
	}

	function updateSummary() {
		const ownEl     = form.querySelector( '[data-cbc-brand-own]' );
		const inheritEl = form.querySelector( '[data-cbc-brand-inherit]' );

		if ( ! ownEl || ! inheritEl ) {
			return;
		}

		let own = 0;
		let all = 0;

		body.querySelectorAll( 'tr[data-key]' ).forEach( function ( row ) {
			all += 1;

			if ( applyBrandRow( row ) ) {
				own += 1;
			}
		} );

		ownEl.textContent     = String( own );
		inheritEl.textContent = String( all - own );
	}

	search.addEventListener( 'input', filterRows );

	body.addEventListener( 'input', function ( event ) {
		if ( event.target && event.target.matches( 'input[type="number"]' ) ) {
			updateSummary();
		}
	} );

	refresh.addEventListener( 'click', function () {
		if ( refresh.classList.contains( 'is-running' ) ) {
			return;
		}

		const data = new FormData();
		data.set( 'action', 'cbc_refresh_brands' );
		data.set( 'nonce', cfg.nonce || '' );
		data.set( 'supplier_id', cfg.supplierId || '' );

		refresh.classList.add( 'is-running' );
		refresh.disabled = true;

		fetch( cfg.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				if ( ! payload || ! payload.success ) {
					window.alert( ( payload && payload.data && payload.data.message ) || 'Osvježavanje brendova nije uspjelo.' );
					return;
				}

				render( payload.data && payload.data.brands ? payload.data.brands : [] );
			} )
			.catch( function () {
				window.alert( 'Osvježavanje brendova nije uspjelo.' );
			} )
			.finally( function () {
				refresh.classList.remove( 'is-running' );
				refresh.disabled = false;
			} );
	} );

	body.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-cbc-brand-reset]' );

		if ( ! button ) {
			return;
		}

		const row   = button.closest( 'tr' );
		const input = row ? row.querySelector( 'input[type="number"]' ) : null;

		if ( input ) {
			input.value = '';
			input.focus();
		}

		updateSummary();
	} );

	updateSummary();
}() );
