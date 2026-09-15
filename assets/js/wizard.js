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
} )();
