<?php
/**
 * Tab Postavke: pause and resume, and the danger zone that deletes the supplier. Products always
 * stay in the shop; other suppliers take over the shared ones.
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
<div class="supplier__settings">
	<form class="panel panel--pause" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
		<input type="hidden" name="action" value="cbc_suppliers_pause">
		<input type="hidden" name="cbc_suppliers[]" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_back" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_paused" value="<?php echo $cbc_pause ? '1' : '0'; ?>">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Rad dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Pauza isključuje raspored. Povezivanje, kategorije i marže ostaju spremljeni, a uvoz se i dalje može pokrenuti ručno.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="panel__body">
			<div class="supplier__state <?php echo $cbc_working ? 'is-active' : ( 'is-error' === $cbc_row['status']['class'] ? 'is-error' : 'is-paused' ); ?>">
				<span><?php echo esc_html( $cbc_row['status']['label'] ); ?></span>
				<p><?php echo esc_html( $cbc_row['status']['title'] ); ?></p>
			</div>
			<div class="supplier__actions">
				<?php if ( $cbc_pause ) : ?>
				<button type="submit" class="btn btn--ghost btn--pause"><?php echo esc_html__( 'Pauziraj dobavljača', 'connect-by-code' ); ?></button>
				<?php else : ?>
				<button type="submit" class="btn btn--primary btn--play"><?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?></button>
				<?php endif; ?>
			</div>
		</div>
	</form>

	<section class="supplier__danger" aria-labelledby="cbc-supplier-danger-title">
		<h3 id="cbc-supplier-danger-title"><?php echo esc_html__( 'Opasna zona', 'connect-by-code' ); ?></h3>
		<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
			<input type="hidden" name="action" value="cbc_suppliers_delete">
			<input type="hidden" name="cbc_suppliers[]" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
			<div>
				<strong><?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Briše povezivanje, pristupne podatke, kategorije, marže i raspored. Proizvodi ostaju u trgovini, a zapisi u logu ostaju.', 'connect-by-code' ); ?></p>
				<fieldset class="pick">
					<legend>
						<?php
						/* translators: %s: number of products */
						echo esc_html( sprintf( __( 'Proizvodi dobavljača u trgovini: %s', 'connect-by-code' ), number_format_i18n( $cbc_row['products'] ) ) );
						?>
					</legend>
					<label class="pick__option">
						<input type="radio" name="cbc_products" value="stock" checked>
						<span><strong><?php echo esc_html__( 'Označi proizvode koje nitko drugi ne nudi kao "nema na zalihi"', 'connect-by-code' ); ?></strong>
						<small><?php echo esc_html__( 'Zajedničke proizvode preuzima drugi dobavljač s njegovom cijenom i zalihom.', 'connect-by-code' ); ?></small></span>
					</label>
					<label class="pick__option">
						<input type="radio" name="cbc_products" value="keep">
						<span><strong><?php echo esc_html__( 'Ostavi proizvode kakvi jesu', 'connect-by-code' ); ?></strong>
						<small><?php echo esc_html__( 'Cijena i zaliha ostaju kakve su sada; dalje ih uređuješ ručno.', 'connect-by-code' ); ?></small></span>
					</label>
				</fieldset>
			</div>
			<button type="submit" class="btn btn--danger btn--trash"
				data-cbc-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: supplier name */ __( 'Obrisati dobavljača %s?', 'connect-by-code' ), $cbc_row['label'] ) ); ?>"
				data-cbc-confirm="<?php echo esc_attr__( 'Dobavljač se uklanja u pozadini. Ovo se ne može poništiti; ponovno ga dodaješ kroz čarobnjak.', 'connect-by-code' ); ?>"
				data-cbc-confirm-ok="<?php echo esc_attr__( 'Obriši', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?></button>
		</form>
	</section>
</div>
