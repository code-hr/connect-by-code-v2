<?php
/**
 * The sources of the field mapping (partials/field-map.php): per source the rows of its role, one per
 * shop field with its feed fields (a template's own spec as "Prema predlošku"), examples of the
 * chosen field and its conversion, shown once a field is chosen. Required rows and the ones in use
 * come first, the other optional ones fold under "Dodatna polja"; below, the feed fields no row uses.
 * A saved mapping (supplier page) warns when a mapped row is emptied: products keep the old value.
 * The wizard gets it from cbc_wizard_poll (Field_Map::html()).
 *
 * @var array[] $cbc_map Field_Map::view() of each source.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;

defined( 'ABSPATH' ) || exit;

$cbc_map_labels = Field_Map::labels();

foreach ( $cbc_map as $cbc_src ) :
	?>
<section class="fieldmap__source" data-fieldmap-source="<?php echo esc_attr( $cbc_src['id'] ); ?>">
	<h3>
		<?php echo esc_html( __( 'Izvor', 'connect-by-code' ) . ' ' . $cbc_src['id'] . ( '' !== $cbc_src['label'] ? ' · ' . $cbc_src['label'] : '' ) ); ?>
		<?php if ( '' !== $cbc_src['format'] ) : ?>
		<span class="fieldmap__tag"><?php echo esc_html( strtoupper( $cbc_src['format'] ) ); ?></span>
		<?php endif; ?>
		<span class="fieldmap__count" data-fieldmap-records>
			<?php
			/* translators: %s: number of records */
			$cbc_count = sprintf( _n( '%s zapis', '%s zapisa', $cbc_src['records'], 'connect-by-code' ), number_format_i18n( $cbc_src['records'] ) );
			/* translators: %s: number of records */
			echo esc_html( $cbc_src['cut'] ? sprintf( __( 'najmanje %s', 'connect-by-code' ), $cbc_count ) : $cbc_count );
			?>
		</span>
	</h3>
	<?php
	foreach ( array( true, false ) as $cbc_open ) :
		$cbc_rows = array_filter( $cbc_src['rows'], static fn( $r ) => $r['open'] === $cbc_open );

		if ( ! $cbc_rows ) {
			continue;
		}
		?>
		<?php if ( ! $cbc_open ) : ?>
	<details class="fieldmap__more">
		<?php /* translators: %d: number of fields */ ?>
		<summary><?php echo esc_html( sprintf( __( 'Dodatna polja (%d)', 'connect-by-code' ), count( $cbc_rows ) ) ); ?></summary>
		<?php endif; ?>
	<table class="table fieldmap__table">
		<?php if ( $cbc_open ) : ?>
		<thead>
			<tr>
				<th><?php echo esc_html__( 'Polje u trgovini', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Polje u feedu', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Primjeri vrijednosti', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Pretvorba', 'connect-by-code' ); ?></th>
			</tr>
		</thead>
		<?php endif; ?>
		<tbody>
			<?php
			foreach ( $cbc_rows as $cbc_target => $cbc_row ) :
				$cbc_label  = $cbc_map_labels[ $cbc_target ];
				$cbc_picks  = '' !== $cbc_row['keep'] ? array( 'keep' ) : ( $cbc_row['paths'] ? $cbc_row['paths'] : array( '' ) );
				$cbc_first  = $cbc_picks[0];
				$cbc_sample = 'keep' === $cbc_first ? $cbc_row['examples'] : ( '' === $cbc_first ? array() : ( $cbc_src['fields'][ $cbc_first ]['examples'] ?? array() ) );
				?>
			<tr data-fieldmap-target="<?php echo esc_attr( $cbc_target ); ?>" data-fieldmap-uses="<?php echo esc_attr( '' !== $cbc_row['keep'] ? implode( ',', $cbc_row['uses'] ) : '' ); ?>">
				<th><?php echo esc_html( $cbc_label ); ?><?php echo $cbc_row['required'] ? ' <span title="' . esc_attr__( 'obavezno', 'connect-by-code' ) . '">*</span>' : ''; ?></th>
				<td>
					<div class="fieldmap__picks" data-fieldmap-picks>
						<?php foreach ( $cbc_picks as $cbc_i => $cbc_pick ) : ?>
						<select data-fieldmap-pick aria-label="<?php echo esc_attr( $cbc_label ); ?>">
							<option value="" data-examples=""><?php echo esc_html__( '— ne puni —', 'connect-by-code' ); ?></option>
							<?php if ( 0 === $cbc_i && '' !== $cbc_row['keep'] ) : ?>
							<option value="keep" data-examples="<?php echo esc_attr( implode( ' · ', $cbc_row['examples'] ) ); ?>" selected><?php echo esc_html( sprintf( $cbc_src['keep'], $cbc_row['keep'] ) ); ?></option>
							<?php endif; ?>
							<?php foreach ( $cbc_src['fields'] as $cbc_f => $cbc_field ) : ?>
							<option value="<?php echo (int) $cbc_f; ?>" data-examples="<?php echo esc_attr( implode( ' · ', $cbc_field['examples'] ) ); ?>"<?php selected( (string) $cbc_pick, (string) $cbc_f ); ?>><?php echo esc_html( $cbc_field['label'] . ' (' . $cbc_field['fill'] . ' %)' ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php endforeach; ?>
						<?php if ( in_array( $cbc_target, Field_Map::LISTS, true ) ) : ?>
						<button type="button" class="btn btn--ghost btn--plus" data-fieldmap-add><?php echo esc_html__( 'Dodaj polje', 'connect-by-code' ); ?></button>
						<?php endif; ?>
						<?php if ( $cbc_src['saved'] && '' !== $cbc_first ) : ?>
						<p class="fieldmap__dropped" data-fieldmap-dropped hidden><?php echo esc_html__( 'Postojeći proizvodi zadržavaju staru vrijednost; polje se više ne ažurira.', 'connect-by-code' ); ?></p>
						<?php endif; ?>
					</div>
				</td>
				<td class="fieldmap__examples" data-fieldmap-examples><?php echo esc_html( $cbc_sample ? implode( ' · ', $cbc_sample ) : '—' ); ?></td>
				<td>
					<?php if ( in_array( $cbc_target, array( 'category_path', 'stock', 'msrp' ), true ) ) : ?>
					<div class="fieldmap__convert" data-fieldmap-convert<?php echo '' === $cbc_first ? ' hidden' : ''; ?>>
						<?php if ( 'category_path' === $cbc_target ) : ?>
						<label><span><?php echo esc_html__( 'Razdvoji razine znakom', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_row['split'] ); ?>" placeholder="<?php echo esc_attr__( 'npr. > ili -', 'connect-by-code' ); ?>" data-fieldmap-split></label>
						<?php elseif ( 'stock' === $cbc_target ) : ?>
						<label><span><?php echo esc_html__( 'Na zalihi kad je', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_row['stock'] ); ?>" placeholder="<?php echo esc_attr__( 'prazno: broj komada', 'connect-by-code' ); ?>" data-fieldmap-stock></label>
							<?php if ( '' !== $cbc_row['levels'] ) : ?>
						<?php /* translators: %s: feed values and the quantities they stand for */ ?>
						<p><?php echo esc_html( sprintf( __( 'Razine u količine: %s', 'connect-by-code' ), $cbc_row['levels'] ) ); ?></p>
							<?php endif; ?>
						<?php else : ?>
						<select data-fieldmap-vat aria-label="<?php echo esc_attr__( 'PDV preporučene MPC', 'connect-by-code' ); ?>">
							<option value="1"<?php selected( $cbc_src['vat'] ); ?>><?php echo esc_html__( 'MPC uključuje PDV', 'connect-by-code' ); ?></option>
							<option value="0"<?php selected( ! $cbc_src['vat'] ); ?>><?php echo esc_html__( 'MPC je bez PDV-a', 'connect-by-code' ); ?></option>
						</select>
						<?php endif; ?>
					</div>
					<?php endif; ?>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
		<?php if ( ! $cbc_open ) : ?>
	</details>
		<?php endif; ?>
	<?php endforeach; ?>
	<?php if ( $cbc_src['fields'] ) : ?>
	<details class="fieldmap__unused" data-fieldmap-unused>
		<summary><?php echo esc_html__( 'Polja u feedu koja se ne koriste', 'connect-by-code' ); ?> (<span data-fieldmap-unused-count><?php echo (int) count( $cbc_src['unused'] ); ?></span>)</summary>
		<ul>
			<?php foreach ( $cbc_src['fields'] as $cbc_f => $cbc_field ) : ?>
			<li data-fieldmap-field="<?php echo (int) $cbc_f; ?>"<?php echo in_array( $cbc_f, $cbc_src['unused'], true ) ? '' : ' hidden'; ?>>
				<strong><?php echo esc_html( $cbc_field['label'] ); ?></strong>
				<span><?php echo esc_html( ( $cbc_field['examples'] ? implode( ' · ', $cbc_field['examples'] ) : '—' ) . ' (' . $cbc_field['fill'] . ' %)' ); ?></span>
				<select data-fieldmap-use aria-label="<?php echo esc_attr( sprintf( /* translators: %s: feed field */ __( 'Dodaj %s u mapiranje', 'connect-by-code' ), $cbc_field['label'] ) ); ?>">
					<option value=""><?php echo esc_html__( 'Dodaj u…', 'connect-by-code' ); ?></option>
					<?php foreach ( array_keys( $cbc_src['rows'] ) as $cbc_target ) : ?>
					<option value="<?php echo esc_attr( $cbc_target ); ?>"><?php echo esc_html( $cbc_map_labels[ $cbc_target ] ); ?></option>
					<?php endforeach; ?>
				</select>
			</li>
			<?php endforeach; ?>
		</ul>
	</details>
	<?php endif; ?>
</section>
<?php endforeach; ?>
