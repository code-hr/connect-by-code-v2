<?php
/**
 * Tab navigacija na stranici pojedinog dobavljača.
 *
 * @var array<string, mixed> $cbc_supplier_row
 * @var string               $cbc_supplier_tab
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_supplier_tab = isset( $cbc_supplier_tab ) ? (string) $cbc_supplier_tab : 'overview';
$cbc_supplier_id  = (int) ( $cbc_supplier_row['id'] ?? 0 );

$cbc_nav_base = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $cbc_supplier_id );

$cbc_nav_items = array(
	'overview'    => array( 'dashicons-admin-home', 'Pregled' ),
	'connection'  => array( 'dashicons-admin-network', 'Povezivanje' ),
	'categories'  => array( 'dashicons-category', 'Kategorije' ),
	'brands'      => array( 'dashicons-awards', 'Marža po brendu', 'PRO', \ConnectByCode\License\License_Service::allows_brand_margin() ),
	'articles'    => array( 'dashicons-products', 'Marža po artiklu', 'BUSINESS', \ConnectByCode\License\License_Service::allows_article_margin() ),
	'fields'      => array( 'dashicons-tag', 'Polja' ),
	'pricing'     => array( 'dashicons-money-alt', 'Cijene i pravila' ),
	'settings'    => array( 'dashicons-admin-generic', 'Postavke' ),
);
?>
<ul class="navigation">
	<?php foreach ( $cbc_nav_items as $cbc_nav_slug => $cbc_nav_item ) : ?>
		<?php
		$cbc_nav_url = 'overview' === $cbc_nav_slug
			? $cbc_nav_base
			: $cbc_nav_base . '&tab=' . rawurlencode( $cbc_nav_slug );
		$cbc_nav_active  = $cbc_supplier_tab === $cbc_nav_slug ? ' active' : '';
		$cbc_nav_locked  = array_key_exists( 3, $cbc_nav_item ) && empty( $cbc_nav_item[3] );
		$cbc_nav_badge   = isset( $cbc_nav_item[2] ) ? (string) $cbc_nav_item[2] : '';
		?>
		<li class="navigation__item<?php echo esc_attr( $cbc_nav_active . ( $cbc_nav_locked ? ' is-disabled' : '' ) ); ?>">
			<?php if ( $cbc_nav_locked ) : ?>
			<span class="navigation__lock">
				<span class="dashicons <?php echo esc_attr( $cbc_nav_item[0] ); ?>"></span>
				<?php echo esc_html( $cbc_nav_item[1] ); ?>
				<?php if ( '' !== $cbc_nav_badge ) : ?>
				<span class="navigation__badge"><?php echo esc_html( $cbc_nav_badge ); ?></span>
				<?php endif; ?>
			</span>
			<?php else : ?>
			<a href="<?php echo esc_url( $cbc_nav_url ); ?>">
				<span class="dashicons <?php echo esc_attr( $cbc_nav_item[0] ); ?>"></span>
				<?php echo esc_html( $cbc_nav_item[1] ); ?>
			</a>
			<?php endif; ?>
		</li>
	<?php endforeach; ?>
</ul>
