<?php
/**
 * The sources of the field mapping (partials/field-map.php): per source one table of its keys, the
 * mapped ones first, each with an example and "Uvozi kao"; the settings a choice needs (category
 * separator, values that mean "in stock", VAT of the recommended price) under it. Another source
 * than the main one says by which key it is joined, or asks for it and says why (Probe::join_text()). Over 15 keys a search filters
 * the table. A saved mapping (supplier page) warns when a mapped key is emptied: products keep the
 * old value. A row shows the key's name (no "@") and sends its path (data-fieldmap-path); a unit
 * is not a row of its own but part of its element's. The wizard gets it from cbc_wizard_poll
 * (Field_Map::html()).
 *
 * @var array[] $cbc_map Field_Map::view() of each source.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;

defined( 'ABSPATH' ) || exit;

$cbc_map_groups = array();

// The menu "Uvozi kao": the registry's choices (Profile::targets()), one optgroup per group.
foreach ( Field_Map::choices() as $cbc_choice => $cbc_target ) {
	$cbc_map_groups[ $cbc_target['group'] ][ $cbc_choice ] = $cbc_target['label'];
}

foreach ( $cbc_map as $cbc_src ) :
	// Mapped keys first; each keeps its index, which is what the form sends.
	$cbc_order = array_keys( $cbc_src['keys'] );
	usort( $cbc_order, static fn( $a, $b ) => array( '' === $cbc_src['keys'][ $a ]['as'], $a ) <=> array( '' === $cbc_src['keys'][ $b ]['as'], $b ) );
	$cbc_join = $cbc_src['join'];
	?>
<section class="fieldmap__source" data-fieldmap-source="<?php echo esc_attr( $cbc_src['id'] ); ?>"<?php echo $cbc_src['main'] ? ' data-fieldmap-main' : ''; ?>>
	<h3>
		<?php echo esc_html( ( '' !== $cbc_src['name'] ? $cbc_src['name'] : __( 'Izvor', 'connect-by-code' ) . ' ' . $cbc_src['id'] . ' · ' . $cbc_src['label'] ) . ( $cbc_src['main'] && count( $cbc_map ) > 1 ? ' · ' . __( 'glavni', 'connect-by-code' ) : '' ) ); ?>
		<?php if ( '' !== $cbc_src['format'] ) : ?>
		<span class="fieldmap__tag"><?php echo esc_html( strtoupper( $cbc_src['format'] ) ); ?></span>
		<?php endif; ?>
		<?php if ( $cbc_src['records'] ) : ?>
		<span class="fieldmap__count">
			<?php
			/* translators: %s: number of records */
			$cbc_count = sprintf( _n( '%s zapis', '%s zapisa', $cbc_src['records'], 'connect-by-code' ), number_format_i18n( $cbc_src['records'] ) );
			/* translators: %s: number of records */
			echo esc_html( $cbc_src['cut'] ? sprintf( __( 'najmanje %s', 'connect-by-code' ), $cbc_count ) : $cbc_count );
			?>
		</span>
		<?php endif; ?>
	</h3>

	<?php if ( ! $cbc_src['main'] ) : ?>
	<div class="fieldmap__join" data-fieldmap-join>
		<p class="fieldmap__joined" data-fieldmap-joined<?php echo null === $cbc_join ? ' hidden' : ''; ?>>
			<?php echo esc_html__( 'Spojeno s glavnim izvorom preko ključa', 'connect-by-code' ); ?>
			<strong data-fieldmap-join-name><?php echo esc_html( 'keep' === $cbc_join ? sprintf( $cbc_src['from'], $cbc_src['keep'] ) : ( null === $cbc_join ? '' : $cbc_src['keys'][ $cbc_join ]['name'] ?? '' ) ); ?></strong>
			<span aria-hidden="true">·</span>
			<button type="button" class="btn btn--link" data-fieldmap-join-change><?php echo esc_html__( 'Promijeni', 'connect-by-code' ); ?></button>
		</p>
		<div class="alert alert--warning" role="alert" data-fieldmap-join-ask<?php echo null === $cbc_join ? '' : ' hidden'; ?>>
			<span class="alert__icon" aria-hidden="true"></span>
			<p data-fieldmap-join-note><?php echo esc_html( '' !== $cbc_src['note'] ? $cbc_src['note'] : __( 'Nisam pronašao ključ po kojem se ovaj izvor spaja s glavnim. Odaberi ključ koji je šifra proizvoda u ovom izvoru.', 'connect-by-code' ) ); ?></p>
		</div>
		<label class="fieldmap__pick" data-fieldmap-join-pick<?php echo null === $cbc_join ? '' : ' hidden'; ?>>
			<span><?php echo esc_html__( 'Odaberi ključ koji je šifra proizvoda u ovom izvoru', 'connect-by-code' ); ?></span>
			<select data-fieldmap-join-select>
				<option value=""><?php echo esc_html__( '— odaberi —', 'connect-by-code' ); ?></option>
				<?php if ( 'keep' === $cbc_join ) : ?>
				<option value="keep" selected><?php echo esc_html( sprintf( $cbc_src['from'], $cbc_src['keep'] ) ); ?></option>
				<?php endif; ?>
				<?php foreach ( $cbc_src['keys'] as $cbc_i => $cbc_key ) : ?>
					<?php if ( ! $cbc_key['pairs'] && ! $cbc_key['unit'] ) : ?>
				<option value="<?php echo (int) $cbc_i; ?>"<?php selected( $cbc_join, $cbc_i ); ?>><?php echo esc_html( $cbc_key['name'] ); ?></option>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
		</label>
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
				$cbc_as  = $cbc_key['as'];
				?>
			<tr data-fieldmap-key="<?php echo (int) $cbc_i; ?>" data-fieldmap-path="<?php echo esc_attr( $cbc_key['label'] ); ?>">
				<th><?php echo esc_html( $cbc_key['name'] ); ?></th>
				<td class="fieldmap__example"><?php echo esc_html( '' !== $cbc_key['example'] ? $cbc_key['example'] : '—' ); ?></td>
				<td>
					<select data-fieldmap-as aria-label="<?php echo esc_attr( sprintf( /* translators: %s: feed key */ __( 'Uvozi %s kao', 'connect-by-code' ), $cbc_key['name'] ) ); ?>">
						<option value=""><?php echo esc_html__( 'Ne uvozi', 'connect-by-code' ); ?></option>
						<?php if ( '' !== $cbc_key['keep'] ) : ?>
						<option value="<?php echo esc_attr( $cbc_as ); ?>" selected><?php echo esc_html( sprintf( $cbc_src['from'], $cbc_key['keep'] ) ); ?></option>
						<?php endif; ?>
						<?php
						foreach ( $cbc_map_groups as $cbc_group => $cbc_labels ) :
							// A pairs field is only an attribute; the sku only in the main source.
							$cbc_labels = array_filter( $cbc_labels, static fn( $c ) => ( 'sku' !== $c || $cbc_src['main'] ) && ( ! $cbc_key['pairs'] || 'attribute' === $c ), ARRAY_FILTER_USE_KEY );

							if ( ! $cbc_labels ) {
								continue;
							}
							?>
						<optgroup label="<?php echo esc_attr( $cbc_group ); ?>">
							<?php foreach ( $cbc_labels as $cbc_choice => $cbc_label ) : ?>
							<option value="<?php echo esc_attr( $cbc_choice ); ?>"<?php selected( $cbc_as, $cbc_choice ); ?>><?php echo esc_html( $cbc_label ); ?></option>
							<?php endforeach; ?>
						</optgroup>
						<?php endforeach; ?>
					</select>
					<div class="fieldmap__settings">
						<label data-fieldmap-setting="cat"<?php echo str_starts_with( $cbc_as, 'cat' ) ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Razine razdvaja znak', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_key['split'] ); ?>" placeholder="<?php echo esc_attr__( 'npr. > ili -', 'connect-by-code' ); ?>" data-fieldmap-split></label>
						<label data-fieldmap-setting="stock"<?php echo 'stock' === $cbc_as ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Na zalihi kad je', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_key['stock'] ); ?>" placeholder="<?php echo esc_attr__( 'prazno: broj komada', 'connect-by-code' ); ?>" data-fieldmap-stock></label>
						<?php if ( '' !== $cbc_key['levels'] ) : ?>
						<?php /* translators: %s: feed values and the quantities they stand for */ ?>
						<p data-fieldmap-setting="keep:stock"><?php echo esc_html( sprintf( __( 'Razine u količine: %s', 'connect-by-code' ), $cbc_key['levels'] ) ); ?></p>
						<?php endif; ?>
						<label data-fieldmap-setting="msrp"<?php echo in_array( $cbc_as, array( 'msrp', 'keep:msrp' ), true ) ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'PDV', 'connect-by-code' ); ?></span>
							<select data-fieldmap-vat>
								<option value="1"<?php selected( $cbc_src['vat'] ); ?>><?php echo esc_html__( 'cijena uključuje PDV', 'connect-by-code' ); ?></option>
								<option value="0"<?php selected( ! $cbc_src['vat'] ); ?>><?php echo esc_html__( 'cijena je bez PDV-a', 'connect-by-code' ); ?></option>
							</select>
						</label>
						<?php if ( $cbc_src['saved'] && '' !== $cbc_as ) : ?>
						<p class="fieldmap__dropped" data-fieldmap-dropped hidden><?php echo esc_html__( 'Postojeći proizvodi zadržavaju staru vrijednost; polje se više ne ažurira.', 'connect-by-code' ); ?></p>
						<?php endif; ?>
					</div>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</section>
<?php endforeach; ?>
