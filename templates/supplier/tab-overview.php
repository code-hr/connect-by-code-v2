<?php
/**
 * Tab Pregled: this supplier in numbers, its schedule and manual imports.
 *
 * @var string                     $cbc_supplier_id
 * @var string                     $cbc_supplier_tab
 * @var array<string, mixed>       $cbc_source Sources::get().
 * @var list<array<string, mixed>> $cbc_rows   This supplier's Imports row, with schedule.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\License\License;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

$cbc_row        = $cbc_rows[0] ?? null;
$cbc_margins    = Margins::get( $cbc_supplier_id );
$cbc_own_margin = $cbc_margins['pricing']['margin'];
$cbc_margin     = null !== $cbc_own_margin ? $cbc_own_margin : (float) Settings::pricing()['margin'];
$cbc_rule_bits  = array();
$cbc_cats       = count( $cbc_margins['categories'] );

if ( $cbc_cats > 0 ) {
	$cbc_rule_bits[] = sprintf(
		/* translators: %s: number of categories with a margin */
		_n( '%s kategorija', '%s kategorije', $cbc_cats, 'connect-by-code' ),
		number_format_i18n( $cbc_cats )
	);
}

if ( License::allows_brand_margin() ) {
	$cbc_brands = count( array_unique( array_merge( array_keys( $cbc_margins['brands'] ), array_keys( $cbc_margins['brand_categories'] ) ) ) );

	if ( $cbc_brands > 0 ) {
		$cbc_rule_bits[] = sprintf(
			/* translators: %s: number of brands with a margin */
			_n( '%s brend', '%s brendovi', $cbc_brands, 'connect-by-code' ),
			number_format_i18n( $cbc_brands )
		);
	}
}

if ( License::allows_article_margin() ) {
	$cbc_articles = count( $cbc_margins['articles'] );

	if ( $cbc_articles > 0 ) {
		$cbc_rule_bits[] = sprintf(
			/* translators: %s: number of articles with a margin */
			_n( '%s artikl', '%s artikli', $cbc_articles, 'connect-by-code' ),
			number_format_i18n( $cbc_articles )
		);
	}
}

$cbc_rule_counts = $cbc_rule_bits ? implode( ' · ', $cbc_rule_bits ) : __( 'Uredi marže', 'connect-by-code' );
$cbc_imported    = null !== $cbc_row ? (int) $cbc_row['products'] : 0;
$cbc_tab_link    = static fn ( string $tab, string $label ): string => '<a href="' . esc_url( Supplier_Page::url( $cbc_supplier_id, $tab ) ) . '" data-cbc-tab="' . esc_attr( $tab ) . '">' . esc_html( $label ) . '</a>';
$cbc_imported_at = null !== $cbc_row && (int) $cbc_row['imported_at'] > 0 ? Format::when( (int) $cbc_row['imported_at'] ) : '—';

if ( null !== $cbc_row && (int) $cbc_row['updated_at'] > 0 ) {
	$cbc_update_foot = sprintf(
		/* translators: %s: when prices last updated */
		__( 'Cijene %s', 'connect-by-code' ),
		Format::when( (int) $cbc_row['updated_at'] )
	);
} else {
	$cbc_update_foot = '—';
}
?>
<div class="cdc-supplier-overview" data-tab="overview"<?php echo 'overview' === $cbc_supplier_tab ? '' : ' hidden'; ?>>
	<div class="cdc-stats">
		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-products"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'U trgovini', 'connect-by-code' ); ?></span>
					<?php if ( $cbc_imported > 0 ) : ?>
					<strong><?php echo esc_html( number_format_i18n( $cbc_imported ) ); ?></strong>
					<?php else : ?>
					<strong class="is-empty">&mdash;</strong>
					<?php endif; ?>
				</div>
			</div>
			<?php if ( null !== $cbc_row && (int) $cbc_row['catalog']['products'] > 0 ) : ?>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-database"></span>
				<span>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: products in the supplier's whole catalog, 2: products in the chosen categories */
							__( 'Katalog dobavljača %1$s · u odabiru %2$s', 'connect-by-code' ),
							number_format_i18n( (int) $cbc_row['catalog']['products'] ),
							number_format_i18n( (int) $cbc_row['catalog']['selected'] )
						)
					);
					?>
				</span>
			</p>
			<?php endif; ?>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-category"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Kategorije u odabiru', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( null !== $cbc_row ? $cbc_row['mapping']['label'] : '—' ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-edit"></span>
				<span><?php echo $cbc_tab_link( 'categories', __( 'Uredi odabir', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_tab_link. ?></span>
			</p>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-update"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Zadnji uvoz', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( $cbc_imported_at ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-update"></span>
				<span><?php echo esc_html( $cbc_update_foot ); ?></span>
			</p>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-money-alt"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html( null !== $cbc_own_margin ? __( 'Zadana marža dobavljača', 'connect-by-code' ) : __( 'Zadana marža iz Postavki', 'connect-by-code' ) ); ?></span>
					<strong><?php echo esc_html( rtrim( rtrim( number_format_i18n( $cbc_margin, 2 ), '0' ), ',.' ) . ' %' ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-chart-line"></span>
				<span><?php echo $cbc_tab_link( 'pricing', $cbc_rule_counts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_tab_link. ?></span>
			</p>
		</section>
	</div>

	<?php include CBC_PATH . 'templates/supplier/partial-products.php'; ?>

	<?php
	$cbc_schedule_return = $cbc_supplier_id;
	include CBC_PATH . 'templates/sync/tab-schedule.php';
	?>
</div>
