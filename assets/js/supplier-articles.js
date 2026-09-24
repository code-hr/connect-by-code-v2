( function () {
	'use strict';

	const form    = document.getElementById( 'cbc-articles-form' );
	const wrap    = document.getElementById( 'cbc-article-search-wrap' );
	const search  = document.getElementById( 'cbc-article-search' );
	const results = document.getElementById( 'cbc-article-results' );
	const body    = document.getElementById( 'cbc-article-rows' );
	const cfg     = window.cbcArticles || {};

	if ( ! form || ! wrap || ! search || ! results || ! body ) {
		return;
	}

	function closeResults() {
		wrap.classList.remove( 'is-open' );
		results.innerHTML = '';
	}

	let timer = 0;
	let token = 0;
	let nextIndex = body.querySelectorAll( 'tr[data-sku]' ).length;

	function escapeHtml( value ) {
		return String( value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	function hasSku( sku ) {
		return !! body.querySelector( 'tr[data-sku="' + ( window.CSS && CSS.escape ? CSS.escape( sku ) : sku ) + '"]' );
	}

	function showEmpty() {
		if ( body.querySelector( 'tr[data-sku]' ) ) {
			const empty = body.querySelector( '.cbc-article-empty' );

			if ( empty ) {
				empty.remove();
			}

			return;
		}

		if ( ! body.querySelector( '.cbc-article-empty' ) ) {
			body.innerHTML = '<tr class="cbc-article-empty"><td colspan="3">Nema marži po artiklu. Pretraži šifru ili naziv da dodaš prvi artikl.</td></tr>';
		}
	}

	function photoHtml( image ) {
		return image
			? '<img src="' + escapeHtml( image ) + '" alt="">'
			: '<span class="cbc-article-hit__photo"></span>';
	}

	function addRow( sku, label, image ) {
		if ( '' === sku || hasSku( sku ) ) {
			return;
		}

		const empty = body.querySelector( '.cbc-article-empty' );

		if ( empty ) {
			empty.remove();
		}

		const index = nextIndex++;
		const row   = document.createElement( 'tr' );
		row.setAttribute( 'data-sku', sku );
		row.innerHTML =
			'<td class="cbc-article-product"><span class="cbc-article-hit">' + photoHtml( image ) +
			'<span class="cbc-article-hit__text"><strong>' + escapeHtml( label ) + '</strong><span>' + escapeHtml( sku ) + '</span></span></span>' +
			'<input type="hidden" name="cbc_article[' + index + '][sku]" value="' + escapeHtml( sku ) + '">' +
			'<input type="hidden" name="cbc_article[' + index + '][label]" value="' + escapeHtml( label ) + '">' +
			'<input type="hidden" name="cbc_article[' + index + '][image]" value="' + escapeHtml( image ) + '"></td>' +
			'<td class="cdc-data-table__mapping"><div class="cdc-form-input-group">' +
			'<input type="number" class="cdc-form-input is-small" step="any" name="cbc_article[' + index + '][margin]" value="" placeholder="0">' +
			'<span class="cdc-form-input-suffix">%</span></div></td>' +
			'<td class="cbc-article-actions"><button type="button" class="cbc-article-remove" data-cbc-article-remove data-tooltip="Ukloni artikl iz tablice." aria-label="Ukloni artikl iz tablice.">' +
			'<span class="dashicons dashicons-trash" aria-hidden="true"></span></button></td>';
		body.appendChild( row );
		closeResults();
		search.value = '';
		updateCount();
	}

	search.addEventListener( 'input', function () {
		window.clearTimeout( timer );
		const query = search.value.trim();

		if ( query.length < 2 ) {
			closeResults();
			return;
		}

		timer = window.setTimeout( function () {
			const current = ++token;
			const data    = new FormData();

			data.set( 'action', 'cbc_article_search' );
			data.set( 'nonce', cfg.nonce || '' );
			data.set( 'supplier_id', cfg.supplierId || '' );
			data.set( 'query', query );

			fetch( cfg.ajaxUrl, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( payload ) {
					if ( current !== token ) {
						return;
					}

					const items = payload && payload.success && payload.data ? payload.data.articles : [];

					if ( ! items || ! items.length ) {
						results.innerHTML = '<li class="cdc-dropdown__option">Nema pogodaka.</li>';
						wrap.classList.add( 'is-open' );
						return;
					}

					results.innerHTML = items.map( function ( item ) {
						return '<li><button type="button" class="cdc-dropdown__option cbc-article-hit" data-sku="' + escapeHtml( item.sku ) + '" data-label="' + escapeHtml( item.label ) + '" data-image="' + escapeHtml( item.image || '' ) + '">' +
							photoHtml( item.image ) +
							'<span class="cbc-article-hit__text"><strong>' + escapeHtml( item.label ) + '</strong><span>' + escapeHtml( item.sku ) + '</span></span></button></li>';
					} ).join( '' );
					wrap.classList.add( 'is-open' );
				} )
				.catch( function () {
					if ( current !== token ) {
						return;
					}

					results.innerHTML = '<li class="cdc-dropdown__option">Pretraga nije uspjela.</li>';
					wrap.classList.add( 'is-open' );
				} );
		}, 250 );
	} );

	results.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-sku]' );

		if ( ! button ) {
			return;
		}

		addRow( button.getAttribute( 'data-sku' ) || '', button.getAttribute( 'data-label' ) || '', button.getAttribute( 'data-image' ) || '' );
	} );

	body.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '[data-cbc-article-remove]' );

		if ( ! button ) {
			return;
		}

		const row = button.closest( 'tr' );

		if ( row ) {
			row.remove();
		}

		showEmpty();
		updateCount();
	} );

	function updateCount() {
		const count = form.querySelector( '[data-cbc-article-count]' );

		if ( count ) {
			count.textContent = String( body.querySelectorAll( 'tr[data-sku]' ).length );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		if ( ! event.target.closest( '#cbc-article-search-wrap' ) ) {
			closeResults();
		}
	} );
}() );
