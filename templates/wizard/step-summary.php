<?php
/**
 * Step summary: summary, saving and the first import (catalogue, then prices and stock); its progress shows
 * on the supplier list.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel" data-step="summary" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__summary">
			<h2><?php echo esc_html__( 'Sažetak', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Raspored se uključuje: cijene i zalihe svakih sat vremena, sadržaj jednom dnevno. Mijenjaš ga na stranici dobavljača.', 'connect-by-code' ); ?></p>
			<dl data-wizard-summary></dl>
		</div>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<div class="wizard__actions">
				<button type="button" class="btn btn--primary btn--saved" data-wizard="save" data-run="1"><?php echo esc_html__( 'Spremi i pokreni prvi uvoz', 'connect-by-code' ); ?></button>
				<button type="button" class="btn btn--ghost" data-wizard="save" data-run="0"><?php echo esc_html__( 'Spremi bez uvoza', 'connect-by-code' ); ?></button>
			</div>
		</div>
	</div>
</section>
