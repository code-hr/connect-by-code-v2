<?php
/**
 * Tab Postavke: pauza i nastavak rada, i opasna zona za brisanje dobavljača. Proizvodi uvijek
 * ostaju u trgovini; zajedničke proizvode preuzimaju drugi dobavljači.
 *
 * @var string $cbc_supplier_id
 * @var array  $cbc_row
 * @var string $cbc_post_url
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;

defined( 'ABSPATH' ) || exit;

$cbc_working = $cbc_row['enabled'] && 'is-active' === $cbc_row['status']['class'];
$cbc_pause   = $cbc_row['enabled'] && 'is-error' !== $cbc_row['status']['class'];
?>
<div class="cdc-supplier-settings cdc-supplier-settings--split">
	<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="cdc-wizard-card">
		<input type="hidden" name="action" value="cbc_suppliers_pause">
		<input type="hidden" name="cbc_suppliers[]" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_back" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_paused" value="<?php echo $cbc_pause ? '1' : '0'; ?>">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<div class="cdc-wizard-card__head">
			<span class="dashicons dashicons-controls-pause"></span>
			<div class="cdc-wizard-card__title">
				<strong><?php echo esc_html__( 'Rad dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Pauza isključuje raspored. Povezivanje, kategorije i marže ostaju spremljeni, a uvoz se i dalje može pokrenuti ručno.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="cdc-wizard-card__body">
			<div class="cdc-supplier-state <?php echo $cbc_working ? 'is-active' : ( 'is-error' === $cbc_row['status']['class'] ? 'is-error' : 'is-paused' ); ?>">
				<span class="cdc-supplier-state__badge"><?php echo esc_html( $cbc_row['status']['label'] ); ?></span>
				<p><?php echo esc_html( $cbc_row['status']['title'] ); ?></p>
			</div>
			<div class="cdc-supplier-settings__actions">
				<?php if ( $cbc_pause ) : ?>
				<button type="submit" class="cdc-btn cdc-btn--ghost"><span class="dashicons dashicons-controls-pause" aria-hidden="true"></span> <?php echo esc_html__( 'Pauziraj dobavljača', 'connect-by-code' ); ?></button>
				<?php else : ?>
				<button type="submit" class="cdc-btn cdc-btn--primary"><span class="dashicons dashicons-controls-play" aria-hidden="true"></span> <?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?></button>
				<?php endif; ?>
			</div>
		</div>
	</form>

	<section class="cdc-settings-danger cdc-settings-danger--card" aria-labelledby="cbc-supplier-danger-title">
		<h3 id="cbc-supplier-danger-title"><?php echo esc_html__( 'Opasna zona', 'connect-by-code' ); ?></h3>
		<form class="cdc-settings-danger__row" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
			<input type="hidden" name="action" value="cbc_suppliers_delete">
			<input type="hidden" name="cbc_suppliers[]" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
			<div>
				<strong><?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Briše povezivanje, pristupne podatke, kategorije, marže i raspored. Proizvodi ostaju u trgovini, a zapisi u logu ostaju.', 'connect-by-code' ); ?></p>
				<fieldset class="cdc-pick">
					<legend>
						<?php
						/* translators: %s: number of products */
						echo esc_html( sprintf( __( 'Proizvodi dobavljača u trgovini: %s', 'connect-by-code' ), number_format_i18n( $cbc_row['products'] ) ) );
						?>
					</legend>
					<label class="cdc-pick__option">
						<input type="radio" name="cbc_products" value="stock" checked>
						<span><strong><?php echo esc_html__( 'Označi proizvode koje nitko drugi ne nudi kao "nema na zalihi"', 'connect-by-code' ); ?></strong>
						<small><?php echo esc_html__( 'Zajedničke proizvode preuzima drugi dobavljač s njegovom cijenom i zalihom.', 'connect-by-code' ); ?></small></span>
					</label>
					<label class="cdc-pick__option">
						<input type="radio" name="cbc_products" value="keep">
						<span><strong><?php echo esc_html__( 'Ostavi proizvode kakvi jesu', 'connect-by-code' ); ?></strong>
						<small><?php echo esc_html__( 'Cijena i zaliha ostaju kakve su sada; dalje ih uređuješ ručno.', 'connect-by-code' ); ?></small></span>
					</label>
				</fieldset>
			</div>
			<button type="submit" class="cdc-btn cdc-btn--danger"
				data-cdc-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: supplier name */ __( 'Obrisati dobavljača %s?', 'connect-by-code' ), $cbc_row['label'] ) ); ?>"
				data-cdc-confirm="<?php echo esc_attr__( 'Dobavljač se uklanja u pozadini. Ovo se ne može poništiti; ponovno ga dodaješ kroz čarobnjak.', 'connect-by-code' ); ?>"
				data-cdc-confirm-ok="<?php echo esc_attr__( 'Obriši', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-trash" aria-hidden="true"></span> <?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?>
			</button>
		</form>
	</section>
</div>
