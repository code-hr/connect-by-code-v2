<?php
/**
 * Pregled: proizvodi ovog dobavljača u trgovini.
 *
 * @var string $cbc_supplier_id
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Supplier_Products;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
$cbc_products_q    = isset( $_GET['cbc_q'] ) ? sanitize_text_field( wp_unslash( $_GET['cbc_q'] ) ) : '';
$cbc_products_page = isset( $_GET['cbc_p'] ) ? absint( $_GET['cbc_p'] ) : 1;
// phpcs:enable

$cbc_dash           = '—';
$cbc_products_error = '';
$cbc_products       = array(
	'rows'  => array(),
	'total' => 0,
	'page'  => 1,
	'pages' => 1,
	'q'     => $cbc_products_q,
);

if ( ! class_exists( Supplier_Products::class, false ) ) {
	$file = CBC_PATH . 'includes/Admin/class-supplier-products.php';

	if ( is_readable( $file ) ) {
		require_once $file;
	}
}

try {
	$cbc_products = Supplier_Products::page( (string) $cbc_supplier_id, $cbc_products_page, $cbc_products_q );
} catch ( \Throwable $e ) {
	$cbc_products_error = $e->getMessage();

	if ( function_exists( 'error_log' ) ) {
		error_log( 'CBC products table: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
	}
}

$cbc_empty = array() === $cbc_products['rows'];
?>
<div class="cdc-product-table__head">
	<h2><?php echo esc_html__( 'Proizvodi', 'connect-by-code' ); ?></h2>
	<form class="cdc-search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
		<input type="hidden" name="page" value="<?php echo esc_attr( Supplier_Page::PAGE ); ?>">
		<input type="hidden" name="supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="text" name="cbc_q" value="<?php echo esc_attr( $cbc_products['q'] ); ?>"
			placeholder="<?php echo esc_attr__( 'Pretraži naziv, SKU ili EAN…', 'connect-by-code' ); ?>">
		<button class="cdc-button" type="submit">
			<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
				<path
					d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
					stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
			</svg>
		</button>
	</form>
</div>
<div class="cdc-product-table">
	<table class="cdc-data-table">
		<thead>
			<tr>
				<th class="cdc-data-table__name"><?php echo esc_html__( 'Proizvod', 'connect-by-code' ); ?></th>
				<th class="cdc-product-table__sku"><?php echo esc_html__( 'SKU', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Kategorija (dobavljač)', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Kategorija (Woo)', 'connect-by-code' ); ?></th>
				<th class="cdc-product-table__cost"><?php echo esc_html__( 'Cijena (dobavljač)', 'connect-by-code' ); ?></th>
				<th class="cdc-product-table__price"><?php echo esc_html__( 'Cijena (prodajna)', 'connect-by-code' ); ?></th>
				<th class="cdc-product-table__date"><?php echo esc_html__( 'Dodan / ažuriran', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Status', 'connect-by-code' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( '' !== $cbc_products_error ) : ?>
			<tr class="cdc-data-table__empty-row">
				<td colspan="8">
					<div class="cdc-data-table__empty">
						<div class="cdc-data-table__empty-content">
							<strong><?php echo esc_html__( 'Tablica proizvoda se nije učitala.', 'connect-by-code' ); ?></strong>
							<p><?php echo esc_html( $cbc_products_error ); ?></p>
						</div>
					</div>
				</td>
			</tr>
			<?php elseif ( $cbc_empty ) : ?>
			<tr class="cdc-data-table__empty-row">
				<td colspan="8">
					<div class="cdc-data-table__empty">
						<div class="cdc-data-table__empty-content">
							<?php if ( '' !== $cbc_products['q'] ) : ?>
							<strong><?php echo esc_html__( 'Nema proizvoda za ovu pretragu', 'connect-by-code' ); ?></strong>
							<p><?php echo esc_html__( 'Promijeni pojam ili prikaži sve proizvode ovog dobavljača.', 'connect-by-code' ); ?></p>
							<div class="cdc-data-table__actions">
								<a href="<?php echo esc_url( Supplier_Products::url( $cbc_supplier_id ) ); ?>" class="cdc-btn cdc-btn--primary">
									<?php echo esc_html__( 'Prikaži sve', 'connect-by-code' ); ?>
								</a>
							</div>
							<?php else : ?>
							<strong><?php echo esc_html__( 'Još nema proizvoda ovog dobavljača u trgovini.', 'connect-by-code' ); ?></strong>
							<p><?php echo esc_html__( 'Pojavit će se nakon prvog uvoza.', 'connect-by-code' ); ?></p>
							<?php endif; ?>
						</div>
					</div>
				</td>
			</tr>
			<?php else : ?>
				<?php foreach ( $cbc_products['rows'] as $cbc_item ) : ?>
			<tr>
				<td class="cdc-data-table__name">
					<?php if ( '' !== $cbc_item['url'] ) : ?>
					<a href="<?php echo esc_url( $cbc_item['url'] ); ?>" class="cdc-product-table__product">
					<?php else : ?>
					<span class="cdc-product-table__product">
					<?php endif; ?>
						<?php if ( '' !== $cbc_item['image'] ) : ?>
						<img src="<?php echo esc_url( $cbc_item['image'] ); ?>" alt="">
						<?php endif; ?>
						<span class="cdc-product-table__product-copy">
							<strong><?php echo esc_html( '' !== $cbc_item['name'] ? $cbc_item['name'] : $cbc_dash ); ?></strong>
							<?php if ( '' !== ( $cbc_item['variation'] ?? '' ) ) : ?>
							<small><?php echo esc_html( $cbc_item['variation'] ); ?></small>
							<?php endif; ?>
							<?php if ( '' !== $cbc_item['ean'] ) : ?>
							<small><?php echo esc_html( $cbc_item['ean'] ); ?></small>
							<?php endif; ?>
						</span>
					<?php if ( '' !== $cbc_item['url'] ) : ?>
					</a>
					<?php else : ?>
					</span>
					<?php endif; ?>
				</td>
				<td class="cdc-product-table__sku"><?php echo esc_html( $cbc_item['sku'] ); ?></td>
				<td><?php echo esc_html( '' !== $cbc_item['supplier_cat'] ? $cbc_item['supplier_cat'] : $cbc_dash ); ?></td>
				<td><?php echo esc_html( '' !== $cbc_item['woo_cat'] ? $cbc_item['woo_cat'] : $cbc_dash ); ?></td>
				<td class="cdc-product-table__cost"><?php echo esc_html( '' !== $cbc_item['cost'] ? $cbc_item['cost'] : $cbc_dash ); ?></td>
				<td class="cdc-product-table__price">
					<?php if ( '' !== $cbc_item['price'] ) : ?>
					<span data-tooltip="<?php echo esc_attr( $cbc_item['tip'] ); ?>"><?php echo esc_html( $cbc_item['price'] ); ?></span>
					<?php else : ?>
					<span><?php echo esc_html( $cbc_dash ); ?></span>
					<?php endif; ?>
				</td>
				<td class="cdc-product-table__date"><?php echo esc_html( '' !== $cbc_item['when'] ? $cbc_item['when'] : $cbc_dash ); ?></td>
				<td>
					<span class="cdc-product-table__badge <?php echo esc_attr( $cbc_item['state_class'] ); ?>"><?php echo esc_html( $cbc_item['state'] ); ?></span>
				</td>
			</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>

	<?php if ( ! $cbc_empty ) : ?>
	<div class="cdc-product-table__foot">
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: rows on this page, 2: all rows */
					__( 'Prikazano %1$s od %2$s proizvoda', 'connect-by-code' ),
					number_format_i18n( count( $cbc_products['rows'] ) ),
					number_format_i18n( $cbc_products['total'] )
				)
			);
			?>
		</p>
		<?php if ( $cbc_products['pages'] > 1 ) : ?>
		<nav class="cdc-product-table__pager" aria-label="<?php echo esc_attr__( 'Stranice proizvoda', 'connect-by-code' ); ?>">
			<?php
			$cbc_now = $cbc_products['page'];
			$cbc_to  = min( $cbc_products['pages'], max( 1, $cbc_now - 2 ) + 4 );
			$cbc_from = max( 1, $cbc_to - 4 );
			?>
			<?php if ( $cbc_now > 1 ) : ?>
			<a href="<?php echo esc_url( Supplier_Products::url( $cbc_supplier_id, $cbc_now - 1, $cbc_products['q'] ) ); ?>" aria-label="<?php echo esc_attr__( 'Prethodna', 'connect-by-code' ); ?>">&lt;</a>
			<?php else : ?>
			<span class="is-disabled">&lt;</span>
			<?php endif; ?>
			<?php for ( $cbc_i = $cbc_from; $cbc_i <= $cbc_to; $cbc_i++ ) : ?>
				<?php if ( $cbc_i === $cbc_now ) : ?>
			<span class="is-current" aria-current="page"><?php echo esc_html( (string) $cbc_i ); ?></span>
				<?php else : ?>
			<a href="<?php echo esc_url( Supplier_Products::url( $cbc_supplier_id, $cbc_i, $cbc_products['q'] ) ); ?>"><?php echo esc_html( (string) $cbc_i ); ?></a>
				<?php endif; ?>
			<?php endfor; ?>
			<?php if ( $cbc_now < $cbc_products['pages'] ) : ?>
			<a href="<?php echo esc_url( Supplier_Products::url( $cbc_supplier_id, $cbc_now + 1, $cbc_products['q'] ) ); ?>" aria-label="<?php echo esc_attr__( 'Sljedeća', 'connect-by-code' ); ?>">&gt;</a>
			<?php else : ?>
			<span class="is-disabled">&gt;</span>
			<?php endif; ?>
		</nav>
		<?php endif; ?>
	</div>
	<?php endif; ?>
</div>
