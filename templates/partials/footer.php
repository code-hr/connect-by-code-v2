<?php
/**
 * Page footer: guide and support, then copyright.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;
?>
<footer class="footer">
	<div class="footer__support">
		<p><span class="footer__icon" aria-hidden="true"></span><?php echo esc_html__( 'Pogledajte vodič ili kontaktirajte podršku.', 'connect-by-code' ); ?></p>
		<div class="footer__actions">
			<a class="btn btn--ghost btn--document" href="<?php echo esc_url( Links::GUIDE ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Pogledaj vodič', 'connect-by-code' ); ?></a>
			<a class="btn btn--link" href="<?php echo esc_url( Links::CONTACT ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Kontaktiraj podršku', 'connect-by-code' ); ?></a>
		</div>
	</div>
	<div class="footer__bottom">
		<?php /* translators: %s: plugin version */ ?>
		<p><?php echo esc_html( sprintf( __( 'Copyright © 2026 Connect by CODE. • Verzija %s', 'connect-by-code' ), CBC_VERSION ) ); ?></p>
		<p><?php echo esc_html__( 'Hvala što koristite Connect by CODE. ❤️', 'connect-by-code' ); ?></p>
	</div>
</footer>
