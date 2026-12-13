<?php
/**
 * The sources of the field mapping (partials/field-map.php): per source a header (its name, role ·
 * format, records) and one table of three columns, Ključ u feedu | Primjer vrijednosti | Uvozi kao;
 * the mapped keys first, each with an example (a long one cut, whole in its tooltip). Nothing else
 * in a row. "Dodaj još jedno polje" adds a row at the end of the table that maps any key
 * (data-fieldmap-more: its key, example, choice and a remove button) to one more field; a saved
 * further choice of a key is such a row. Every source but the main one has its link
 * (partials/source-link.php): the source it is joined to (the main sku, or another source's key),
 * its identifier (data-fieldmap-join-select) and the result, with why it is asked for when the
 * samples do not say (Probe::join_text(), link_text()). Over 15 keys a search filters the table. Warnings only for what a saved
 * mapping has that the rules no longer take: a field of one value in more sources (data-fieldmap-dupes,
 * kept up to date by field-map.js), and rules that are more than a key (data-fieldmap-rules). A row
 * shows the key's name (no "@") and sends its path (data-fieldmap-path); a unit is not a row of its
 * own but part of its element's. The wizard gets it from cbc_wizard_poll (Field_Map::html()).
 * Under the table of the source whose key is "Količina", its stock (data-fieldmap-stock): the mode
 * (Brojčana količina / Samo status zalihe), what the sample holds of the chosen key
 * (data-fieldmap-values, one block per key, with the rules a status starts with) and the rules
 * table Operator | Vrijednost dobavljača | WooCommerce status | Radnja ("Dodaj vrijednost").
 * A mapped row whose field takes rules (Record_Rules) has a gear (data-fieldmap-gear) that opens its
 * rules under the row (partials/field-map-rules.php, one template per source; the row keeps what it
 * has in data-fieldmap-records); a row with rules shows the gear as active.
 * With the sample's example product (data-fieldmap-examples) every table shows the same product;
 * field-map.js fills the examples from it (a key the product lacks "—"; another source by its chosen
 * identifier, or why it has none).
 *
 * @var array[] $cbc_map      Field_Map::view() of each source.
 * @var array[] $cbc_examples Probe::examples() product, or none.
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
$cbc_examples = $cbc_map ? (array) ( $cbc_examples ?? array() ) : array();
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
// then the groups; a pairs field is only an attribute, the sku only in the main source.
$cbc_select = static function ( array $src, array $key, string $label ) use ( $cbc_map_groups, $cbc_locked ): void {
	?>
	<select data-fieldmap-as aria-label="<?php echo esc_attr( $label ); ?>">
		<option value=""><?php echo esc_html__( 'Ne uvozi', 'connect-by-code' ); ?></option>
		<?php if ( '' !== $key['keep'] ) : ?>
		<option value="<?php echo esc_attr( $key['as'] ); ?>" selected><?php echo esc_html( $key['keep'] ); ?></option>
		<?php endif; ?>
		<?php
		foreach ( $cbc_map_groups as $cbc_group => $cbc_labels ) :
			$cbc_labels = array_filter( $cbc_labels, static fn( $c ) => ( 'sku' !== $c || $src['main'] ) && ( ! $key['pairs'] || 'attribute' === $c ), ARRAY_FILTER_USE_KEY );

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
	<button type="button" class="btn btn--ghost btn--icon btn--settings" aria-label="<?php echo esc_attr__( 'Pravila obrade', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Pravila obrade', 'connect-by-code' ); ?>" aria-expanded="false" data-fieldmap-gear hidden></button>
	<?php
};

// A row's saved rules, for field-map.js.
$cbc_rules_attr = static fn( array $key ): string => empty( $key['rules'] ) ? '' : ' data-fieldmap-records="' . esc_attr( (string) wp_json_encode( $key['rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '"';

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

foreach ( $cbc_map as $cbc_src ) :
	// Mapped keys first; each keeps its index, which is what the form sends.
	$cbc_order = array_keys( $cbc_src['keys'] );
	usort( $cbc_order, static fn( $a, $b ) => array( '' === $cbc_src['keys'][ $a ]['as'], $a ) <=> array( '' === $cbc_src['keys'][ $b ]['as'], $b ) );
	$cbc_plain = array_filter( $cbc_src['keys'], static fn( $k ) => ! $k['unit'] );
	?>
<section class="fieldmap__source" data-fieldmap-source="<?php echo esc_attr( $cbc_src['id'] ); ?>"<?php echo $cbc_src['main'] ? ' data-fieldmap-main' : ''; ?>>
	<header class="fieldmap__head">
		<div>
			<h3><?php echo esc_html( $cbc_src['label'] ); ?></h3>
			<p class="fieldmap__meta"><?php echo esc_html( ( $cbc_src['main'] ? __( 'Glavni izvor', 'connect-by-code' ) : __( 'Dodatni izvor', 'connect-by-code' ) ) . ( '' !== $cbc_src['format'] ? ' · ' . strtoupper( $cbc_src['format'] ) : '' ) ); ?></p>
		</div>
		<?php if ( $cbc_src['records'] ) : ?>
		<span class="fieldmap__count">
			<?php
			/* translators: %s: number of records */
			echo esc_html( sprintf( _n( '%s zapis', '%s zapisa', $cbc_src['records'], 'connect-by-code' ), number_format_i18n( $cbc_src['records'] ) ) );
			?>
		</span>
		<?php endif; ?>
	</header>
	<p class="fieldmap__meta fieldmap__missing" data-fieldmap-example-state hidden></p>

	<?php if ( ! $cbc_src['main'] ) : ?>
	<div class="fieldmap__join" data-fieldmap-join>
		<?php
		$cbc_link = array(
			'own'     => array_map( static fn( $k ) => array( 'name' => $k['name'], 'path' => $k['label'] ), array_filter( $cbc_plain, static fn( $k ) => ! $k['pairs'] ) ),
			'key'     => $cbc_src['join'],
			'attr'    => 'data-fieldmap-join-select',
			'parents' => array(),
			'id'      => $cbc_src['id'],
			'source'  => $cbc_src['link']['source'],
			'to'      => $cbc_src['link']['to'],
			'tree'    => $cbc_src['tree'],
			'path'    => $cbc_src['path'],
			'pairs'   => $cbc_src['pairs'],
		);

		foreach ( $cbc_map as $cbc_other ) {
			if ( $cbc_other['id'] !== $cbc_src['id'] ) {
				$cbc_link['parents'][ $cbc_other['id'] ] = array(
					'label' => $cbc_other['label'],
					'keys'  => array_map( static fn( $k ) => array( 'name' => $k['name'], 'path' => $k['label'] ), array_filter( $cbc_other['keys'], static fn( $k ) => ! $k['unit'] && ! $k['pairs'] ) ),
				);
			}
		}

		include __DIR__ . '/source-link.php';
		?>
		<div class="alert alert--warning" role="alert" data-fieldmap-join-ask<?php echo null === $cbc_src['join'] && '' !== $cbc_src['note'] ? '' : ' hidden'; ?>>
			<span class="alert__icon" aria-hidden="true"></span>
			<p data-fieldmap-join-note><?php echo esc_html( $cbc_src['note'] ); ?></p>
		</div>
	</div>
	<?php endif; ?>

	<?php if ( $cbc_src['rules'] ) : ?>
	<div class="alert alert--warning" role="alert" data-fieldmap-rules>
		<span class="alert__icon" aria-hidden="true"></span>
		<p><?php echo esc_html( sprintf( Field_Map::parts()['rules'], implode( ', ', $cbc_src['rules'] ) ) ); ?></p>
	</div>
	<?php endif; ?>

	<?php if ( count( $cbc_src['keys'] ) > 15 ) : ?>
	<div class="search">
		<input type="search" placeholder="<?php echo esc_attr__( 'Traži ključ ili vrijednost…', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Traži ključ', 'connect-by-code' ); ?>" data-fieldmap-search>
	</div>
	<?php endif; ?>

	<table class="table fieldmap__table">
		<thead>
			<tr>
				<th><?php echo esc_html__( 'Ključ u feedu', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Primjer vrijednosti', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Uvozi kao', 'connect-by-code' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $cbc_order as $cbc_i ) :
				$cbc_key = $cbc_src['keys'][ $cbc_i ];
				?>
			<tr data-fieldmap-key="<?php echo (int) $cbc_i; ?>" data-fieldmap-path="<?php echo esc_attr( $cbc_key['label'] ); ?>"<?php echo '' !== $cbc_key['with'] ? ' data-fieldmap-unit="' . esc_attr( $cbc_key['with'] ) . '"' : ''; ?><?php echo $cbc_rules_attr( $cbc_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_rules_attr. ?>>
				<th><?php echo esc_html( $cbc_key['name'] ); ?></th>
				<td class="fieldmap__example"><?php $cbc_example( $cbc_key['example'] ); ?></td>
				<td>
					<div class="fieldmap__choice">
						<?php /* translators: %s: feed key */ ?>
						<?php $cbc_select( $cbc_src, $cbc_key, sprintf( __( 'Uvozi %s kao', 'connect-by-code' ), $cbc_key['name'] ) ); ?>
						<?php $cbc_gear(); ?>
					</div>
				</td>
			</tr>
			<?php endforeach; ?>
			<?php
			// A key's further choices, and the template of a new one (field-map.js clones it).
			foreach ( array_merge( $cbc_src['more'], array( null ) ) as $cbc_key ) :
				$cbc_new = null === $cbc_key;
				$cbc_key = $cbc_key ?? array_merge( reset( $cbc_plain ) ?: array(), array( 'i' => '', 'as' => '', 'keep' => '', 'example' => '', 'pairs' => false, 'rules' => array() ) );
				?>
			<tr data-fieldmap-more="<?php echo esc_attr( (string) $cbc_key['i'] ); ?>"<?php echo $cbc_new ? ' data-fieldmap-template hidden' : ''; ?><?php echo $cbc_rules_attr( $cbc_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_rules_attr. ?>>
				<th>
					<select data-fieldmap-more-key aria-label="<?php echo esc_attr__( 'Ključ u feedu', 'connect-by-code' ); ?>"<?php echo $cbc_new ? ' disabled' : ''; ?>>
						<?php foreach ( $cbc_plain as $cbc_i => $cbc_k ) : ?>
						<option value="<?php echo (int) $cbc_i; ?>" data-fieldmap-path="<?php echo esc_attr( $cbc_k['label'] ); ?>" data-fieldmap-unit="<?php echo esc_attr( $cbc_k['with'] ); ?>" data-fieldmap-example="<?php echo esc_attr( $cbc_k['example'] ); ?>"<?php selected( (string) $cbc_key['i'], (string) $cbc_i ); ?>><?php echo esc_html( $cbc_k['name'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</th>
				<td class="fieldmap__example" data-fieldmap-more-example><?php $cbc_example( (string) $cbc_key['example'] ); ?></td>
				<td>
					<div class="fieldmap__choice">
						<?php $cbc_select( $cbc_src, $cbc_key, __( 'Uvozi kao', 'connect-by-code' ) ); ?>
						<?php $cbc_gear(); ?>
						<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni polje', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni polje', 'connect-by-code' ); ?>" data-fieldmap-more-remove></button>
					</div>
				</td>
			</tr>
			<?php endforeach; ?>
			<?php
			// The rules of a mapping, opened under its row (field-map.js clones it).
			$cbc_rule_keys = array_column( array_filter( $cbc_plain, static fn( $k ) => ! $k['pairs'] ), 'name', 'label' );
			include __DIR__ . '/field-map-rules.php';
			?>
		</tbody>
	</table>
	<p class="fieldmap__add">
		<button type="button" class="btn btn--ghost btn--plus" data-fieldmap-more-add><?php echo esc_html__( 'Dodaj još jedno polje', 'connect-by-code' ); ?></button>
	</p>

	<?php $cbc_stock = $cbc_src['stock']; ?>
	<div class="fieldmap__stock" data-fieldmap-stock hidden>
		<h4><?php echo esc_html__( 'Zaliha', 'connect-by-code' ); ?></h4>
		<label class="fieldmap__pick">
			<span><?php echo esc_html__( 'Način uvoza', 'connect-by-code' ); ?></span>
			<select data-fieldmap-stock-mode>
				<option value="quantity"<?php selected( $cbc_stock['mode'], 'quantity' ); ?>><?php echo esc_html__( 'Brojčana količina', 'connect-by-code' ); ?></option>
				<option value="status"<?php selected( $cbc_stock['mode'], 'status' ); ?>><?php echo esc_html__( 'Samo status zalihe', 'connect-by-code' ); ?></option>
			</select>
			<span class="hint" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Brojčana količina: broj 0 ili više upisuje se kao količina i WooCommerce prati zalihu; pravila određuju posebne vrijednosti (npr. -1). Samo status zalihe: WooCommerce ne prati količinu, a status određuju samo pravila. Vrijednost bez pravila nije dostupna za kupnju.', 'connect-by-code' ); ?>"></span>
		</label>
		<?php if ( '' !== $cbc_stock['old'] ) : ?>
		<div class="alert alert--warning" role="alert" data-fieldmap-stock-old>
			<span class="alert__icon" aria-hidden="true"></span>
			<?php /* translators: %s: the saved stock rule, as JSON */ ?>
			<p><?php echo esc_html( sprintf( __( 'Zaliha je spremljena u starijem obliku (%s), čije značenje vrijednosti treba potvrditi. Odaberi način i status za svaku vrijednost; spremanjem vrijedi ono što je ispod.', 'connect-by-code' ), $cbc_stock['old'] ) ); ?></p>
		</div>
		<?php endif; ?>
		<?php foreach ( $cbc_src['values'] as $cbc_label => $cbc_v ) : ?>
		<div data-fieldmap-values="<?php echo esc_attr( $cbc_label ); ?>" data-fieldmap-suggest="<?php echo esc_attr( (string) wp_json_encode( $cbc_v['suggest'] ) ); ?>" hidden>
			<?php $cbc_values( $cbc_v['summary'] ); ?>
		</div>
		<?php endforeach; ?>
		<p class="fieldmap__meta" data-fieldmap-values-none hidden><?php echo esc_html__( 'Uzorak nema vrijednosti ovog ključa.', 'connect-by-code' ); ?></p>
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
			<button type="button" class="btn btn--ghost btn--plus" data-fieldmap-rule-add><?php echo esc_html__( 'Dodaj vrijednost', 'connect-by-code' ); ?></button>
		</p>
	</div>
</section>
<?php endforeach; ?>
