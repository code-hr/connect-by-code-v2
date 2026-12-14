<?php
/**
 * Napredno: one panel to read a sealed V1 export. Shown to administrators.
 *
 * @var bool $cbc_admin
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Migration\Importer;

defined( 'ABSPATH' ) || exit;

if ( empty( $cbc_admin ) ) {
	return;
}

$cbc_v1_view = Importer::view();
$cbc_v1_rows = is_array( $cbc_v1_view['preview']['suppliers'] ?? null ) ? $cbc_v1_view['preview']['suppliers'] : array();
$cbc_v1_links = is_array( $cbc_v1_view['preview']['links'] ?? null ) ? $cbc_v1_view['preview']['links'] : array();
?>
<form class="panel panel--settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
	<input type="hidden" name="action" value="cbc_v1_preview" data-cbc-keep>
	<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Uvezi konfiguraciju iz V1', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Učitaj šifriranu datoteku izvezenu na ovoj trgovini. Pregled ništa ne sprema i ne pokreće sinkronizaciju.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="panel__body">
		<?php if ( '' !== (string) $cbc_v1_view['imported'] ) : ?>
			<?php
			$cbc_alert_type    = 'success';
			$cbc_alert_message = sprintf(
				/* translators: %s: number of suppliers */
				__( 'Konfiguracija je uvezena. Novih dobavljača: %s. Sinkronizacija nije pokrenuta.', 'connect-by-code' ),
				$cbc_v1_view['imported']
			);
			include CBC_PATH . 'templates/partials/alert.php';
			?>
		<?php endif; ?>
		<?php if ( isset( $cbc_v1_view['preview']['error'] ) ) : ?>
			<?php
			$cbc_alert_type    = 'error';
			$cbc_alert_message = (string) $cbc_v1_view['preview']['error'];
			include CBC_PATH . 'templates/partials/alert.php';
			?>
		<?php endif; ?>
		<label class="upload" for="cbc-v1-file">
			<input class="upload__input" id="cbc-v1-file" type="file" name="cbc_v1_file" accept=".cbc,application/octet-stream">
			<span class="upload__name"><?php echo esc_html__( 'Odaberi datoteku', 'connect-by-code' ); ?></span>
		</label>
		<p><button type="submit" class="btn btn--primary"><?php echo esc_html__( 'Pregledaj', 'connect-by-code' ); ?></button></p>
		<?php if ( ! empty( $cbc_v1_view['preview']['vat'] ) ) : ?>
			<?php
			$cbc_alert_type    = 'warning';
			$cbc_alert_message = (string) $cbc_v1_view['preview']['vat'];
			include CBC_PATH . 'templates/partials/alert.php';
			?>
		<?php endif; ?>
		<?php if ( $cbc_v1_rows ) : ?>
			<?php foreach ( $cbc_v1_rows as $cbc_v1_row ) : ?>
				<div class="panel__row">
					<span><?php echo esc_html( (string) $cbc_v1_row['name'] ); ?></span>
					<strong>
						<?php
						echo esc_html(
							'' !== (string) $cbc_v1_row['blocked']
								? (string) $cbc_v1_row['blocked']
								: sprintf(
									/* translators: 1: categories, 2: brands, 3: articles */
									__( 'Kategorije %1$d, brendovi %2$d, artikli %3$d', 'connect-by-code' ),
									(int) $cbc_v1_row['categories'],
									(int) $cbc_v1_row['brands'],
									(int) $cbc_v1_row['skus']
								)
						);
						?>
					</strong>
				</div>
				<?php foreach ( (array) $cbc_v1_row['warnings'] as $cbc_v1_warning ) : ?>
					<p><?php echo esc_html( (string) $cbc_v1_warning ); ?></p>
				<?php endforeach; ?>
			<?php endforeach; ?>
			<?php if ( ! empty( $cbc_v1_view['preview']['conflicts'] ) ) : ?>
				<p><strong><?php echo esc_html__( 'Proizvodi koji se ne prenose automatski', 'connect-by-code' ); ?></strong></p>
				<?php foreach ( array_slice( (array) $cbc_v1_view['preview']['conflicts'], 0, 20 ) as $cbc_v1_conflict ) : ?>
					<p><?php echo esc_html( (string) $cbc_v1_conflict['supplier'] . ' / ' . (string) $cbc_v1_conflict['sku'] . ' → #' . (string) $cbc_v1_conflict['product_id'] . ' (' . (string) $cbc_v1_conflict['class'] . ')' ); ?></p>
				<?php endforeach; ?>
			<?php endif; ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: links kept, 2: links held back */
						__( 'Veze istog SKU-a: %1$d. Zaustavljeno zbog EAN-a, varijacija ili zaključavanja: %2$d. Ti se proizvodi ne spajaju i ne razdvajaju automatski.', 'connect-by-code' ),
						(int) ( $cbc_v1_links['K2'] ?? 0 ),
						(int) ( $cbc_v1_links['K1'] ?? 0 ) + (int) ( $cbc_v1_links['K3a'] ?? 0 ) + (int) ( $cbc_v1_links['K3b'] ?? 0 ) + (int) ( $cbc_v1_links['K3c'] ?? 0 ) + (int) ( $cbc_v1_links['locked'] ?? 0 )
					)
				);
				?>
			</p>
		<?php endif; ?>
	</div>
</form>
<?php if ( $cbc_v1_rows ) : ?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="cbc_v1_import" data-cbc-keep>
	<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
	<p>
		<button type="submit" class="btn btn--primary"
			data-cbc-confirm
			data-cbc-confirm-title="<?php echo esc_attr__( 'Uvesti konfiguraciju iz V1?', 'connect-by-code' ); ?>"
			data-cbc-confirm="<?php echo esc_attr__( 'Spremaju se dobavljači, marže i veze istog SKU-a. Sinkronizacija se ne pokreće. Ako uvoz ne uspije, trgovina ostaje kakva je bila.', 'connect-by-code' ); ?>"
			data-cbc-confirm-ok="<?php echo esc_attr__( 'Uvezi', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Uvezi', 'connect-by-code' ); ?></button>
	</p>
</form>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="cbc_v1_cancel">
	<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
	<p><button type="submit" class="btn btn--ghost"><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button></p>
</form>
<?php endif; ?>
