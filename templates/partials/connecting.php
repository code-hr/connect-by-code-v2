<?php
/**
 * Connecting to a supplier (Probe::view()): the spinner, what is done now, the bar (the share when
 * it is known, otherwise moving), its numbers, and every source with its state (is-wait,
 * is-download, is-read, is-done, is-failed). One for the wizard and the supplier page, inside
 * partials/sources.php; sources.js shows it while the probe runs, admin.js connecting() fills it in.
 * Tab Mapiranje shows it while "Osvježi uzorak" runs, under its own title ($cbc_connecting_title).
 *
 * @var string $cbc_connecting_title Optional.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="connecting" data-cbc-connecting hidden>
	<span class="connecting__spinner" aria-hidden="true"></span>
	<h2><?php echo esc_html( $cbc_connecting_title ?? __( 'Povezivanje s dobavljačem', 'connect-by-code' ) ); ?></h2>
	<p class="connecting__phase" aria-live="polite" data-cbc-connecting-phase><?php echo esc_html__( 'Uspostavljanje veze…', 'connect-by-code' ); ?></p>
	<div class="connecting__bar is-busy" role="progressbar" aria-valuemin="0" aria-valuemax="100" data-cbc-connecting-bar><span></span></div>
	<p class="connecting__detail" data-cbc-connecting-detail></p>
	<ul class="connecting__sources" data-cbc-connecting-sources></ul>
</div>
