( function () {
	'use strict';

	const panels      = document.querySelectorAll( '.cdc-wizard-panel' );
	const stepEls     = document.querySelectorAll( '.cdc-wizard-step' );
	const footerSteps = document.querySelectorAll( '.cdc-wizard-footer__step' );

	if ( ! panels.length ) return;

	/**
	 * Prelazi na zadani korak: ažurira panele i stepper.
	 */
	function goToStep( targetStep ) {
		// Prikaži/sakrij panele
		panels.forEach( function ( panel ) {
			const step = parseInt( panel.dataset.step, 10 );
			panel.classList.toggle( 'is-active', step === targetStep );
		} );

		// Ažuriraj stepper klase i sadržaj broja
		stepEls.forEach( function ( el, i ) {
			const stepNum = i + 1;
			const numEl   = el.querySelector( '.cdc-wizard-step__num' );

			el.classList.remove( 'is-active', 'is-done' );

			if ( stepNum < targetStep ) {
				el.classList.add( 'is-done' );
				if ( numEl ) {
					numEl.textContent = stepNum;
				}
			} else if ( stepNum === targetStep ) {
				el.classList.add( 'is-active' );
				if ( numEl ) {
					numEl.textContent = stepNum;
				}
			} else {
				if ( numEl ) {
					numEl.textContent = stepNum;
				}
			}
		} );

		// Ažuriraj footer gumbe
		footerSteps.forEach( function ( el ) {
			const step = parseInt( el.dataset.footerStep, 10 );
			el.classList.toggle( 'is-active', step === targetStep );
		} );

		window.scrollTo( { top: 0, behavior: 'smooth' } );
	}

	/**
	 * Vraća trenutno aktivan korak.
	 */
	function currentStep() {
		const active = document.querySelector( '.cdc-wizard-panel.is-active' );
		return active ? parseInt( active.dataset.step, 10 ) : 1;
	}

	const supplierNotice = document.getElementById( 'cbc-supplier-notice' );

	// Zatvori notice klik
	if ( supplierNotice ) {
		supplierNotice.addEventListener( 'click', function ( e ) {
			if ( e.target.closest( '.cdc-notice__close' ) ) {
				supplierNotice.style.display = 'none';
			}
		} );
	}

	// ---------------------------------------------------------------------------
	// XML Viewer — tabovi i Kopiraj gumb
	// ---------------------------------------------------------------------------

	document.querySelectorAll( '.cdc-xml-viewer' ).forEach( function ( viewer ) {
		const tabs   = viewer.querySelectorAll( '.cdc-xml-viewer__tab' );
		const panels = viewer.querySelectorAll( '.cdc-xml-viewer__body' );
		const copyBtn = viewer.querySelector( '[data-xml-copy]' );

		// Prebacivanje tabova
		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				const target = tab.dataset.xmlTab;

				tabs.forEach( function ( t ) { t.classList.remove( 'is-active' ); } );
				panels.forEach( function ( p ) { p.classList.remove( 'is-active' ); } );

				tab.classList.add( 'is-active' );
				const panel = viewer.querySelector( '[data-xml-panel="' + target + '"]' );
				if ( panel ) panel.classList.add( 'is-active' );
			} );
		} );

		// Kopiraj u međuspremnik
		if ( copyBtn ) {
			copyBtn.addEventListener( 'click', function () {
				const activePanel = viewer.querySelector( '.cdc-xml-viewer__body.is-active' );
				if ( ! activePanel ) return;

				const text = activePanel.innerText || activePanel.textContent;
				navigator.clipboard.writeText( text.trim() ).then( function () {
					copyBtn.classList.add( 'is-copied' );
					const originalHTML = copyBtn.innerHTML;
					copyBtn.innerHTML = '<span class="dashicons dashicons-yes"></span> Kopirano!';
					setTimeout( function () {
						copyBtn.classList.remove( 'is-copied' );
						copyBtn.innerHTML = originalHTML;
					}, 2000 );
				} ).catch( function () {
					// fallback za starije browsere
					const range = document.createRange();
					range.selectNode( activePanel );
					window.getSelection().removeAllRanges();
					window.getSelection().addRange( range );
					document.execCommand( 'copy' );
					window.getSelection().removeAllRanges();
				} );
			} );
		}
	} );

	// ---------------------------------------------------------------------------
	// Custom Dropdown
	// ---------------------------------------------------------------------------

	document.querySelectorAll( '.cdc-dropdown' ).forEach( function ( dropdown ) {
		const trigger     = dropdown.querySelector( '.cdc-dropdown__trigger' );
		const menu        = dropdown.querySelector( '.cdc-dropdown__menu' );
		const hiddenInput = dropdown.querySelector( 'input[type="hidden"]' );
		const triggerText = dropdown.querySelector( '.cdc-dropdown__trigger-text' );

		if ( ! trigger || ! menu ) return;

		// Otvori/zatvori dropdown — samo jedan može biti otvoren istovremeno
		trigger.addEventListener( 'click', function ( e ) {
			e.stopPropagation();
			const wasOpen = dropdown.classList.contains( 'is-open' );

			// Zatvori sve otvorene dropdowne
			document.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				d.classList.remove( 'is-open' );
				const t = d.querySelector( '.cdc-dropdown__trigger' );
				if ( t ) t.setAttribute( 'aria-expanded', 'false' );
			} );

			// Otvori ovaj samo ako nije već bio otvoren
			if ( ! wasOpen ) {
				dropdown.classList.add( 'is-open' );
				trigger.setAttribute( 'aria-expanded', 'true' );
			}
		} );

		// Odabir opcije
		menu.addEventListener( 'click', function ( e ) {
			const option = e.target.closest( '.cdc-dropdown__option' );
			if ( ! option ) return;

			menu.querySelectorAll( '.cdc-dropdown__option' ).forEach( function ( o ) {
				o.classList.remove( 'is-selected' );
				o.setAttribute( 'aria-selected', 'false' );
			} );

			option.classList.add( 'is-selected' );
			option.setAttribute( 'aria-selected', 'true' );

			if ( hiddenInput )  hiddenInput.value       = option.dataset.value;
			if ( triggerText )  triggerText.textContent = option.textContent.trim();

			dropdown.classList.remove( 'is-open' );
			trigger.setAttribute( 'aria-expanded', 'false' );
		} );
	} );

	// Zatvori sve otvorene dropdown-e klikom van
	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.closest( '.cdc-dropdown' ) ) {
			document.querySelectorAll( '.cdc-dropdown.is-open' ).forEach( function ( d ) {
				d.classList.remove( 'is-open' );
				const t = d.querySelector( '.cdc-dropdown__trigger' );
				if ( t ) t.setAttribute( 'aria-expanded', 'false' );
			} );
		}
	} );

	// ---------------------------------------------------------------------------
	// Wizard navigacija (klikovi)
	// ---------------------------------------------------------------------------

	// Delegirani klik na cijeli document
	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '[data-wizard="next"]' ) ) {
			// Validacija na koraku 1 — mora biti odabran dobavljač
			if ( currentStep() === 1 ) {
				const selected = document.querySelector( 'input[type="radio"][name="cbc_supplier"]:checked' );
				if ( ! selected ) {
					if ( supplierNotice ) {
						supplierNotice.style.display = 'flex';
						supplierNotice.scrollIntoView( { behavior: 'smooth', block: 'center' } );
					}
					return;
				}
				if ( supplierNotice ) supplierNotice.style.display = 'none';
			}

			const next = currentStep() + 1;
			if ( next <= panels.length ) goToStep( next );
		}

		if ( e.target.closest( '[data-wizard="prev"]' ) ) {
			const prev = currentStep() - 1;
			if ( prev >= 1 ) goToStep( prev );
		}

		// Klik na broj koraka — samo natrag (is-done)
		const stepEl = e.target.closest( '.cdc-wizard-step' );
		if ( stepEl && stepEl.classList.contains( 'is-done' ) ) {
			const idx = Array.from( stepEls ).indexOf( stepEl );
			if ( idx !== -1 ) goToStep( idx + 1 );
		}
	} );

	// ---------------------------------------------------------------------------
	// Korak 2 — kredencijali, test veze i spremanje
	// ---------------------------------------------------------------------------

	const form     = document.getElementById( 'cbc-wizard-form' );
	const settings = window.cbcWizard || {};

	if ( ! form ) return;

	const errorNotice   = document.getElementById( 'cbc-connection-error' );
	const successNotice = document.getElementById( 'cbc-connection-success' );

	function showNotice( notice, message ) {
		if ( ! notice ) return;
		const text = notice.querySelector( '[data-cbc-error-text], [data-cbc-success-text]' );
		if ( text ) text.textContent = message;
		notice.style.display = 'flex';
	}

	function hideNotices() {
		[ errorNotice, successNotice ].forEach( function ( notice ) {
			if ( notice ) notice.style.display = 'none';
		} );
	}

	document.addEventListener( 'click', function ( e ) {
		const close = e.target.closest( '.cdc-notice__close' );
		if ( close ) close.closest( '.cdc-notice' ).style.display = 'none';
	} );

	/**
	 * Vraća slug odabranog dobavljača.
	 */
	function selectedSupplier() {
		const checked = form.querySelector( 'input[name="cbc_supplier"]:checked' );
		return checked ? checked.value : '';
	}

	/**
	 * Blok kredencijala odabranog dobavljača.
	 */
	function activeBlock() {
		const slug = selectedSupplier();
		return slug ? form.querySelector( '[data-supplier-fields="' + slug + '"]' ) : null;
	}

	/**
	 * Prikazuje samo polja odabranog dobavljača i njegov logo.
	 */
	function syncSupplierFields() {
		const slug = selectedSupplier();

		form.querySelectorAll( '[data-supplier-fields]' ).forEach( function ( block ) {
			block.hidden = block.dataset.supplierFields !== slug;
		} );

		form.querySelectorAll( '[data-supplier-logo]' ).forEach( function ( logo ) {
			logo.hidden = logo.dataset.supplierLogo !== slug;
		} );

		syncToggleGroups();
	}

	/**
	 * MSAN: polja vezana uz .p12 odnosno PEM način certifikata.
	 */
	function syncToggleGroups() {
		form.querySelectorAll( '[data-toggle-group]' ).forEach( function ( group ) {
			const chosen = group.querySelector( 'input[type="radio"]:checked' );
			const value  = chosen ? chosen.dataset.toggleValue : '';
			const block  = group.closest( '[data-supplier-fields]' );

			group.querySelectorAll( 'label' ).forEach( function ( label ) {
				label.classList.toggle( 'is-selected', label.contains( chosen ) );
			} );

			if ( ! block ) return;

			block.querySelectorAll( '[data-show-when]' ).forEach( function ( row ) {
				row.hidden = row.dataset.showWhen !== value;
			} );
		} );
	}

	form.addEventListener( 'change', function ( e ) {
		if ( e.target.name === 'cbc_supplier' ) {
			syncSupplierFields();
			hideNotices();
		}

		if ( e.target.dataset.toggleValue !== undefined ) {
			syncToggleGroups();
		}
	} );

	// Prikaz/skrivanje lozinke.
	form.addEventListener( 'click', function ( e ) {
		const toggle = e.target.closest( '.cdc-form-input-toggle' );
		if ( ! toggle ) return;

		const input = toggle.parentElement.querySelector( 'input' );
		const icon  = toggle.querySelector( '.dashicons' );
		if ( ! input ) return;

		const reveal = input.type === 'password';
		input.type = reveal ? 'text' : 'password';

		if ( icon ) {
			icon.classList.toggle( 'dashicons-visibility', ! reveal );
			icon.classList.toggle( 'dashicons-hidden', reveal );
		}
	} );

	/**
	 * Provjerava obavezna polja vidljivog bloka.
	 *
	 * @return {boolean} true kada je sve popunjeno.
	 */
	function validateCredentials() {
		const block = activeBlock();
		if ( ! block ) return false;

		let valid = true;

		block.querySelectorAll( '[data-cbc-required]' ).forEach( function ( input ) {
			const row = input.closest( '.cdc-form-row' );
			const skipped = row && row.hidden;
			const empty = ! skipped && input.value.trim() === '';

			if ( row ) row.classList.toggle( 'has-error', empty );
			if ( empty ) valid = false;
		} );

		return valid;
	}

	/**
	 * Šalje trenutne podatke na provjeru veze.
	 */
	function testConnection( button ) {
		const slug = selectedSupplier();

		if ( ! slug ) {
			showNotice( errorNotice, settings.missingStep1 );
			return;
		}

		if ( ! validateCredentials() ) {
			showNotice( errorNotice, settings.missingFields );
			return;
		}

		hideNotices();

		// set() overrides the form's own hidden action field.
		const data = new FormData( form );
		data.set( 'action', 'cbc_test_connection' );
		data.set( 'supplier', slug );
		data.set( 'nonce', settings.nonce );

		const original = button.innerHTML;
		button.disabled = true;
		button.innerHTML = '<span class="dashicons dashicons-update"></span> ' + settings.testing;

		fetch( settings.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				if ( result && result.success ) {
					showNotice( successNotice, result.data.message );
				} else {
					showNotice( errorNotice, ( result && result.data && result.data.message ) || settings.genericError );
				}
			} )
			.catch( function () {
				showNotice( errorNotice, settings.genericError );
			} )
			.finally( function () {
				button.disabled = false;
				button.innerHTML = original;
			} );
	}

	form.addEventListener( 'click', function ( e ) {
		const testBtn = e.target.closest( '[data-wizard="test"]' );
		if ( testBtn ) {
			e.preventDefault();
			testConnection( testBtn );
		}
	} );

	// Zadnja provjera prije slanja — server ionako ponovno testira vezu.
	form.addEventListener( 'submit', function ( e ) {
		if ( ! selectedSupplier() ) {
			e.preventDefault();
			showNotice( errorNotice, settings.missingStep1 );
			return;
		}

		if ( ! validateCredentials() ) {
			e.preventDefault();
			showNotice( errorNotice, settings.missingFields );
		}
	} );

	// Povratak iz neuspjelog spremanja vraća odabir i otvara korak 2.
	const preselected = form.dataset.selectedSupplier;

	if ( preselected ) {
		const radio = form.querySelector( 'input[name="cbc_supplier"][value="' + preselected + '"]' );

		if ( radio ) {
			radio.checked = true;
			syncSupplierFields();
			goToStep( 2 );
		}
	} else {
		syncSupplierFields();
	}
} )();
