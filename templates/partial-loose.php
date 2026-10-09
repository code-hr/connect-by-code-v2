<?php
/**
 * Connections that take a plan slot but were never saved as a supplier.
 * Hidden until the header button opens it.
 *
 * @var list<array{id: string, label: string, added: int}> $cbc_loose
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Wizard;

defined( 'ABSPATH' ) || exit;

if ( array() === $cbc_loose ) {
	return;
}
?>
<section class="cdc-loose" id="cbc-loose" hidden>
	<ul class="cdc-loose__list">
		<?php foreach ( $cbc_loose as $cbc_row ) : ?>
		<li class="cdc-loose__row">
			<div>
				<strong><?php echo esc_html( $cbc_row['label'] ); ?></strong>
				<?php if ( $cbc_row['added'] > 0 ) : ?>
				<small><?php echo esc_html( wp_date( 'j. n. Y. \u H:i', $cbc_row['added'] ) ); ?></small>
				<?php endif; ?>
			</div>
			<div class="cdc-loose__actions">
			<a class="cdc-btn cdc-btn--primary" href="<?php echo esc_url( Wizard::url( $cbc_row['id'] ) ); ?>"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></a>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cbc_connection_release">
				<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_row['id'] ); ?>">
				<input type="hidden" name="cbc_label" value="<?php echo esc_attr( $cbc_row['label'] ); ?>">
				<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
				<button type="submit" class="cdc-btn cdc-btn--danger"
					data-cdc-confirm-danger
					data-cdc-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: connection name */ __( 'Odvezati vezu %s?', 'connect-by-code' ), $cbc_row['label'] ) ); ?>"
					data-cdc-confirm="<?php echo esc_attr__( 'Veza i njezin katalog se brišu. Mjesto na planu se odmah oslobađa.', 'connect-by-code' ); ?>"
					data-cdc-confirm-ok="<?php echo esc_attr__( 'Odveži', 'connect-by-code' ); ?>">
					<?php echo esc_html__( 'Odveži', 'connect-by-code' ); ?>
				</button>
			</form>
			</div>
		</li>
		<?php endforeach; ?>
	</ul>
</section>
