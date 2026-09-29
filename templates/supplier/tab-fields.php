<?php
/**
 * Tab Polja — mapiranje kataloga na WooCommerce polja.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Plugin;
use ConnectByCode\Support\Catalog_Store;
use ConnectByCode\Sync\Spec_Store;

defined( 'ABSPATH' ) || exit;

if ( ! $cbc_supplier ) {
	echo '<p>Dobavljač nije pronađen.</p>';
	return;
}

$cbc_supplier_id = (int) ( $cbc_supplier_row['id'] ?? 0 );
$cbc_error       = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_saved       = isset( $_GET['cbc_saved'] );

$cbc_catalog = is_array( $cbc_supplier_row['catalog_meta'] ?? null ) ? $cbc_supplier_row['catalog_meta'] : array();
$cbc_fields  = is_array( $cbc_catalog['sample_fields'] ?? null ) ? $cbc_catalog['sample_fields'] : array();
$cbc_cache   = (string) ( $cbc_catalog['cache_file'] ?? '' );
$cbc_price   = '';

if ( ( '' === $cbc_cache || ! is_readable( $cbc_cache ) ) && 'microline' === $cbc_supplier->id() ) {
	$cbc_dir = Catalog_Store::dir();

	if ( ! is_wp_error( $cbc_dir ) ) {
		$cbc_hits = glob( $cbc_dir . '/microline-*.xml' ) ?: array();

		if ( array() !== $cbc_hits ) {
			$cbc_cache = (string) $cbc_hits[0];
		}
	}
}

$cbc_products = (string) ( $cbc_catalog['products_file'] ?? '' );
$cbc_is_msan  = 'msan' === $cbc_supplier->id();
$cbc_msan_xml = '';

if ( $cbc_is_msan ) {
	if ( '' !== $cbc_products && is_readable( $cbc_products ) ) {
		$cbc_cache     = $cbc_products;
		$cbc_live      = Indexer::msan_sample_fields( $cbc_products );
		$cbc_msan_xml  = Indexer::covered_xml();

		if ( array() !== $cbc_live ) {
			$cbc_fields = $cbc_live;
		}

		$cbc_base = preg_replace( '/\.plist$/', '', $cbc_products );

		foreach ( array( 'price', 'avail', 'ean' ) as $cbc_ext ) {
			$cbc_side = $cbc_base . '.' . $cbc_ext;

			if ( ! is_readable( $cbc_side ) ) {
				continue;
			}

			$cbc_fields = Indexer::merge_sample_fields(
				$cbc_fields,
				Indexer::msan_sample_fields( $cbc_side )
			);
		}

		$cbc_spec  = $cbc_base . '.spec';
		$cbc_pairs = is_readable( $cbc_spec ) ? Indexer::msan_spec_pairs( $cbc_spec ) : array();
		$cbc_fields = Indexer::insert_spec_field( $cbc_fields, $cbc_pairs );
	} else {
		$cbc_fields = array();
		$cbc_cache  = '';
	}
} elseif ( '' !== $cbc_cache && is_readable( $cbc_cache ) ) {
	$cbc_live = Indexer::sample_fields_from_file( $cbc_cache );

	if ( array() !== $cbc_live ) {
		$cbc_fields = $cbc_live;
	}
}

if ( 'also' === $cbc_supplier->id() ) {
	$cbc_cnet = (string) ( $cbc_catalog['cnet_file'] ?? '' );

	if ( ( '' === $cbc_cnet || ! is_readable( $cbc_cnet ) ) && '' !== $cbc_cache ) {
		$cbc_maybe = preg_replace( '/\.xml$/', '.cnet', $cbc_cache );
		$cbc_cnet  = is_string( $cbc_maybe ) && is_readable( $cbc_maybe ) ? $cbc_maybe : '';
	}

	$cbc_sci = '';
	$cbc_id  = (int) ( $cbc_supplier_row['id'] ?? 0 );

	if ( $cbc_id > 0 ) {
		$cbc_creds = Plugin::instance()->repository()->credentials( $cbc_id );
		$cbc_sci   = trim( (string) ( $cbc_creds['sci_id'] ?? '' ) );
	}

	if ( '' !== $cbc_cnet && is_readable( $cbc_cnet ) ) {
		$cbc_sku    = Indexer::also_first_article( $cbc_cache );
		$cbc_fields = Indexer::merge_sample_fields(
			$cbc_fields,
			Indexer::also_cnet_fields( $cbc_cnet, $cbc_sku, $cbc_sci )
		);
	}

	$cbc_fields = Indexer::insert_spec_field(
		Indexer::label_also_fields( $cbc_fields ),
		Spec_Store::richest( 'also' )
	);
} elseif ( 'asbis' === $cbc_supplier->id() ) {
	$cbc_small = '' !== $cbc_cache ? Indexer::asbis_first_image( $cbc_cache ) : '';

	if ( '' !== $cbc_small ) {
		$cbc_large = Indexer::asbis_larger_image( $cbc_small );

		if ( '' !== $cbc_large && $cbc_large !== $cbc_small ) {
			$cbc_fields = Indexer::merge_sample_fields(
				$cbc_fields,
				array(
					array(
						'key'    => 'LARGE_IMAGE',
						'label'  => 'Slika (HD)',
						'sample' => $cbc_large,
					),
				)
			);
		}
	}

	$cbc_plist = (string) ( $cbc_catalog['content_file'] ?? '' );

	if ( ( '' === $cbc_plist || ! is_readable( $cbc_plist ) ) && '' !== $cbc_cache ) {
		$cbc_maybe = preg_replace( '/\.xml$/', '.plist', $cbc_cache );
		$cbc_plist = is_string( $cbc_maybe ) && is_readable( $cbc_maybe ) ? $cbc_maybe : '';
	}

	if ( '' !== $cbc_plist && is_readable( $cbc_plist ) ) {
		$cbc_wic    = Indexer::asbis_first_wic( $cbc_cache );
		$cbc_fields = Indexer::merge_sample_fields(
			$cbc_fields,
			Indexer::asbis_content_fields( $cbc_plist, $cbc_wic )
		);
	}

	$cbc_fields = Indexer::insert_spec_field(
		Indexer::asbis_with_name_field( Indexer::label_asbis_fields( $cbc_fields ) ),
		Indexer::spec_pairs()
	);
} elseif ( 'microline' === $cbc_supplier->id() ) {
	$cbc_price = (string) ( $cbc_catalog['price_file'] ?? '' );

	if ( ( '' === $cbc_price || ! Indexer::is_microline_price_file( $cbc_price ) ) && '' !== $cbc_cache ) {
		$cbc_maybe = preg_replace( '/\.xml$/', '.price', $cbc_cache );
		$cbc_price = is_string( $cbc_maybe ) && Indexer::is_microline_price_file( $cbc_maybe ) ? $cbc_maybe : '';
	}

	if ( '' !== $cbc_price && Indexer::is_microline_price_file( $cbc_price ) ) {
		$cbc_fields = Indexer::merge_sample_fields(
			$cbc_fields,
			Indexer::microline_stock_fields( $cbc_price )
		);
		$cbc_fields = Indexer::microline_brand_sample( $cbc_fields, $cbc_price );
	}

	$cbc_fields = Indexer::insert_spec_field(
		Indexer::label_microline_fields( $cbc_fields ),
		Spec_Store::richest( 'microline' )
	);
}

$cbc_fields = Indexer::drop_category_fields( $cbc_fields );

$cbc_settings = is_array( $cbc_supplier_row['settings'] ?? null ) ? $cbc_supplier_row['settings'] : array();
$cbc_field_map = is_array( $cbc_settings['field_map'] ?? null ) ? $cbc_settings['field_map'] : array();
$cbc_has_map  = array() !== $cbc_field_map;
$cbc_field_overrides = array();

if ( 'asbis' === $cbc_supplier->id() ) {
	$cbc_field_overrides = array_merge( $cbc_field_overrides, Indexer::asbis_field_overrides( $cbc_field_map ) );
}
$cbc_stock_mode    = Wizard_Controller::stock_mode( $cbc_settings );
$cbc_stock_kind    = Wizard_Controller::stock_kind( $cbc_settings );
$cbc_stock_saved   = '' !== $cbc_stock_kind;
$cbc_stock_values  = Wizard_Controller::stock_values( $cbc_settings );
$cbc_stock_visible = Wizard_Controller::field_map_has_stock( $cbc_field_map );
$cbc_field_uniques = is_array( $cbc_catalog['field_uniques'] ?? null ) ? $cbc_catalog['field_uniques'] : array();
$cbc_field_kinds   = is_array( $cbc_catalog['field_kinds'] ?? null ) ? $cbc_catalog['field_kinds'] : array();

if ( array() === $cbc_field_uniques && 'microline' === $cbc_supplier->id() && ! empty( $cbc_price ) && Indexer::is_microline_price_file( $cbc_price ) ) {
	$cbc_stats         = Indexer::field_stats_from_file( $cbc_price, array( 'item', 'ITEM', 'product' ) );
	$cbc_field_uniques = $cbc_stats['field_uniques'];
	$cbc_field_kinds   = $cbc_stats['field_kinds'];
} elseif ( array() === $cbc_field_uniques && '' !== $cbc_cache && is_readable( $cbc_cache ) ) {
	$cbc_elements = 'asbis' === $cbc_supplier->id()
		? array( 'PRICE' )
		: ( 'also' === $cbc_supplier->id() ? array( 'viewCustomerDiscount' ) : array() );

	if ( array() !== $cbc_elements ) {
		$cbc_stats         = Indexer::field_stats_from_file( $cbc_cache, $cbc_elements );
		$cbc_field_uniques = $cbc_stats['field_uniques'];
		$cbc_field_kinds   = $cbc_stats['field_kinds'];
	}
}

if ( $cbc_stock_visible && '' === $cbc_stock_kind ) {
	foreach ( $cbc_field_map as $cbc_src => $cbc_row ) {
		if ( ! is_array( $cbc_row ) || 'stock' !== (string) ( $cbc_row['woo'] ?? '' ) ) {
			continue;
		}

		$cbc_stock_kind    = (string) ( $cbc_field_kinds[ (string) $cbc_src ] ?? 'values' );
		$cbc_guess_uniques = is_array( $cbc_field_uniques[ (string) $cbc_src ] ?? null ) ? $cbc_field_uniques[ (string) $cbc_src ] : array();

		if ( array() === $cbc_stock_values && array() !== $cbc_guess_uniques ) {
			$cbc_stock_values = array_filter( Indexer::default_stock_map( $cbc_guess_uniques ) );
		}

		break;
	}
}
$cbc_wc_fields = Wizard_Controller::wc_fields();
$cbc_wc_names = array( '' => '— Nije mapirano —' );
$cbc_product_slugs = array();

foreach ( Wizard_Controller::wc_product_fields() as $cbc_product_field ) {
	$cbc_product_slugs[ (string) ( $cbc_product_field['slug'] ?? '' ) ] = true;
}

foreach ( $cbc_wc_fields as $cbc_wc_field ) {
	$cbc_wc_name = (string) $cbc_wc_field['name'];

	if ( ! empty( $cbc_wc_field['required'] ) ) {
		$cbc_wc_name .= ' *';
	}

	$cbc_wc_names[ (string) $cbc_wc_field['slug'] ] = $cbc_wc_name;
}

$cbc_label    = $cbc_supplier->label();
$cbc_total    = 0;
$cbc_selected = 0;
$cbc_sample   = array();
$cbc_chevron  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

$cbc_field_group = static function ( string $key ): string {
	$k = strtolower( $key );

	if ( preg_match( '/price|stock|ean|gtin|barcode|cost|avail|qty|quantity|margin/', $k ) ) {
		return 'pricing';
	}

	if ( preg_match( '/sku|itemkey|^key$|productcode|productname|(^|_)(id|name|title)(_|$)/', $k ) ) {
		return 'product';
	}

	return 'other';
};

$cbc_type_label = static function ( string $type ): string {
	return 'variation' === $type ? 'Polje za varijacije' : 'Tekst polje';
};

foreach ( $cbc_fields as $cbc_field ) {
	$cbc_key = (string) ( $cbc_field['key'] ?? '' );

	if ( '' === $cbc_key ) {
		continue;
	}

	++$cbc_total;
	$cbc_sample[ $cbc_key ] = (string) ( $cbc_field['sample'] ?? '' );

	$cbc_sel = is_array( $cbc_field_map[ $cbc_key ] ?? null ) ? $cbc_field_map[ $cbc_key ] : array();
	$cbc_over = is_array( $cbc_field_overrides[ $cbc_key ] ?? null ) ? $cbc_field_overrides[ $cbc_key ] : null;
	$cbc_on_count = null !== $cbc_over ? ! empty( $cbc_over['enabled'] ) : ( $cbc_has_map && ! empty( $cbc_sel['enabled'] ) );

	if ( $cbc_on_count ) {
		++$cbc_selected;
	}
}

$cbc_cache_xml = '' !== $cbc_msan_xml ? $cbc_msan_xml : Indexer::covered_xml();

if ( '' === $cbc_cache_xml && '' !== $cbc_cache && is_readable( $cbc_cache ) ) {
	$cbc_cache_xml = $cbc_is_msan
		? Indexer::msan_first_product_xml( $cbc_cache )
		: Indexer::first_element_xml( $cbc_cache );
}

$cbc_has_specs = false;

foreach ( $cbc_fields as $cbc_field ) {
	if ( is_array( $cbc_field ) && 'Specifikacije' === (string) ( $cbc_field['key'] ?? '' ) ) {
		$cbc_has_specs = true;
		break;
	}
}

$cbc_render_xml_node = static function ( \SimpleXMLElement $node, int $depth = 0 ) use ( &$cbc_render_xml_node ): void {
	if ( $depth > 5 ) {
		return;
	}

	$name     = $node->getName();
	$children = $node->children();
	$text     = trim( (string) $node );
	$open     = $depth < 2 ? ' open' : '';

	if ( count( $children ) > 0 ) {
		echo '<details' . $open . '>';
		echo '<summary><span class="cdc-xml-tag">&lt;' . esc_html( $name ) . '&gt;</span></summary>';

		$shown = 0;

		foreach ( $children as $child ) {
			if ( $shown >= 40 ) {
				echo '<div class="cdc-xml-leaf"><span class="cdc-xml-value">…</span></div>';
				break;
			}

			$cbc_render_xml_node( $child, $depth + 1 );
			++$shown;
		}

		echo '<div class="cdc-xml-close' . ( 0 === $depth ? ' last-close' : '' ) . '"><span class="cdc-xml-tag">&lt;/' . esc_html( $name ) . '&gt;</span></div>';
		echo '</details>';
		return;
	}

	echo '<details>';
	echo '<summary><span class="cdc-xml-tag">&lt;' . esc_html( $name ) . '&gt;</span></summary>';
	echo '<div class="cdc-xml-leaf"><span class="cdc-xml-value">' . esc_html( $text ) . '</span></div>';
	echo '<div class="cdc-xml-close' . ( 0 === $depth ? ' last-close' : '' ) . '"><span class="cdc-xml-tag">&lt;/' . esc_html( $name ) . '&gt;</span></div>';
	echo '</details>';
};

$cbc_xml_from_cache = null;

if ( '' !== $cbc_cache_xml ) {
	$cbc_stripped = preg_replace( '/\sxmlns(?::\w+)?="[^"]*"/i', '', $cbc_cache_xml ) ?? $cbc_cache_xml;
	libxml_use_internal_errors( true );
	$cbc_xml_from_cache = simplexml_load_string( $cbc_stripped );
	libxml_clear_errors();

	if ( false === $cbc_xml_from_cache ) {
		$cbc_xml_from_cache = null;
	}
}

$cbc_feed_problem = Indexer::last_feed_problem();

if ( '' === $cbc_feed_problem ) {
	$cbc_feed_problem = Indexer::feed_problem( $cbc_cache );
}
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="cbc-fields-form"
    class="cdc-fields">

    <input type="hidden" name="action" value="cbc_save_fields">
    <?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
    <input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">
    <script type="application/json" id="cbc-stock-meta">
    <?php echo wp_json_encode( array( 'uniques' => $cbc_field_uniques, 'kinds' => $cbc_field_kinds ) ); ?>
    </script>

    <div class="cdc-fields__main">

        <div class="cdc-fields__busy" id="cbc-fields-busy" hidden>
            <div class="cdc-fields__busy-card">
                <span class="cdc-fields__spinner" aria-hidden="true"></span>
                <p class="cdc-fields__busy-status" id="cbc-fields-busy-status" aria-live="polite">Spajanje…</p>
                <div class="cdc-fields__progress">
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill" id="cbc-fields-busy-fill" style="width:0%"></span>
                    </div>
                    <span class="cdc-fields__pct" id="cbc-fields-busy-pct">0%</span>
                </div>
            </div>
        </div>

        <div class="cdc-notice cdc-notice--error" id="cbc-fields-error" role="alert"
            style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
            <span class="cdc-notice__icon dashicons dashicons-warning"></span>
            <p data-cbc-error-text><?php echo esc_html( $cbc_error ); ?></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-notice cdc-notice--success" id="cbc-fields-success" role="status"
            style="<?php echo $cbc_saved ? 'display:flex;' : 'display:none;'; ?>">
            <span class="cdc-notice__icon dashicons dashicons-yes"></span>
            <p data-cbc-success-text>
                <?php echo $cbc_saved ? esc_html__( 'Mapiranje polja je spremljeno.', 'connect-by-code' ) : ''; ?></p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>

        <div class="cdc-notice cdc-notice--warning" id="cbc-fields-feed-problem" role="status"
            style="<?php echo '' !== $cbc_feed_problem ? 'display:flex;' : 'display:none;'; ?>">
            <span class="cdc-notice__icon dashicons dashicons-warning"></span>
            <p><?php echo '' !== $cbc_feed_problem
				? esc_html( $cbc_feed_problem )
				: esc_html__( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' ); ?></p>
            <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm cdc-notice__action" data-cbc-feed-refresh>
                <span class="dashicons dashicons-update"></span>
                Osvježi polja
            </button>
        </div>

        <div class="cdc-tab-head">
            <span class="dashicons dashicons-tag cdc-tab-head__icon" aria-hidden="true"></span>
            <div>
                <h2>Mapiranje polja</h2>
                <p>Povežite polja iz <?php echo esc_html( $cbc_label ); ?> kataloga s poljima u vašem WooCommerce
                    webshopu. Obavezno mapirajte Naziv, Cijenu, EAN / GTIN i Zalihu (označeno *). Šifra (SKU) se postavlja automatski.</p>
            </div>
        </div>

        <div class="cdc-fields__tools">
            <div class="cdc-search">
                <input type="search" id="cbc-field-search" placeholder="Pretraži polja...">
                <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path
                            d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                            stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                </button>
            </div>
            <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" id="cbc-field-refresh"
                <?php echo $cbc_is_msan ? ' data-cbc-msan-sample="1"' : ''; ?>>
                <span class="dashicons dashicons-update"></span>
                <?php echo $cbc_is_msan && empty( $cbc_fields )
					? 'Učitaj uzorak proizvoda'
					: 'Osvježi polja'; ?>
            </button>
        </div>

        <div class="cdc-table">
            <table class="cdc-data-table cdc-field-table">
                <thead>
                    <tr>
                        <th class="cdc-data-table__checkbox"><input type="checkbox" id="cbc-field-check-all"
                                <?php echo $cbc_total > 0 && $cbc_selected === $cbc_total ? ' checked' : ''; ?>></th>
                        <th class="cdc-field-table__source">Polje dobavljača</th>
                        <th class="cdc-field-table__values">Primjer vrijednosti</th>
                        <th class="cdc-field-table__woo">WooCommerce polje</th>
                        <th class="cdc-field-table__maptype">Tip mapiranja</th>
                    </tr>
                </thead>
                <tbody id="cbc-field-rows">
                    <?php if ( empty( $cbc_fields ) ) : ?>
                    <tr class="cdc-fields__empty-row">
                        <td colspan="5">
                            <?php if ( $cbc_is_msan ) : ?>
                            MSAN katalog proizvoda se ne preuzima pri Testiraj vezu na Povezivanju.
                            <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" id="cbc-field-load-sample"
                                data-cbc-msan-sample="1">
                                Učitaj uzorak proizvoda
                            </button>
                            <span class="cdc-fields__empty-hint">Učitaj uzorak proizvoda.</span>
                            <?php else : ?>
                            Nema uzorka polja za mapiranje. Koristite Osvježi polja.
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php else : ?>
                    <?php
						foreach ( $cbc_fields as $cbc_field ) :
							$cbc_key = (string) ( $cbc_field['key'] ?? '' );

							if ( '' === $cbc_key ) {
								continue;
							}

							$cbc_sel     = is_array( $cbc_field_map[ $cbc_key ] ?? null ) ? $cbc_field_map[ $cbc_key ] : array();
							$cbc_over    = is_array( $cbc_field_overrides[ $cbc_key ] ?? null ) ? $cbc_field_overrides[ $cbc_key ] : null;
							$cbc_on      = null !== $cbc_over ? ! empty( $cbc_over['enabled'] ) : ( $cbc_has_map && ! empty( $cbc_sel['enabled'] ) );
							$cbc_woo     = null !== $cbc_over
								? sanitize_key( (string) ( $cbc_over['woo'] ?? '' ) )
								: ( $cbc_has_map ? sanitize_key( (string) ( $cbc_sel['woo'] ?? '' ) ) : '' );
							$cbc_type    = $cbc_has_map ? sanitize_key( (string) ( $cbc_sel['type'] ?? 'text' ) ) : 'text';
							$cbc_type    = in_array( $cbc_type, array( 'text', 'variation' ), true ) ? $cbc_type : 'text';
							$cbc_name    = (string) ( $cbc_field['label'] ?? $cbc_key );
							$cbc_value   = (string) ( $cbc_field['sample'] ?? '' );
							$cbc_group   = $cbc_field_group( $cbc_key );
							$cbc_woo_lbl = $cbc_wc_names[ $cbc_woo ] ?? $cbc_wc_names[''];
							$cbc_mapped  = '' !== $cbc_woo;
							$cbc_type_locked = '' === $cbc_woo || isset( $cbc_product_slugs[ $cbc_woo ] );

							if ( $cbc_type_locked ) {
								$cbc_type = 'text';
							}
							?>
                    <tr data-field-key="<?php echo esc_attr( $cbc_key ); ?>"
                        data-group="<?php echo esc_attr( $cbc_group ); ?>"
                        data-type="<?php echo esc_attr( $cbc_type ); ?>"
                        data-mapped="<?php echo $cbc_mapped ? '1' : '0'; ?>"
                        class="<?php echo $cbc_on ? 'is-selected' : ''; ?>">
                        <td class="cdc-data-table__checkbox">
                            <input type="checkbox" name="cbc_field[<?php echo esc_attr( $cbc_key ); ?>][enabled]"
                                value="1" <?php checked( $cbc_on ); ?>>
                        </td>
                        <td class="cdc-field-table__source">
                            <span class="cdc-field-table__source-name"><?php echo esc_html( $cbc_key ); ?></span>
                            <input type="hidden" name="cbc_field[<?php echo esc_attr( $cbc_key ); ?>][label]"
                                value="<?php echo esc_attr( $cbc_name ); ?>">
                        </td>
                        <td class="cdc-field-table__values" data-cbc-sample="<?php echo esc_attr( $cbc_value ); ?>">
                            <?php echo '' !== $cbc_value ? esc_html( $cbc_value ) : '—'; ?>
                        </td>
                        <td class="cdc-field-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_field[<?php echo esc_attr( $cbc_key ); ?>][woo]"
                                    value="<?php echo esc_attr( $cbc_woo ); ?>">
                                <button type="button"
                                    class="cdc-dropdown__trigger<?php echo '' === $cbc_woo ? ' is-empty' : ''; ?>"
                                    aria-haspopup="listbox" aria-expanded="false">
                                    <span
                                        class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_woo_lbl ); ?></span>
                                    <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option<?php echo '' === $cbc_woo ? ' is-selected' : ''; ?>"
                                        role="option" data-value=""
                                        aria-selected="<?php echo '' === $cbc_woo ? 'true' : 'false'; ?>">
                                        — Nije mapirano —
                                    </li>
                                    <?php
									$cbc_woo_group = '';

									foreach ( $cbc_wc_fields as $cbc_wc_field ) :
										$cbc_slug       = (string) $cbc_wc_field['slug'];
										$cbc_hit        = $cbc_woo === $cbc_slug;
										$cbc_item_group = sanitize_key( (string) ( $cbc_wc_field['group'] ?? 'other' ) );

										if ( $cbc_item_group !== $cbc_woo_group ) {
											$cbc_woo_group = $cbc_item_group;
											$cbc_hdr       = 'product' === $cbc_woo_group
												? 'Polja proizvoda'
												: ( 'attribute' === $cbc_woo_group ? 'Atributi' : 'Ostala polja' );
											?>
                                    <li class="cdc-dropdown__option is-header" role="presentation">
                                        <?php echo esc_html( $cbc_hdr ); ?></li>
                                    <?php
										}
										?>
                                    <li class="cdc-dropdown__option<?php echo $cbc_hit ? ' is-selected' : ''; ?>"
                                        role="option" data-value="<?php echo esc_attr( $cbc_slug ); ?>"
                                        data-group="<?php echo esc_attr( $cbc_item_group ); ?>"
                                        aria-selected="<?php echo $cbc_hit ? 'true' : 'false'; ?>">
                                        <?php echo esc_html( $cbc_wc_names[ $cbc_slug ] ?? (string) $cbc_wc_field['name'] ); ?>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-field-table__maptype">
                            <div class="cdc-dropdown<?php echo $cbc_type_locked ? ' is-disabled' : ''; ?>">
                                <input type="hidden" name="cbc_field[<?php echo esc_attr( $cbc_key ); ?>][type]"
                                    value="<?php echo esc_attr( $cbc_type ); ?>">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false" <?php disabled( $cbc_type_locked ); ?>>
                                    <span
                                        class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_type_label( $cbc_type ) ); ?></span>
                                    <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option<?php echo 'text' === $cbc_type ? ' is-selected' : ''; ?>"
                                        role="option" data-value="text"
                                        aria-selected="<?php echo 'text' === $cbc_type ? 'true' : 'false'; ?>">
                                        Tekst polje
                                    </li>
                                    <li class="cdc-dropdown__option<?php echo 'variation' === $cbc_type ? ' is-selected' : ''; ?>"
                                        role="option" data-value="variation"
                                        aria-selected="<?php echo 'variation' === $cbc_type ? 'true' : 'false'; ?>">
                                        Polje za varijacije
                                    </li>
                                </ul>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="cdc-fields__foot">
            <span class="cdc-fields__count" id="cbc-field-count">Odabrano <?php echo (int) $cbc_selected; ?> od
                <?php echo (int) $cbc_total; ?> polja</span>
        </div>
        <?php if ( $cbc_has_specs ) : ?>
        <p class="cdc-fields__spec">Tema ih prikazuje na stranici proizvoda. Nisu filteri i nisu varijacije.</p>
        <?php endif; ?>

        <?php include CBC_PATH . 'templates/partial-stock-card.php'; ?>

        <div class="cdc-fields__actions">
            <button type="submit" class="cdc-btn cdc-btn--primary" <?php disabled( empty( $cbc_fields ) ); ?>>
                Spremi mapiranje
            </button>
        </div>
    </div>

    <aside class="cdc-fields__aside">
        <div class="cdc-xml-viewer">
            <div class="cdc-xml-viewer__head">
                <div class="cdc-xml-viewer__tabs">
                    <button type="button" class="cdc-xml-viewer__tab is-active" data-xml-tab="xml">XML</button>
                    <button type="button" class="cdc-xml-viewer__tab" data-xml-tab="json">JSON</button>
                    <button type="button" class="cdc-xml-viewer__tab" data-xml-tab="example">Primjer proizvoda</button>
                </div>
                <button type="button" class="cdc-xml-viewer__copy" data-xml-copy title="Kopiraj u međuspremnik">
                    <span class="dashicons dashicons-clipboard"></span>
                    Kopiraj
                </button>
            </div>

            <div class="cdc-xml-viewer__body is-active" data-xml-panel="xml">
                <div class="cdc-xml-tree">
                    <?php if ( $cbc_xml_from_cache instanceof \SimpleXMLElement ) : ?>
                    <?php $cbc_render_xml_node( $cbc_xml_from_cache ); ?>
                    <?php elseif ( array() !== $cbc_sample ) : ?>
                    <details open>
                        <summary><span class="cdc-xml-tag">&lt;product&gt;</span></summary>
                        <?php foreach ( $cbc_sample as $cbc_xml_key => $cbc_xml_val ) : ?>
                        <details>
                            <summary><span
                                    class="cdc-xml-tag">&lt;<?php echo esc_html( (string) $cbc_xml_key ); ?>&gt;</span>
                            </summary>
                            <div class="cdc-xml-leaf"><span
                                    class="cdc-xml-value"><?php echo esc_html( (string) $cbc_xml_val ); ?></span></div>
                            <div class="cdc-xml-close"><span
                                    class="cdc-xml-tag">&lt;/<?php echo esc_html( (string) $cbc_xml_key ); ?>&gt;</span>
                            </div>
                        </details>
                        <?php endforeach; ?>
                        <div class="cdc-xml-close last-close"><span class="cdc-xml-tag">&lt;/product&gt;</span></div>
                    </details>
                    <?php else : ?>
                    <p class="cdc-xml-viewer__empty"><?php echo $cbc_is_msan
						? 'MSAN uzorak proizvoda se učitava s GetProductsList, ne iz kategorija.'
						: 'Nema uzorka XML-a. Testirajte vezu da biste učitali katalog.'; ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="cdc-xml-viewer__body" data-xml-panel="json">
                <pre
                    class="cdc-xml-json"><?php echo esc_html( (string) wp_json_encode( $cbc_sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); ?></pre>
            </div>

            <div class="cdc-xml-viewer__body" data-xml-panel="example">
                <div class="cdc-xml-example">
                    <p class="cdc-xml-example__intro">Mapirana polja iz uzorka proizvoda ovog dobavljača:</p>
                    <dl class="cdc-xml-example__list" id="cbc-field-example">
                        <?php
						$cbc_example_any = false;

						foreach ( $cbc_fields as $cbc_field ) {
							$cbc_key = (string) ( $cbc_field['key'] ?? '' );
							$cbc_sel = is_array( $cbc_field_map[ $cbc_key ] ?? null ) ? $cbc_field_map[ $cbc_key ] : array();

							if ( ! $cbc_has_map || empty( $cbc_sel['enabled'] ) || '' === sanitize_key( (string) ( $cbc_sel['woo'] ?? '' ) ) ) {
								continue;
							}

							$cbc_example_any = true;
							$cbc_ex_woo      = $cbc_wc_names[ sanitize_key( (string) $cbc_sel['woo'] ) ] ?? (string) $cbc_sel['woo'];
							$cbc_ex_val      = (string) ( $cbc_field['sample'] ?? '' );
							?>
                        <dt><?php echo esc_html( $cbc_key ); ?> → <?php echo esc_html( (string) $cbc_ex_woo ); ?>
                        </dt>
                        <dd><?php echo '' !== $cbc_ex_val ? esc_html( $cbc_ex_val ) : '—'; ?></dd>
                        <?php
						}

						if ( ! $cbc_example_any ) :
							?>
                        <dt class="is-empty"></dt>
                        <dd class="is-empty">Nema mapiranih polja.</dd>
                        <?php endif; ?>
                    </dl>
                </div>
            </div>
        </div>
    </aside>
</form>