<?php
/**
 * Step 2: a background test fetch (at most 50 MB, 60 s) and the sample: number of records and the
 * first three products.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel wizard__panel--aside" data-step="2" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__head">
			<h2><?php echo esc_html__( 'Test i uzorak', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Probni dohvat čita najviše 50 MB i ništa ne upisuje u trgovinu.', 'connect-by-code' ); ?></p>
		</div>

		<div class="wizard__busy" data-wizard-busy hidden>
			<div class="wizard__busy-card">
				<p aria-live="polite" data-wizard-status></p>
			</div>
		</div>

		<div data-wizard-result></div>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary btn--next" data-wizard="next" disabled><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></button>
		</div>
	</div>

	<aside class="wizard__aside">
		<div class="wizard__tip wizard__tip--search">
			<h3><?php echo esc_html__( 'Što provjerava proba', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Dohvaća feed jednom, pronalazi zapise i polja i prebrojava proizvode. Veliki feed se čita do 50 MB, pa broj tada piše kao najmanje toliko.', 'connect-by-code' ); ?></p>
		</div>
		<div class="wizard__tip wizard__tip--shield">
			<h3><?php echo esc_html__( 'Ništa se ne uvozi', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Proba ne mijenja proizvode, kategorije ni cijene u trgovini. Uvoz kreće tek na zadnjem koraku, kad ga pokreneš.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</section>
