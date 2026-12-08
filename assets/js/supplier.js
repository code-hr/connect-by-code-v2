/**
 * Dobavljač. Povezivanje: the eye button shows what was typed into a secret field. Kategorije i
 * marže: search, shop categories filled into a row's select on first use (a large tree stays
 * light), empty margins show the margin they inherit, and the table is sent as one JSON field.
 * Vanilla JS.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-cbc-reveal]' );
		const input = button && button.parentElement.querySelector( 'input' );

		if ( input ) {
			input.type = 'password' === input.type ? 'text' : 'password';
			button.querySelector( '.dashicons' ).className = 'dashicons dashicons-' + ( 'text' === input.type ? 'hidden' : 'visibility' );
		}
	} );

	const form = document.getElementById( 'cbc-categories-form' );
	const data = document.getElementById( 'cbc-shop-cats' );

	if ( ! form || ! data ) {
		return;
	}

	const cats = JSON.parse( data.textContent );
	const rows = () => form.querySelectorAll( '#cbc-category-rows tr[data-key]' );

	function fill( select ) {
		if ( select.dataset.filled ) {
			return;
		}

		const current = select.value;

		select.dataset.filled = '1';
		cats.forEach( ( cat ) => {
			if ( String( cat[ 0 ] ) !== current ) {
				select.add( new Option( cat[ 1 ], cat[ 0 ] ) );
			}
		} );
		select.value = current;
	}

	/* The grey number: the nearest parent's margin, else the default (own or the profile's). */
	function placeholders() {
		const margin = form.querySelector( '#cbc-margin' );
		const inherited = [];

		rows().forEach( ( row ) => {
			const depth = Number( row.dataset.depth );
			const input = row.querySelector( '[data-margin]' );

			input.placeholder = inherited[ depth - 1 ] || margin.value.trim() || margin.placeholder;
			inherited[ depth ] = input.value.trim() || input.placeholder;
		} );
	}

	/* Search: a row stays when its whole path contains the text, ignoring case and diacritics. */
	const fold = ( text ) => text.toLowerCase().normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).replace( /đ/g, 'd' ).trim();
	const count = form.querySelector( '#cbc-cat-count' );
	const label = count.textContent.replace( /[\d.]+\s*$/, '' ).trim();

	form.querySelector( '#cbc-cat-search' ).addEventListener( 'input', ( event ) => {
		const query = fold( event.target.value );
		let shown = 0;

		rows().forEach( ( row ) => {
			row.hidden = '' !== query && ! row.dataset.path.includes( query );
			shown += row.hidden ? 0 : 1;
		} );
		form.querySelector( '.cdc-categories__empty-row' ).hidden = shown > 0 || ! rows().length;
		count.textContent = label + ' ' + ( query ? shown + ' / ' : '' ) + count.dataset.total;
	} );

	form.addEventListener( 'focusin', ( event ) => event.target.matches( '[data-term]' ) && fill( event.target ) );
	form.addEventListener( 'mousedown', ( event ) => event.target.matches( '[data-term]' ) && fill( event.target ) );
	form.addEventListener( 'input', ( event ) => event.target.matches( '#cbc-margin, [data-margin]' ) && placeholders() );
	form.addEventListener( 'submit', () => {
		form.querySelector( 'input[name="categories"]' ).value = JSON.stringify(
			Array.from( rows() ).map( ( row ) => ( {
				key: row.dataset.key,
				term: row.querySelector( '[data-term]' ).value,
				margin: row.querySelector( '[data-margin]' ).value.trim(),
			} ) )
		);
	} );
	placeholders();
} )();
