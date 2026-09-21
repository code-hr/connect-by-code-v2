<?php
/**
 * Pregled — zadnji obrađeni proizvodi ovog dobavljača.
 *
 * $cbc_recent_products ostaje prazan dok Woo uvoz ne postoji.
 *
 * @var array<int, array<string, mixed>>                 $cbc_recent_products
 * @var string                                           $cbc_label
 * @var string                                           $cbc_sync_url
 * @var string                                           $cbc_price_url
 * @var int                                              $cbc_recent_total
 * @var int                                              $cbc_recent_page
 * @var int                                              $cbc_recent_pages
 * @var int                                              $cbc_recent_offset
 * @var callable                                         $cbc_products_page_url
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_recent_products = is_array( $cbc_recent_products ?? null ) ? $cbc_recent_products : array();
$cbc_recent_total    = isset( $cbc_recent_total ) ? (int) $cbc_recent_total : count( $cbc_recent_products );
$cbc_recent_page     = isset( $cbc_recent_page ) ? max( 1, (int) $cbc_recent_page ) : 1;
$cbc_recent_pages    = isset( $cbc_recent_pages ) ? max( 1, (int) $cbc_recent_pages ) : 1;
$cbc_recent_offset   = isset( $cbc_recent_offset ) ? max( 0, (int) $cbc_recent_offset ) : 0;
$cbc_has_products    = array() !== $cbc_recent_products;
$cbc_dash            = '—';

$cbc_action_map = array(
	'created' => array( 'is-created', __( 'Kreiran', 'connect-by-code' ) ),
	'updated' => array( 'is-updated', __( 'Ažuriran', 'connect-by-code' ) ),
	'skipped' => array( 'is-skipped', __( 'Preskočen', 'connect-by-code' ) ),
);
?>
<div class="cdc-product-table__head" id="cbc-recent-products">
    <h2>Primjeri obrađenih proizvoda</h2>
    <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>">Prikaži sve proizvode</a>
</div>
<div class="cdc-table cdc-product-table">
    <table class="cdc-data-table">
        <thead>
            <tr>
                <th class="cdc-product-table__index">#</th>
                <th class="cdc-data-table__name">Proizvod (dobavljač)</th>
                <th class="cdc-product-table__sku">SKU</th>
                <th class="cdc-product-table__action">Akcija</th>
                <th class="cdc-product-table__cost">Cijena (nabavna)</th>
                <th class="cdc-product-table__price">Cijena (prodajna)</th>
                <th class="cdc-product-table__result">Status</th>
            </tr>
        </thead>
        <tbody>
            <?php if ( ! $cbc_has_products ) : ?>
            <tr class="cdc-data-table__empty-row">
                <td colspan="7">
                    <div class="cdc-data-table__empty">
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/illustrations/empty-suppliers.webp' ); ?>"
                            alt="Još nema obrađenih proizvoda">
                        <div class="cdc-data-table__empty-content">
                            <strong>Još nema obrađenih proizvoda</strong>
                            <p>Zadnji kreirani i ažurirani proizvodi ovog dobavljača. Pokrenite katalog na Sinkronizaciji.</p>
                            <div class="cdc-data-table__actions">
                                <a href="<?php echo esc_url( $cbc_sync_url ); ?>" class="cdc-btn cdc-btn--primary">
                                    <span class="dashicons dashicons-update"></span>
                                    <span>Sinkronizacija</span>
                                </a>
                                <a href="<?php echo esc_url( $cbc_price_url ); ?>" class="cdc-btn cdc-btn--ghost">
                                    <span>Cijene i pravila</span>
                                </a>
                            </div>
                            <div class="info-sections">
                                <div class="info-section">
                                    <span class="dashicons dashicons-plus-alt"></span>
                                    <p>Kreiraj nove u Woo</p>
                                </div>
                                <div class="info-section">
                                    <span class="dashicons dashicons-update"></span>
                                    <p>Ažuriraj cijene i zalihe</p>
                                </div>
                                <div class="info-section">
                                    <span class="dashicons dashicons-hidden"></span>
                                    <p>Preskoči bez slike ili zalihe</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </td>
            </tr>
            <?php
			else :
				foreach ( $cbc_recent_products as $cbc_i => $cbc_item ) :
					$cbc_item     = is_array( $cbc_item ) ? $cbc_item : array();
					$cbc_action   = sanitize_key( (string) ( $cbc_item['action'] ?? '' ) );
					$cbc_act      = $cbc_action_map[ $cbc_action ] ?? $cbc_action_map['skipped'];
					$cbc_ok       = 'ok' === ( $cbc_item['status'] ?? '' );
					$cbc_cost     = $cbc_item['cost'] ?? null;
					$cbc_price    = $cbc_item['price'] ?? null;
					$cbc_image    = (string) ( $cbc_item['image'] ?? '' );
					$cbc_title    = (string) ( $cbc_item['title'] ?? '' );
					$cbc_sku      = (string) ( $cbc_item['sku'] ?? '' );
					$cbc_supplier = (string) ( $cbc_item['supplier'] ?? $cbc_label );
					?>
            <tr>
                <td class="cdc-product-table__index"><?php echo esc_html( (string) ( $cbc_recent_offset + $cbc_i + 1 ) ); ?></td>
                <td class="cdc-data-table__name">
                    <span class="cdc-product-table__product">
                        <?php if ( '' !== $cbc_image ) : ?>
                        <img src="<?php echo esc_url( $cbc_image ); ?>" alt="<?php echo esc_attr( $cbc_title ); ?>">
                        <?php endif; ?>
                        <span class="cdc-product-table__product-copy">
                            <strong><?php echo esc_html( $cbc_title ); ?></strong>
                            <small><?php echo esc_html( $cbc_supplier ); ?></small>
                        </span>
                    </span>
                </td>
                <td class="cdc-product-table__sku"><?php echo esc_html( '' !== $cbc_sku ? $cbc_sku : $cbc_dash ); ?>
                </td>
                <td class="cdc-product-table__action">
                    <span
                        class="cdc-product-table__badge <?php echo esc_attr( $cbc_act[0] ); ?>"><?php echo esc_html( $cbc_act[1] ); ?></span>
                </td>
                <td class="cdc-product-table__cost">
                    <?php echo is_numeric( $cbc_cost ) ? esc_html( number_format( (float) $cbc_cost, 2, ',', '.' ) . ' €' ) : esc_html( $cbc_dash ); ?>
                </td>
                <td class="cdc-product-table__price">
                    <?php echo is_numeric( $cbc_price ) ? esc_html( number_format( (float) $cbc_price, 2, ',', '.' ) . ' €' ) : esc_html( $cbc_dash ); ?>
                </td>
                <td class="cdc-product-table__result">
                    <span class="cdc-product-table__status <?php echo $cbc_ok ? 'is-ok' : 'is-muted'; ?>">
                        <span
                            class="dashicons <?php echo $cbc_ok ? 'dashicons-yes-alt' : 'dashicons-marker'; ?>"></span>
                        <?php echo $cbc_ok ? 'Uspješno' : 'Nije uvezen'; ?>
                    </span>
                </td>
            </tr>
            <?php
				endforeach;
			endif;
			?>
        </tbody>
    </table>
    <?php if ( $cbc_has_products ) : ?>
    <div class="cdc-product-table__foot">
        <p>
			<?php
			printf(
				/* translators: 1: shown, 2: total */
				esc_html__( 'Prikazano %1$s od %2$s proizvoda', 'connect-by-code' ),
				esc_html( (string) count( $cbc_recent_products ) ),
				esc_html( (string) $cbc_recent_total )
			);
			?>
        </p>
        <?php if ( $cbc_recent_pages > 1 && is_callable( $cbc_products_page_url ?? null ) ) : ?>
        <nav class="cdc-product-table__pager"
            aria-label="<?php echo esc_attr__( 'Stranice proizvoda', 'connect-by-code' ); ?>">
            <?php if ( $cbc_recent_page > 1 ) : ?>
            <a href="<?php echo esc_url( $cbc_products_page_url( $cbc_recent_page - 1 ) ); ?>"
                aria-label="<?php echo esc_attr__( 'Prethodna', 'connect-by-code' ); ?>">&lt;</a>
            <?php else : ?>
            <span class="is-disabled" aria-label="<?php echo esc_attr__( 'Prethodna', 'connect-by-code' ); ?>">&lt;</span>
            <?php endif; ?>
            <?php
			$cbc_from = max( 1, $cbc_recent_page - 2 );
			$cbc_to   = min( $cbc_recent_pages, $cbc_from + 4 );
			$cbc_from = max( 1, $cbc_to - 4 );
			for ( $cbc_p = $cbc_from; $cbc_p <= $cbc_to; $cbc_p++ ) :
				if ( $cbc_p === $cbc_recent_page ) :
					?>
            <span class="is-current" aria-current="page"><?php echo (int) $cbc_p; ?></span>
            <?php else : ?>
            <a href="<?php echo esc_url( $cbc_products_page_url( $cbc_p ) ); ?>"><?php echo (int) $cbc_p; ?></a>
            <?php
				endif;
			endfor;
			?>
            <?php if ( $cbc_recent_page < $cbc_recent_pages ) : ?>
            <a href="<?php echo esc_url( $cbc_products_page_url( $cbc_recent_page + 1 ) ); ?>"
                aria-label="<?php echo esc_attr__( 'Sljedeća', 'connect-by-code' ); ?>">&gt;</a>
            <?php else : ?>
            <span class="is-disabled" aria-label="<?php echo esc_attr__( 'Sljedeća', 'connect-by-code' ); ?>">&gt;</span>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>