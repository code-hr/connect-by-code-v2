<?php
/**
 * The field mapping of every source in one table (partials/field-map.php), the same in the wizard and
 * on the tab Mapiranje: Ključ izvora (with the source's name when there are more) | Primjer
 * vrijednosti | Uvezi kao, every key of every source ("Ne uvozi" when not mapped). Each row names its
 * source (data-fieldmap-of). Over the table: what is required (data-fieldmap-needs, field-map.js),
 * Svi ključevi / Mapirani / Nemapirani with their counts (a source only for the categories'
 * hierarchy or names, Field_Map::reference(), is in Napredne postavke only, its keys in the table
 * when its toggle there asks for them: data-fieldmap-reference-show), with more sources Svi izvori, a search over
 * key, source and field (they only hide rows: every row is still sent), and "Dodaj mapiranje": a row
 * of the source's template (data-fieldmap-more: source, key, choice, remove) that maps a key to one
 * more field. A saved further choice of a key is such a row. A mapped row whose field takes rules
 * (Record_Rules) has a gear (data-fieldmap-gear) that opens its settings in one dialog (data-fieldmap-dialog)
 * (partials/field-map-rules.php, one template per source; the row keeps them in data-fieldmap-records).
 * Under the table, the stock of the source whose key is "Količina" (data-fieldmap-stock): the mode,
 * what the sample holds of that key (data-fieldmap-values) and the rules Operator | Vrijednost
 * dobavljača | WooCommerce status | Radnja. "Napredne postavke" (closed; field-map.js opens it when
 * a link or an identifier is missing): per source a short summary (role · format · records) that
 * opens its link (partials/source-link.php: the source it is joined to, its identifier
 * data-fieldmap-join-select, a tree, why it is asked), and the way to the sources (the wizard's
 * panel, or the tab Povezivanje: $cbc_map_sources). Warnings only for what a saved mapping has that
 * the rules no longer take: a field of one value in more sources (data-fieldmap-dupes), and rules
 * that are more than a key (data-fieldmap-rules). A row shows the key's name (no "@") and sends its
 * path (data-fieldmap-path); a unit is part of its element's row. With the sample's example product
 * (data-fieldmap-examples) every row shows the same product. The wizard gets it from
 * cbc_wizard_poll (Field_Map::html()).
 *
 * @var array[] $cbc_map      Field_Map::view() of each source.
 * @var array[] $cbc_examples    Probe::examples() product, or none.
 * @var string  $cbc_map_sources The tab Povezivanje of the supplier; '' in the wizard (its panel of sources).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Import\Stock;

defined( 'ABSPATH' ) || exit;

$cbc_map_groups = array();

// The menu "Uvozi kao": the registry's choices (Profile::targets()), one optgroup per group.
foreach ( Field_Map::choices() as $cbc_choice => $cbc_target ) {
	$cbc_map_groups[ $cbc_target['group'] ][ $cbc_choice ] = $cbc_target['label'];
}

// The shop's targets the licence does not include: in their group, disabled, with the reason.
$cbc_locked = Field_Map::locked();
foreach ( $cbc_locked as $cbc_choice => $cbc_target ) {
	$cbc_map_groups[ $cbc_target['group'] ][ $cbc_choice ] = $cbc_target['label'] . ' · ' . __( 'viši paket licence', 'connect-by-code' );
}

$cbc_dupes    = Field_Map::dupes( $cbc_map );
$cbc_examples    = $cbc_map ? (array) ( $cbc_examples ?? array() ) : array();
$cbc_map_sources = (string) ( $cbc_map_sources ?? '' );

// The wizard before its probe is done: nothing yet.
if ( ! $cbc_map ) {
	return;
}
?>
<?php if ( $cbc_examples ) : ?>
<script type="application/json" data-fieldmap-examples>
<?php
echo wp_json_encode(
	array(
		'pool' => $cbc_examples,
		'text' => array(
			'none' => __( 'Ovaj proizvod nema zapis u ovom izvoru.', 'connect-by-code' ),
			'pick' => __( 'Odaberi identifikator proizvoda da se prikaže zapis istog proizvoda.', 'connect-by-code' ),
			'clash' => __( 'Više zapisa ovog proizvoda daje različite vrijednosti označenih ključeva. Polje jedne vrijednosti iz takvog ključa uvoz ne upisuje (nijedna se ne bira nasumično); popisi se skupljaju.', 'connect-by-code' ),
			/* translators: %s: the values, separated by | */
			'conflict' => __( 'Proturječne vrijednosti: %s. Polje jedne vrijednosti uvoz ne upisuje.', 'connect-by-code' ),
		),
	),
	JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
);
?>
</script>
<?php endif; ?>
<div class="alert alert--warning" role="alert" data-fieldmap-dupes<?php echo '' === $cbc_dupes ? ' hidden' : ''; ?>>
	<span class="alert__icon" aria-hidden="true"></span>
	<p><?php echo esc_html( $cbc_dupes ); ?></p>
</div>
<?php

// One menu "Uvozi kao" for a row: a saved choice the shop or the licence does not take now first,
// then the groups; a pairs key only where it is taken whole (Field_Map::takes_pairs()), the sku only in the main source.
$cbc_select = static function ( array $src, array $key, string $label ) use ( $cbc_map_groups, $cbc_locked ): void {
	?>
	<select data-fieldmap-as aria-label="<?php echo esc_attr( $label ); ?>">
		<option value=""><?php echo esc_html__( 'Ne uvozi', 'connect-by-code' ); ?></option>
		<?php if ( '' !== $key['keep'] ) : ?>
		<option value="<?php echo esc_attr( $key['as'] ); ?>" selected><?php echo esc_html( $key['keep'] ); ?></option>
		<?php endif; ?>
		<?php
		foreach ( $cbc_map_groups as $cbc_group => $cbc_labels ) :
			$cbc_labels = array_filter( $cbc_labels, static fn( $c ) => ( 'sku' !== $c || $src['main'] ) && ( ! $key['pairs'] || Field_Map::takes_pairs( $c ) ), ARRAY_FILTER_USE_KEY );

			if ( ! $cbc_labels ) {
				continue;
			}
			?>
		<optgroup label="<?php echo esc_attr( $cbc_group ); ?>">
			<?php foreach ( $cbc_labels as $cbc_choice => $cbc_label ) : ?>
			<option value="<?php echo esc_attr( $cbc_choice ); ?>"<?php selected( $key['as'], $cbc_choice ); ?><?php echo isset( $cbc_locked[ $cbc_choice ] ) ? ' disabled data-fieldmap-locked' : ''; ?>><?php echo esc_html( $cbc_label ); ?></option>
			<?php endforeach; ?>
		</optgroup>
		<?php endforeach; ?>
	</select>
	<?php
};

// The gear of a row: its mapping's rules (field-map.js shows it for a field that takes them).
$cbc_gear = static function (): void {
	?>
	<button type="button" class="btn btn--ghost btn--icon btn--settings" aria-label="<?php echo esc_attr__( 'Postavke mapiranja', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Postavke mapiranja', 'connect-by-code' ); ?>" aria-haspopup="dialog" data-fieldmap-gear hidden></button>
	<?php
};

// A row's saved rules and value processing, for field-map.js.
$cbc_rules_attr = static fn( array $key ): string => ( empty( $key['rules'] ) ? '' : ' data-fieldmap-records="' . esc_attr( (string) wp_json_encode( $key['rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '"' )
	. ( empty( $key['value'] ) ? '' : ' data-fieldmap-value="' . esc_attr( (string) wp_json_encode( $key['value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '"' )
	. ( empty( $key['chain'] ) ? '' : ' data-fieldmap-chain="' . esc_attr( (string) wp_json_encode( $key['chain'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '"' );

// An example: a long one cut, whole in its tooltip.
$cbc_example = static function ( string $example ): void {
	if ( mb_strlen( $example ) > 30 ) {
		echo '<span class="fieldmap__value" tabindex="0" data-tooltip="' . esc_attr( $example ) . '"><span>' . esc_html( $example ) . '</span></span>';
	} else {
		echo '<span class="fieldmap__value"><span>' . esc_html( '' !== $example ? $example : '—' ) . '</span></span>';
	}
};

// What the source holds of one key: counts, the numbers' range, the values (by mode: a quantity's
// special values, a status's every value) with their records.
$cbc_values = static function ( array $v ): void {
	$cbc_n    = static fn( $x ) => number_format_i18n( (float) $x, floor( (float) $x ) === (float) $x ? 0 : 2 );
	$cbc_list = static function ( array $values, int $max ): string {
		$items = array();

		foreach ( array_slice( $values, 0, $max, true ) as $value => $count ) {
			$items[] = $value . ' (' . number_format_i18n( $count ) . ')';
		}

		/* translators: %d: how many more values */
		return implode( ', ', $items ) . ( count( $values ) > $max ? ' ' . sprintf( __( 'i još %d', 'connect-by-code' ), count( $values ) - $max ) : '' );
	};
	$cbc_texts = count( array_filter( array_keys( $v['special'] ), static fn( $x ) => null === Stock::number( (string) $x ) ) );
	?>
	<p class="fieldmap__meta">
		<?php
		/* translators: %s: number of records */
		echo esc_html( sprintf( _n( 'U izvoru: %s zapis', 'U izvoru: %s zapisa', $v['records'], 'connect-by-code' ), number_format_i18n( $v['records'] ) ) );
		if ( $v['numbers'] ) {
			/* translators: 1: records with a number, 2: lowest, 3: highest */
			echo ' · ' . esc_html( sprintf( __( 'brojeva %1$s, od %2$s do %3$s', 'connect-by-code' ), number_format_i18n( $v['numbers'] ), $cbc_n( $v['min'] ), $cbc_n( $v['max'] ) ) );
		}
		if ( $v['negative'] ) {
			/* translators: %s: records */
			echo ' · ' . esc_html( sprintf( __( 'negativnih %s', 'connect-by-code' ), number_format_i18n( $v['negative'] ) ) );
		}
		if ( $cbc_texts ) {
			/* translators: %s: distinct values */
			echo ' · ' . esc_html( sprintf( __( 'tekstualnih vrijednosti %s', 'connect-by-code' ), number_format_i18n( $cbc_texts ) ) );
		}
		if ( $v['empty'] || $v['missing'] ) {
			/* translators: 1: empty values, 2: records without the key */
			echo ' · ' . esc_html( sprintf( __( 'praznih %1$s, bez ključa %2$s', 'connect-by-code' ), number_format_i18n( $v['empty'] ), number_format_i18n( $v['missing'] ) ) );
		}
		?>
	</p>
	<p class="fieldmap__meta" data-fieldmap-stock-for="quantity">
		<?php echo esc_html( $v['special'] ? __( 'Vrijednosti koje nisu količina:', 'connect-by-code' ) . ' ' . $cbc_list( $v['special'], 12 ) : __( 'Sve vrijednosti su količine (0 ili više).', 'connect-by-code' ) ); ?>
	</p>
	<p class="fieldmap__meta" data-fieldmap-stock-for="status">
		<?php echo esc_html( $v['values'] ? __( 'Vrijednosti:', 'connect-by-code' ) . ' ' . $cbc_list( $v['values'], 20 ) : __( 'Previše različitih vrijednosti za popis (npr. naziv ili opis).', 'connect-by-code' ) ); ?>
		<?php if ( $v['more'] && $v['values'] ) : ?>
			<?php echo esc_html__( 'Prikazane su samo prve različite vrijednosti uzorka.', 'connect-by-code' ); ?>
		<?php endif; ?>
	</p>
	<?php
};

// One rule: operator, the supplier's value, WooCommerce's status, remove.
$cbc_rule = static function ( array $rule, bool $template = false ): void {
	?>
	<tr data-fieldmap-rule<?php echo $template ? ' data-fieldmap-template hidden' : ''; ?>>
		<td>
			<select data-fieldmap-rule-op aria-label="<?php echo esc_attr__( 'Operator', 'connect-by-code' ); ?>"<?php disabled( $template ); ?>>
				<?php foreach ( Stock::OPS as $cbc_op ) : ?>
				<option value="<?php echo esc_attr( $cbc_op ); ?>"<?php selected( $rule['op'], $cbc_op ); ?>><?php echo esc_html( $cbc_op ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
		<td><input type="text" value="<?php echo esc_attr( $rule['value'] ); ?>" placeholder="<?php echo esc_attr__( '(prazno)', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Vrijednost dobavljača', 'connect-by-code' ); ?>" data-fieldmap-rule-value<?php disabled( $template ); ?>></td>
		<td>
			<select data-fieldmap-rule-status aria-label="<?php echo esc_attr__( 'WooCommerce status', 'connect-by-code' ); ?>"<?php disabled( $template ); ?>>
				<option value=""><?php echo esc_html__( '— odaberi —', 'connect-by-code' ); ?></option>
				<?php foreach ( Stock::statuses() as $cbc_status => $cbc_label ) : ?>
				<option value="<?php echo esc_attr( $cbc_status ); ?>"<?php selected( $rule['status'], $cbc_status ); ?>><?php echo esc_html( $cbc_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
		<td>
			<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni pravilo', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni pravilo', 'connect-by-code' ); ?>" data-fieldmap-rule-remove></button>
		</td>
	</tr>
	<?php
};

$cbc_many  = count( $cbc_map ) > 1;
$cbc_label = array_column( $cbc_map, 'label', 'id' );
// The sources' further choices: each source's own key list (the row's key menu, its source menu with more sources).
$cbc_plains = array_map( static fn( $src ) => array_filter( $src['keys'], static fn( $k ) => ! $k['unit'] ), array_column( $cbc_map, null, 'id' ) );
$cbc_more_row = static function ( array $src, ?array $key ) use ( $cbc_plains, $cbc_map, $cbc_many, $cbc_select, $cbc_gear, $cbc_rules_attr, $cbc_example ): void {
	$new   = null === $key;
	$plain = $cbc_plains[ $src['id'] ];
	$key   = $key ?? array_merge( reset( $plain ) ?: array(), array( 'i' => '', 'as' => '', 'keep' => '', 'example' => '', 'pairs' => false, 'rules' => array() ) );
	?>
	<tr data-fieldmap-more="<?php echo esc_attr( (string) $key['i'] ); ?>" data-fieldmap-of="<?php echo esc_attr( $src['id'] ); ?>"<?php echo $new ? ' data-fieldmap-template hidden' : ''; ?><?php echo $cbc_rules_attr( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_rules_attr. ?>>
		<th>
			<div class="fieldmap__pickers">
				<?php if ( $cbc_many ) : ?>
				<select data-fieldmap-more-source aria-label="<?php echo esc_attr__( 'Izvor', 'connect-by-code' ); ?>"<?php echo $new ? ' disabled' : ''; ?>>
					<?php foreach ( $cbc_map as $cbc_other ) : ?>
					<option value="<?php echo esc_attr( $cbc_other['id'] ); ?>"<?php selected( $cbc_other['id'], $src['id'] ); ?>><?php echo esc_html( $cbc_other['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php endif; ?>
				<select data-fieldmap-more-key aria-label="<?php echo esc_attr__( 'Ključ izvora', 'connect-by-code' ); ?>"<?php echo $new ? ' disabled' : ''; ?>>
					<?php foreach ( $plain as $cbc_i => $cbc_k ) : ?>
					<option value="<?php echo (int) $cbc_i; ?>" data-fieldmap-path="<?php echo esc_attr( $cbc_k['label'] ); ?>" data-fieldmap-unit="<?php echo esc_attr( $cbc_k['with'] ); ?>" data-fieldmap-example="<?php echo esc_attr( $cbc_k['example'] ); ?>"<?php echo $cbc_k['pairs'] ? ' data-fieldmap-pairs' : ''; ?><?php selected( (string) $key['i'], (string) $cbc_i ); ?>><?php echo esc_html( $cbc_k['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		</th>
		<td class="fieldmap__example" data-fieldmap-more-example><?php $cbc_example( (string) $key['example'] ); ?></td>
		<td>
			<div class="fieldmap__choice">
				<?php $cbc_select( $src, $key, __( 'Uvezi kao', 'connect-by-code' ) ); ?>
				<?php $cbc_gear(); ?>
				<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni mapiranje', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni mapiranje', 'connect-by-code' ); ?>" data-fieldmap-more-remove></button>
			</div>
		</td>
	</tr>
	<?php
};
$cbc_saved_rules = array_filter( $cbc_map, static fn( $src ) => ! empty( $src['rules'] ) );
?>
<?php foreach ( $cbc_saved_rules as $cbc_src ) : ?>
<div class="alert alert--warning" role="alert" data-fieldmap-rules>
	<span class="alert__icon" aria-hidden="true"></span>
	<p><?php echo esc_html( ( $cbc_many ? $cbc_src['label'] . ': ' : '' ) . sprintf( Field_Map::parts()['rules'], implode( ', ', $cbc_src['rules'] ) ) ); ?></p>
</div>
<?php endforeach; ?>

<div class="fieldmap__bar">
	<div class="fieldmap__status" data-fieldmap-needs aria-live="polite">
		<span class="fieldmap__status-icon" aria-hidden="true"></span>
		<strong data-fieldmap-status-title></strong>
		<span class="fieldmap__meta" data-fieldmap-status-text></span>
		<span class="fieldmap__meta fieldmap__status-count" data-fieldmap-status-count></span>
	</div>
	<div class="fieldmap__tools">
		<div class="fieldmap__filters" role="group" aria-label="<?php echo esc_attr__( 'Prikaz ključeva', 'connect-by-code' ); ?>">
			<?php
			foreach ( array(
				'all'      => __( 'Svi', 'connect-by-code' ),
				'mapped'   => __( 'Mapirani', 'connect-by-code' ),
				'unmapped' => __( 'Nemapirani', 'connect-by-code' ),
			) as $cbc_filter => $cbc_filter_label ) :
				?>
			<button type="button" class="fieldmap__filter" data-fieldmap-filter="<?php echo esc_attr( $cbc_filter ); ?>" aria-pressed="<?php echo 'all' === $cbc_filter ? 'true' : 'false'; ?>"><?php echo esc_html( $cbc_filter_label ); ?> <span data-fieldmap-filter-count></span></button>
			<?php endforeach; ?>
		</div>
		<?php if ( $cbc_many ) : ?>
		<select class="fieldmap__from-filter" aria-label="<?php echo esc_attr__( 'Izvor', 'connect-by-code' ); ?>" data-fieldmap-filter-source>
			<option value=""><?php echo esc_html__( 'Svi izvori', 'connect-by-code' ); ?></option>
			<?php foreach ( $cbc_map as $cbc_src ) : ?>
			<option value="<?php echo esc_attr( $cbc_src['id'] ); ?>"<?php echo $cbc_src['reference'] ? ' data-fieldmap-reference' : ''; ?>><?php echo esc_html( $cbc_src['label'] ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php endif; ?>
		<div class="search">
			<input type="search" placeholder="<?php echo esc_attr__( 'Pretraži…', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Traži ključ, izvor ili polje', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Traži mapiranje', 'connect-by-code' ); ?>" data-fieldmap-search>
		</div>
		<button type="button" class="btn btn--ghost btn--plus" data-fieldmap-more-add data-tooltip="<?php echo esc_attr__( 'Isti ili drugi ključ u još jedno polje proizvoda', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Dodaj mapiranje', 'connect-by-code' ); ?></button>
	</div>
</div>

<table class="table fieldmap__table">
	<thead>
		<tr>
			<th><?php echo esc_html__( 'Ključ izvora', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Primjer vrijednosti', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Uvezi kao', 'connect-by-code' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php
		foreach ( $cbc_map as $cbc_src ) :
			foreach ( $cbc_src['keys'] as $cbc_i => $cbc_key ) :
				if ( '' !== $cbc_src['auto'] && $cbc_key['label'] === $cbc_src['auto'] ) {
					continue;
				}
				?>
		<tr data-fieldmap-key="<?php echo (int) $cbc_i; ?>" data-fieldmap-of="<?php echo esc_attr( $cbc_src['id'] ); ?>" data-fieldmap-path="<?php echo esc_attr( $cbc_key['label'] ); ?>"<?php echo '' !== $cbc_key['with'] ? ' data-fieldmap-unit="' . esc_attr( $cbc_key['with'] ) . '"' : ''; ?><?php echo $cbc_key['pairs'] ? ' data-fieldmap-pairs' : ''; ?><?php echo 'stock' === $cbc_key['as'] ? ' data-fieldmap-stock-kept' : ''; ?><?php echo $cbc_rules_attr( $cbc_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_rules_attr. ?>>
			<th>
				<span class="fieldmap__key"><?php echo esc_html( $cbc_key['name'] ); ?></span>
				<?php if ( $cbc_many ) : ?>
				<span class="fieldmap__from"><?php echo esc_html( $cbc_src['label'] ); ?></span>
				<?php endif; ?>
			</th>
			<td class="fieldmap__example"><?php $cbc_example( $cbc_key['example'] ); ?></td>
			<td>
				<div class="fieldmap__choice">
					<?php /* translators: %s: feed key */ ?>
					<?php $cbc_select( $cbc_src, $cbc_key, sprintf( __( 'Uvezi %s kao', 'connect-by-code' ), $cbc_key['name'] ) ); ?>
					<?php $cbc_gear(); ?>
				</div>
			</td>
		</tr>
				<?php
			endforeach;

			foreach ( $cbc_src['more'] as $cbc_key ) {
				$cbc_more_row( $cbc_src, $cbc_key );
			}
		endforeach;

		// Per source the template of a new row (field-map.js clones it).
		foreach ( $cbc_map as $cbc_src ) {
			$cbc_more_row( $cbc_src, null );
		}
		?>
		<tr class="fieldmap__empty" data-fieldmap-empty hidden>
			<td colspan="3" data-fieldmap-empty-text></td>
		</tr>
	</tbody>
</table>

<dialog class="confirm fieldmap__dialog" aria-labelledby="cbc-fieldmap-dialog-title" data-fieldmap-dialog>
	<div class="confirm__box">
		<button type="button" class="confirm__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>" data-fieldmap-dialog-cancel></button>
		<h2 id="cbc-fieldmap-dialog-title"><?php echo esc_html__( 'Postavke mapiranja', 'connect-by-code' ); ?></h2>
		<p class="fieldmap__meta fieldmap__dialog-what" data-fieldmap-dialog-what></p>
		<div class="fieldmap__dialog-sample" data-fieldmap-dialog-sample>
			<h5><?php echo esc_html__( 'Primjer izvorne vrijednosti', 'connect-by-code' ); ?></h5>
			<div class="fieldmap__dialog-example" data-fieldmap-dialog-example></div>
		</div>
		<?php require __DIR__ . '/field-map-value.php'; ?>
		<details class="fieldmap__dialog-more" data-chain-box hidden>
			<summary>
				<strong><?php echo esc_html__( 'Zamjenske vrijednosti', 'connect-by-code' ); ?></strong>
				<span class="fieldmap__meta"><?php echo esc_html__( 'Kad ovaj ključ nema valjanu vrijednost.', 'connect-by-code' ); ?></span>
			</summary>
			<p class="fieldmap__meta"><?php echo esc_html__( 'Vrijednosti se provjeravaju redom i koristi se prva valjana (nula je valjana). Prazna ili neispravna vrijednost nikad ne zamjenjuje postojeću.', 'connect-by-code' ); ?></p>
			<ol class="fieldmap__chain" data-chain-list></ol>
			<p class="fieldmap__add">
				<button type="button" class="btn btn--ghost btn--plus" data-chain-add><?php echo esc_html__( 'Dodaj zamjensku vrijednost', 'connect-by-code' ); ?></button>
				<button type="button" class="btn btn--ghost" data-chain-preview><?php echo esc_html__( 'Pregledaj rezultat', 'connect-by-code' ); ?></button>
			</p>
			<div data-chain-result></div>
		</details>
		<h5><?php echo esc_html__( 'Način obrade', 'connect-by-code' ); ?></h5>
		<div class="fieldmap__dialog-mode" data-fieldmap-dialog-mode>
			<strong data-fieldmap-dialog-title></strong>
			<ul data-fieldmap-dialog-lines></ul>
		</div>
		<details class="fieldmap__dialog-more" data-fieldmap-dialog-more>
			<summary>
				<strong><?php echo esc_html__( 'Napredna obrada zapisa', 'connect-by-code' ); ?></strong>
				<span class="fieldmap__meta"><?php echo esc_html__( 'Za izvore s više zapisa po proizvodu.', 'connect-by-code' ); ?></span>
			</summary>
			<p class="fieldmap__meta"><?php echo esc_html__( 'Pravila biraju koje zapise proizvoda koristi samo ovo mapiranje. Ostala mapiranja, identifikator i povezivanje izvora i dalje čitaju sve zapise.', 'connect-by-code' ); ?></p>
			<div data-fieldmap-dialog-slot></div>
		</details>
		<div class="confirm__actions">
			<button type="button" class="btn btn--ghost" data-fieldmap-dialog-cancel><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary" data-fieldmap-dialog-apply><?php echo esc_html__( 'Primijeni postavke', 'connect-by-code' ); ?></button>
		</div>
	</div>
</dialog>
<?php
// Per source the template of a mapping's rules (field-map.js clones it into the dialog).
foreach ( $cbc_map as $cbc_src ) {
	$cbc_rule_keys = array_column( array_filter( $cbc_plains[ $cbc_src['id'] ], static fn( $k ) => ! $k['pairs'] ), 'name', 'label' );
	$cbc_rule_of   = $cbc_src['id'];
	include __DIR__ . '/field-map-rules.php';
}
?>

<?php
foreach ( $cbc_map as $cbc_src ) :
	$cbc_stock = $cbc_src['stock'];
	?>
<div class="fieldmap__stock" data-fieldmap-stock data-fieldmap-of="<?php echo esc_attr( $cbc_src['id'] ); ?>" hidden>
	<div class="fieldmap__stock-head">
		<span class="fieldmap__stock-icon" aria-hidden="true"></span>
		<h4><?php echo esc_html__( 'Zalihe proizvoda', 'connect-by-code' ); ?></h4>
		<?php /* translators: %s: source name */ ?>
		<span class="fieldmap__meta"><?php echo esc_html( sprintf( __( 'Izvor: %s', 'connect-by-code' ), $cbc_src['label'] ) ); ?> · <span data-fieldmap-stock-key></span></span>
	</div>
	<div class="fieldmap__stats" data-fieldmap-stock-stats hidden>
		<?php
		foreach ( array(
			'records'     => __( 'Ukupno zapisa', 'connect-by-code' ),
			'instock'     => __( 'Na zalihi', 'connect-by-code' ),
			'outofstock'  => __( 'Nema na zalihi', 'connect-by-code' ),
			'onbackorder' => __( 'Na narudžbu', 'connect-by-code' ),
			'unknown'     => __( 'Nepoznato', 'connect-by-code' ),
		) as $cbc_stat => $cbc_stat_label ) :
			?>
		<div class="fieldmap__stat fieldmap__stat--<?php echo esc_attr( $cbc_stat ); ?>" data-fieldmap-stat="<?php echo esc_attr( $cbc_stat ); ?>">
			<span><?php echo esc_html( $cbc_stat_label ); ?></span>
			<strong></strong>
		</div>
		<?php endforeach; ?>
		<p class="fieldmap__meta fieldmap__stats-note" data-fieldmap-stats-note
			data-exact="<?php echo esc_attr__( 'Statistika izvora prema trenutnim pravilima (analiza datoteke dobavljača), ne stanje trgovine. Nepoznato nije dostupno za kupnju.', 'connect-by-code' ); ?>"
			data-inexact="<?php echo esc_attr__( 'Statistika izvora (analiza datoteke dobavljača), ne stanje trgovine. Dostupnost po ovim pravilima ne može se točno prebrojati iz analize: osvježi uzorak ili provjeri nakon uvoza.', 'connect-by-code' ); ?>"></p>
	</div>
	<?php if ( '' !== $cbc_stock['old'] ) : ?>
	<div class="alert alert--warning" role="alert" data-fieldmap-stock-old>
		<span class="alert__icon" aria-hidden="true"></span>
		<?php /* translators: %s: the saved stock rule, as JSON */ ?>
		<p><?php echo esc_html( sprintf( __( 'Zaliha je spremljena u starijem obliku (%s), čije značenje vrijednosti treba potvrditi. Odaberi način i status za svaku vrijednost; spremanjem vrijedi ono što je ispod.', 'connect-by-code' ), $cbc_stock['old'] ) ); ?></p>
	</div>
	<?php endif; ?>
	<h5><?php echo esc_html__( 'Način upravljanja zalihama', 'connect-by-code' ); ?></h5>
	<div class="fieldmap__stock-mode">
		<select data-fieldmap-stock-mode aria-label="<?php echo esc_attr__( 'Način upravljanja zalihama', 'connect-by-code' ); ?>">
			<option value="quantity"<?php selected( $cbc_stock['mode'], 'quantity' ); ?>><?php echo esc_html__( 'Brojčana količina', 'connect-by-code' ); ?></option>
			<option value="status"<?php selected( $cbc_stock['mode'], 'status' ); ?>><?php echo esc_html__( 'Samo status zalihe', 'connect-by-code' ); ?></option>
		</select>
		<p class="fieldmap__meta" data-fieldmap-stock-for="quantity"><?php echo esc_html__( 'Količina 0 ili više upisuje se u trgovinu i WooCommerce prati zalihu. Pravila određuju posebne vrijednosti (npr. -1).', 'connect-by-code' ); ?></p>
		<p class="fieldmap__meta" data-fieldmap-stock-for="status"><?php echo esc_html__( 'Prikazuje dostupnost bez točne količine artikala. Status određuju samo pravila; vrijednost bez pravila nije dostupna za kupnju.', 'connect-by-code' ); ?></p>
	</div>
	<h5><?php echo esc_html__( 'Pravila dostupnosti', 'connect-by-code' ); ?></h5>
	<table class="table fieldmap__rules">
		<thead>
			<tr>
				<th><?php echo esc_html__( 'Operator', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Vrijednost dobavljača', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'WooCommerce status', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Radnja', 'connect-by-code' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $cbc_stock['rules'] as $cbc_r ) {
				$cbc_rule( $cbc_r );
			}
			$cbc_rule( array( 'op' => '=', 'value' => '', 'status' => '' ), true );
			?>
		</tbody>
	</table>
	<p class="fieldmap__add">
		<button type="button" class="btn btn--ghost btn--plus" data-fieldmap-rule-add><?php echo esc_html__( 'Dodaj pravilo', 'connect-by-code' ); ?></button>
	</p>
	<details class="fieldmap__detail">
		<summary><?php echo esc_html__( 'Detaljna analiza vrijednosti izvora', 'connect-by-code' ); ?></summary>
		<?php foreach ( $cbc_src['values'] as $cbc_vlabel => $cbc_v ) : ?>
		<div data-fieldmap-values="<?php echo esc_attr( $cbc_vlabel ); ?>" data-fieldmap-suggest="<?php echo esc_attr( (string) wp_json_encode( $cbc_v['suggest'] ) ); ?>" hidden>
			<?php $cbc_values( $cbc_v['summary'] ); ?>
		</div>
		<?php endforeach; ?>
		<p class="fieldmap__meta" data-fieldmap-values-none hidden><?php echo esc_html__( 'Uzorak nema vrijednosti ovog ključa.', 'connect-by-code' ); ?></p>
	</details>
</div>
<?php endforeach; ?>

<details class="fieldmap__advanced" data-fieldmap-advanced>
	<summary>
		<strong><?php echo esc_html__( 'Napredne postavke', 'connect-by-code' ); ?></strong>
		<span class="fieldmap__meta"><?php echo esc_html__( 'Izvori podataka i njihovo povezivanje', 'connect-by-code' ); ?></span>
		<?php /* translators: %s: number of sources */ ?>
		<span class="fieldmap__meta fieldmap__total"><?php echo esc_html( sprintf( _n( '%s izvor', '%s izvora', count( $cbc_map ), 'connect-by-code' ), number_format_i18n( count( $cbc_map ) ) ) ); ?></span>
	</summary>
	<?php foreach ( $cbc_map as $cbc_src ) : ?>
	<details class="fieldmap__source" data-fieldmap-source="<?php echo esc_attr( $cbc_src['id'] ); ?>" data-fieldmap-role="<?php echo esc_attr( (string) ( $cbc_src['role'] ?? '' ) ); ?>"<?php echo $cbc_src['main'] ? ' data-fieldmap-main' : ''; ?><?php echo $cbc_src['reference'] ? ' data-fieldmap-reference' : ''; ?>>
		<summary class="fieldmap__head">
			<h3><?php echo esc_html( $cbc_src['label'] ); ?></h3>
			<span class="fieldmap__meta">
				<?php
				$cbc_meta = array( $cbc_src['main'] ? __( 'Glavni izvor', 'connect-by-code' ) : __( 'Dodatni izvor', 'connect-by-code' ) );
				if ( '' !== $cbc_src['format'] ) {
					$cbc_meta[] = strtoupper( $cbc_src['format'] );
				}
				if ( $cbc_src['records'] ) {
					/* translators: %s: number of records */
					$cbc_meta[] = sprintf( _n( '%s zapis', '%s zapisa', $cbc_src['records'], 'connect-by-code' ), number_format_i18n( $cbc_src['records'] ) );
				}
				echo esc_html( implode( ' · ', $cbc_meta ) );
				?>
			</span>
		</summary>
		<div class="fieldmap__source-body">
			<p class="fieldmap__meta fieldmap__missing" data-fieldmap-example-state hidden></p>
			<?php if ( $cbc_src['reference'] ) : ?>
			<p class="fieldmap__meta"><?php echo esc_html__( 'Izvor služi za hijerarhiju i prikazne nazive kategorija, pa njegovi ključevi nisu u tablici mapiranja proizvoda.', 'connect-by-code' ); ?></p>
			<label class="toggle"><input type="checkbox" data-fieldmap-reference-show><span></span><?php echo esc_html__( 'Prikaži ključeve ovog izvora u tablici mapiranja', 'connect-by-code' ); ?></label>
			<?php endif; ?>
			<?php if ( $cbc_src['main'] ) : ?>
			<p class="fieldmap__meta"><?php echo esc_html__( 'Šifra glavnog izvora određuje proizvode; ostali izvori povezuju se s njim ili međusobno.', 'connect-by-code' ); ?></p>
			<?php elseif ( '' !== $cbc_src['auto'] ) : ?>
			<div class="fieldmap__auto">
				<span class="fieldmap__auto-icon" aria-hidden="true"></span>
				<strong><?php echo esc_html__( 'Automatski povezano', 'connect-by-code' ); ?></strong>
				<span class="fieldmap__meta"><?php echo esc_html__( 'Podaci se dohvaćaju za svaki proizvod po njegovoj šifri, pa se povezuju sami. Odgovor sa šifrom drugog proizvoda se odbija.', 'connect-by-code' ); ?></span>
			</div>
			<?php else : ?>
			<div class="fieldmap__join" data-fieldmap-join>
				<?php
				$cbc_link = Field_Map::link_view( $cbc_src, $cbc_map );

				include __DIR__ . '/source-link.php';
				?>
				<div class="alert alert--warning" role="alert" data-fieldmap-join-ask<?php echo null === $cbc_src['join'] && '' !== $cbc_src['note'] ? '' : ' hidden'; ?>>
					<span class="alert__icon" aria-hidden="true"></span>
					<p data-fieldmap-join-note><?php echo esc_html( $cbc_src['note'] ); ?></p>
				</div>
			</div>
			<?php endif; ?>
		</div>
	</details>
	<?php endforeach; ?>
	<div class="fieldmap__actions">
		<?php if ( '' !== $cbc_map_sources ) : ?>
		<a class="btn btn--ghost btn--edit" href="<?php echo esc_url( $cbc_map_sources ); ?>"><?php echo esc_html__( 'Uredi izvore', 'connect-by-code' ); ?></a>
		<?php else : ?>
		<button type="button" class="btn btn--ghost btn--edit" data-wizard="sources"><?php echo esc_html__( 'Uredi izvore', 'connect-by-code' ); ?></button>
		<button type="button" class="btn btn--ghost btn--plus" data-wizard="add-source"><?php echo esc_html__( 'Dodaj izvor', 'connect-by-code' ); ?></button>
		<?php endif; ?>
	</div>
</details>
