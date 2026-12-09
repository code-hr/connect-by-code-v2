/**
 * Dobavljač. Povezivanje: the eye button shows what was typed into a secret field. Kategorije i
 * marže: the category tree (category-tree.js), sent as two JSON fields: every row's shop category
 * and margin, and the unticked categories. Vanilla JS.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-supplier-reveal]' );
		const input = button && button.parentElement.querySelector( 'input' );

		if ( input ) {
			input.type = 'password' === input.type ? 'text' : 'password';
			button.setAttribute( 'aria-pressed', 'text' === input.type ? 'true' : 'false' );
		}
	} );

	const form = document.querySelector( '[data-supplier-categories]' );
	const root = form && form.querySelector( '[data-cattree]' );

	if ( ! root ) {
		return;
	}

	const margin = form.querySelector( '[data-supplier-default]' );
	const unmapped = form.querySelector( '[name="unmapped"]' );
	const tree = window.cbcCategoryTree( root, {
		margin: () => margin.value.trim() || margin.placeholder,
		unmapped: () => unmapped.value,
	} );

	tree.load( JSON.parse( root.querySelector( '[data-cattree-data]' ).textContent ).nodes || [] );
	margin.addEventListener( 'input', tree.refresh );
	unmapped.addEventListener( 'change', tree.refresh );
	form.addEventListener( 'submit', () => {
		const read = tree.read();
		const excluded = form.querySelector( '[data-supplier-excluded]' );

		form.querySelector( '[data-supplier-json]' ).value = JSON.stringify( read.categories );
		excluded.value = JSON.stringify( read.excluded );
		excluded.disabled = false;
	} );
} )();
