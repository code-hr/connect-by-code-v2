/**
 * Supplier pricing tab: rounding dropdown and live Woo price preview.
 */
( function () {
	'use strict';

	const form = document.getElementById( 'cbc-pricing-form' );

	if ( ! form ) {
		return;
	}

	function parseAmount( raw ) {
		let s = String( raw || '' ).trim();

		if ( ! s ) {
			return 0;
		}

		s = s.replace( /[\s€$]/g, '' ).replace( /\u00a0/g, '' );

		const hasComma = s.indexOf( ',' ) !== -1;
		const hasDot   = s.indexOf( '.' ) !== -1;

		if ( hasComma && hasDot ) {
			if ( s.lastIndexOf( ',' ) > s.lastIndexOf( '.' ) ) {
				s = s.replace( /\./g, '' ).replace( ',', '.' );
			} else {
				s = s.replace( /,/g, '' );
			}
		} else if ( hasComma ) {
			s = s.replace( ',', '.' );
		}

		s = s.replace( /[^0-9.\-]/g, '' );
		const n = parseFloat( s );

		return Number.isFinite( n ) ? n : 0;
	}

	function sanitizeRounding( raw ) {
		return raw === '099' || raw === 'round' || raw === 'none' || raw === 'inherit' ? raw : 'none';
	}

	function resolveRounding( raw ) {
		raw = sanitizeRounding( raw );

		if ( raw === 'inherit' ) {
			return sanitizeRounding( form.dataset.pluginRounding || 'none' ) === 'inherit'
				? 'none'
				: sanitizeRounding( form.dataset.pluginRounding || 'none' );
		}

		return raw;
	}

	function applyRounding( price, rounding ) {
		rounding = sanitizeRounding( rounding );

		if ( price <= 0 ) {
			return 0;
		}

		if ( rounding === '099' ) {
			return Math.round( ( Math.floor( price ) + 0.99 ) * 100 ) / 100;
		}

		if ( rounding === 'round' ) {
			return Math.round( price );
		}

		return Math.round( price * 100 ) / 100;
	}

	function breakdown( cost, margin, minProfit, vatRate, rounding ) {
		cost      = Math.max( 0, cost );
		margin    = Math.max( 0, margin );
		minProfit = Math.max( 0, minProfit );
		vatRate   = Math.max( 0, vatRate );
		rounding  = sanitizeRounding( rounding );

		const afterMargin  = cost * ( 1 + ( margin / 100 ) );
		const marginAmount = afterMargin - cost;
		const minApplied   = minProfit > 0 && marginAmount < minProfit;
		const net          = minApplied ? cost + minProfit : afterMargin;
		const vatAmount    = vatRate > 0 ? net * ( vatRate / 100 ) : 0;
		const beforeRound  = net + vatAmount;
		const price        = applyRounding( beforeRound, rounding );

		return {
			cost: cost,
			margin: margin,
			marginAmount: marginAmount,
			minProfit: minProfit,
			minApplied: minApplied,
			net: net,
			vatRate: vatRate,
			vatAmount: vatAmount,
			beforeRound: beforeRound,
			rounding: rounding,
			price: price,
		};
	}

	function formatEuro( n ) {
		return Number( n ).toLocaleString( 'hr-HR', {
			minimumFractionDigits: 2,
			maximumFractionDigits: 2,
		} ) + ' €';
	}

	function setPreview( name, value, hidden ) {
		const el = form.querySelector( '[data-cbc-preview="' + name + '"]' );

		if ( ! el ) {
			return;
		}

		if ( value !== undefined && value !== null ) {
			el.textContent = value;
		}

		if ( hidden === true ) {
			el.hidden = true;
		} else if ( hidden === false ) {
			el.hidden = false;
		}
	}

	function fieldNumber( id, fallback ) {
		const el = document.getElementById( id );

		if ( ! el || el.value === '' ) {
			const n = parseAmount( fallback );

			return Number.isFinite( n ) ? n : 0;
		}

		const n = parseAmount( el.value );

		return Number.isFinite( n ) ? n : parseAmount( fallback );
	}

	function updatePreview() {
		const sampleKey  = form.dataset.sampleKey || '';
		const emptyEl    = document.getElementById( 'cbc-pricing-empty' );
		const listEl     = document.getElementById( 'cbc-pricing-preview' );
		const totalEl    = document.getElementById( 'cbc-pricing-total' );
		const hasSample  = sampleKey !== '';

		if ( emptyEl ) {
			emptyEl.hidden = hasSample;
		}

		if ( listEl ) {
			listEl.hidden = ! hasSample;
		}

		if ( totalEl ) {
			totalEl.hidden = ! hasSample;
		}


		if ( ! hasSample ) {
			return;
		}

		const cost      = parseAmount( form.dataset.sampleCost || '0' );
		const margin    = fieldNumber( 'cbc_margin', form.dataset.pluginMargin || '0' );
		const minProfit = fieldNumber( 'cbc_min_profit', form.dataset.pluginMinProfit || '0' );
		const vatRate   = fieldNumber( 'cbc_vat_rate', form.dataset.pluginVat || '0' );
		const rounding  = resolveRounding( ( document.getElementById( 'cbc_rounding' ) || {} ).value || 'inherit' );
		const row       = breakdown( cost, margin, minProfit, vatRate, rounding );

		setPreview( 'source', sampleKey );
		setPreview( 'cost', formatEuro( row.cost ) );
		setPreview( 'margin-label', 'Marža ' + row.margin + '%' );
		setPreview( 'margin', ( row.marginAmount >= 0 ? '+' : '' ) + formatEuro( row.marginAmount ) );
		setPreview( 'min-label', 'Min. zarada', ! row.minApplied );
		setPreview( 'min', '+' + formatEuro( row.minProfit ), ! row.minApplied );
		setPreview( 'net', formatEuro( row.net ) );
		setPreview( 'vat-label', 'PDV ' + row.vatRate + '%', ! ( row.vatRate > 0 ) );
		setPreview( 'vat', '+' + formatEuro( row.vatAmount ), ! ( row.vatRate > 0 ) );
		setPreview( 'round-label', 'Zaokruživanje', row.rounding === 'none' );
		setPreview( 'round', formatEuro( row.beforeRound ) + ' → ' + formatEuro( row.price ), row.rounding === 'none' );
		setPreview( 'price', formatEuro( row.price ) );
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

			updatePreview();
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

	form.addEventListener( 'input', function ( e ) {
		if ( e.target.closest( '.cdc-wizard-card' ) ) {
			updatePreview();
		}
	} );

	updatePreview();
} )();
