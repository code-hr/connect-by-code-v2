<?php
/**
 * Tabovi na stranici dobavljača.
 *
 * @var string $cbc_supplier_id
 * @var string $cbc_supplier_tab
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;

defined( 'ABSPATH' ) || exit;
?>
<ul class="navigation">
	<?php
	foreach ( Supplier_Page::tabs() as $cbc_nav_slug => $cbc_nav_item ) :
		$cbc_nav_classes = ( $cbc_supplier_tab === $cbc_nav_slug ? ' active' : '' ) . ( $cbc_nav_item[3] ? '' : ' is-disabled' );
		?>
	<li class="navigation__item<?php echo esc_attr( $cbc_nav_classes ); ?>">
		<?php if ( $cbc_nav_item[3] ) : ?>
		<a href="<?php echo esc_url( Supplier_Page::url( $cbc_supplier_id, $cbc_nav_slug ) ); ?>" data-cbc-tab="<?php echo esc_attr( $cbc_nav_slug ); ?>">
			<span class="dashicons <?php echo esc_attr( $cbc_nav_item[0] ); ?>" aria-hidden="true"></span>
			<?php echo esc_html( $cbc_nav_item[1] ); ?>
		</a>
		<?php else : ?>
		<span class="navigation__lock" data-tooltip="<?php echo esc_attr__( 'Dostupno u višem paketu.', 'connect-by-code' ); ?>" tabindex="0">
			<span class="dashicons <?php echo esc_attr( $cbc_nav_item[0] ); ?>" aria-hidden="true"></span>
			<?php echo esc_html( $cbc_nav_item[1] ); ?>
			<span class="navigation__badge"><?php echo esc_html( $cbc_nav_item[2] ); ?></span>
		</span>
		<?php endif; ?>
	</li>
	<?php endforeach; ?>
</ul>
