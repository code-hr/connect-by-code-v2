<?php
/**
 * Filteri i pretraga iznad tablice dobavljača — dijele je Pregled i Dobavljači.
 *
 * @var list<array<string, mixed>> $cbc_rows Imports::rows().
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_filter_counts = array_count_values( array_map( static fn ( array $row ): string => $row['status']['key'], $cbc_rows ) );
$cbc_filters       = array(
	'all'       => array( 'Svi', count( $cbc_rows ) ),
	'connected' => array( 'Aktivni', $cbc_filter_counts['connected'] ?? 0 ),
	'inactive'  => array( 'Pauzirani', $cbc_filter_counts['inactive'] ?? 0 ),
	'error'     => array( 'Sa problemima', $cbc_filter_counts['error'] ?? 0 ),
);
?>
<div class="cdc-filter-bar">
    <div class="cdc-filters">
        <?php foreach ( $cbc_filters as $cbc_filter => $cbc_filter_view ) : ?>
        <button type="button" class="cdc-btn cdc-btn--ghost<?php echo 'all' === $cbc_filter ? ' active' : ''; ?>"
            data-filter="<?php echo esc_attr( $cbc_filter ); ?>" aria-pressed="<?php echo 'all' === $cbc_filter ? 'true' : 'false'; ?>">
            <span><?php echo esc_html( $cbc_filter_view[0] ); ?> <small>(<?php echo esc_html( number_format_i18n( $cbc_filter_view[1] ) ); ?>)</small></span>
        </button>
        <?php endforeach; ?>
    </div>
    <div class="cdc-search">
        <input type="search" placeholder="Pretraži dobavljače..." aria-label="Pretraži dobavljače">
        <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                <g id="SVGRepo_bgCarrier" stroke-width="0"></g>
                <g id="SVGRepo_tracerCarrier" stroke-linecap="round" stroke-linejoin="round"></g>
                <g id="SVGRepo_iconCarrier">
                    <path
                        d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                        stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                </g>
            </svg>
        </button>
    </div>
</div>
