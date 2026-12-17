<?php
/**
 * Connections never saved as a supplier: connecting, failed or connected and not configured.
 * Hidden until the header button opens it.
 *
 * @var list<array{id: string, label: string, added: int, state: string}> $cbc_loose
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
				<small>
				<?php
				echo esc_html(
					array(
						'checking'  => __( 'Povezivanje u tijeku', 'connect-by-code' ),
						'failed'    => __( 'Povezivanje nije uspjelo', 'connect-by-code' ),
						'connected' => __( 'Povezano, postavke nisu spremljene', 'connect-by-code' ),
					)[ $cbc_row['state'] ]
				);
				?>
				</small>
				<?php if ( $cbc_row['added'] > 0 ) : ?>
				<small><?php echo esc_html( wp_date( 'j. n. Y. \u H:i', $cbc_row['added'] ) ); ?></small>
				<?php endif; ?>
			</div>
			<div class="cdc-loose__actions">
			<?php
			$cbc_remove_label = 'checking' === $cbc_row['state'] ? __( 'Otkaži povezivanje', 'connect-by-code' ) : __( 'Ukloni vezu', 'connect-by-code' );

			if ( 'connected' === $cbc_row['state'] ) :
				?>
			<a class="cdc-btn cdc-btn--primary" href="<?php echo esc_url( Wizard::url( $cbc_row['id'] ) ); ?>"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></a>
			<?php elseif ( 'failed' === $cbc_row['state'] ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cbc_connection_retry">
				<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_row['id'] ); ?>">
				<input type="hidden" name="cbc_label" value="<?php echo esc_attr( $cbc_row['label'] ); ?>">
				<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
				<button type="submit" class="cdc-btn cdc-btn--primary"><?php echo esc_html__( 'Pokušaj ponovno', 'connect-by-code' ); ?></button>
			</form>
			<a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( Wizard::url( $cbc_row['id'] ) ); ?>"><?php echo esc_html__( 'Uredi podatke', 'connect-by-code' ); ?></a>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cbc_connection_release">
				<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_row['id'] ); ?>">
				<input type="hidden" name="cbc_label" value="<?php echo esc_attr( $cbc_row['label'] ); ?>">
				<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
				<button type="submit" class="cdc-btn cdc-btn--danger"
					data-cdc-confirm-danger
					data-cdc-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: connection name */ __( 'Ukloniti vezu %s?', 'connect-by-code' ), $cbc_row['label'] ) ); ?>"
					data-cdc-confirm="<?php echo esc_attr__( 'Povezivanje staje, a veza i njezin katalog se brišu. Spremljeni dobavljači se ne mijenjaju.', 'connect-by-code' ); ?>"
					data-cdc-confirm-ok="<?php echo esc_attr( $cbc_remove_label ); ?>">
					<?php echo esc_html( $cbc_remove_label ); ?>
				</button>
			</form>
			</div>
		</li>
		<?php endforeach; ?>
	</ul>
</section>
