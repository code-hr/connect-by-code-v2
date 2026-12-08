<?php
/**
 * Korak 5: sažetak, spremanje i prvi uvoz (katalog, zatim cijene i zalihe), napredak na popisu dobavljača.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-5" data-step="5">
	<div class="cdc-wizard-main">
		<div class="cdc-summary-card">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-media-document"></span>
				<strong><?php echo esc_html__( 'Sažetak', 'connect-by-code' ); ?></strong>
			</div>
			<p class="cdc-summary-card__sub"><?php echo esc_html__( 'Raspored se uključuje: cijene i zalihe svakih sat vremena, sadržaj jednom dnevno. Mijenjaš ga na stranici dobavljača.', 'connect-by-code' ); ?></p>
			<dl class="cdc-summary-card__list" id="cbc-summary"></dl>
		</div>

		<div class="cdc-wizard-footer">
			<div class="cdc-wizard-footer__step is-active">
				<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="back"><span class="dashicons dashicons-arrow-left-alt"></span> <?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
				<div class="cdc-wizard-footer__actions">
					<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="save" data-run="1"><span class="dashicons dashicons-saved"></span> <?php echo esc_html__( 'Spremi i pokreni prvi uvoz', 'connect-by-code' ); ?></button>
					<button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="save" data-run="0"><?php echo esc_html__( 'Spremi bez uvoza', 'connect-by-code' ); ?></button>
				</div>
			</div>
		</div>
	</div>
</div>
