<?php
/**
 * The source list (Source_Edit::list_html()): the main source first, then the ones joined to it,
 * each with its transport, format, records of the test and how it is joined. In the wizard every
 * source of the draft: name, Uredi, Postavi kao glavni, Ukloni. On the
 * supplier page the sources tested but not saved yet: the join key (picked when the probe is not
 * sure), Spremi izvor and Odbaci. sources.js runs the buttons.
 *
 * @var array[] $cbc_source_rows  Source_Edit::rows().
 * @var bool    $cbc_source_saved The supplier page.
 * @var string  $cbc_source_state The probe's status.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Source_Edit;

defined( 'ABSPATH' ) || exit;

if ( ! $cbc_source_rows ) {
	return;
}

$cbc_busy = in_array( $cbc_source_state, array( 'queued', 'running' ), true );
?>
<table class="table" data-sources-table>
	<thead>
		<tr>
			<th><?php echo esc_html__( 'Izvor', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Uloga', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Prijenos', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Format', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Zapisa', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Spajanje s glavnim', 'connect-by-code' ); ?></th>
			<th><?php echo esc_html__( 'Radnje', 'connect-by-code' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $cbc_source_rows as $cbc_row ) : ?>
		<tr data-source-row="<?php echo esc_attr( $cbc_row['id'] ); ?>" data-source-data="<?php echo esc_attr( (string) wp_json_encode( $cbc_row['form'] ) ); ?>">
			<td>
				<?php if ( $cbc_source_saved ) : ?>
				<strong><?php echo esc_html( $cbc_row['label'] ); ?></strong>
				<?php else : ?>
				<input type="text" value="<?php echo esc_attr( $cbc_row['name'] ); ?>" placeholder="<?php echo esc_attr( $cbc_row['label'] ); ?>" aria-label="<?php echo esc_attr__( 'Naziv izvora', 'connect-by-code' ); ?>" data-source-name>
				<?php endif; ?>
			</td>
			<td><span class="sample__tag"><?php echo esc_html( $cbc_row['main'] ? __( 'Glavni', 'connect-by-code' ) : __( 'Dodatni', 'connect-by-code' ) ); ?></span></td>
			<td><?php echo esc_html( Source_Edit::transports()[ $cbc_row['transport'] ] ?? $cbc_row['transport'] ); ?></td>
			<td><?php echo esc_html( '' !== $cbc_row['format'] ? $cbc_row['format'] : '—' ); ?></td>
			<td>
				<?php
				if ( '' !== $cbc_row['error'] ) {
					echo esc_html( __( 'Greška:', 'connect-by-code' ) . ' ' . $cbc_row['error'] );
				} elseif ( $cbc_row['tested'] ) {
					/* translators: %s: number of records */
					echo esc_html( $cbc_row['cut'] ? sprintf( __( 'najmanje %s', 'connect-by-code' ), number_format_i18n( $cbc_row['records'] ) ) : number_format_i18n( $cbc_row['records'] ) );
				} else {
					echo esc_html( $cbc_busy ? __( 'Testiram…', 'connect-by-code' ) : '—' );
				}
				?>
			</td>
			<td>
				<?php if ( $cbc_row['main'] ) : ?>
				<?php echo esc_html__( 'Određuje proizvode', 'connect-by-code' ); ?>
				<?php elseif ( $cbc_row['join'] ) : ?>
				<span data-source-join="<?php echo esc_attr( $cbc_row['join']['status'] ); ?>"><?php echo esc_html( $cbc_row['note'] ); ?></span>
					<?php if ( $cbc_source_saved ) : ?>
				<select aria-label="<?php echo esc_attr__( 'Ključ spajanja', 'connect-by-code' ); ?>" data-source-key>
					<option value=""><?php echo esc_html( 'ok' === $cbc_row['join']['status'] ? __( 'kako je pronađeno', 'connect-by-code' ) : __( '— odaberi ključ —', 'connect-by-code' ) ); ?></option>
						<?php foreach ( $cbc_row['keys'] as $cbc_i => $cbc_key ) : ?>
					<option value="<?php echo (int) $cbc_i; ?>"><?php echo esc_html( $cbc_key ); ?></option>
						<?php endforeach; ?>
				</select>
					<?php endif; ?>
				<?php elseif ( $cbc_row['tested'] ) : ?>
				<?php echo esc_html__( 'Postojećim ključem spajanja', 'connect-by-code' ); ?>
				<?php else : ?>
				—
				<?php endif; ?>
			</td>
			<td>
				<?php if ( $cbc_source_saved ) : ?>
					<?php if ( $cbc_row['tested'] && '' === $cbc_row['error'] && ! $cbc_busy ) : ?>
				<button type="button" class="btn btn--primary" data-source-action="commit"><?php echo esc_html__( 'Spremi izvor', 'connect-by-code' ); ?></button>
					<?php endif; ?>
				<button type="button" class="btn btn--link" data-source-action="drop"><?php echo esc_html__( 'Odbaci', 'connect-by-code' ); ?></button>
				<?php else : ?>
				<button type="button" class="btn btn--link" data-source-action="edit"><?php echo esc_html__( 'Uredi', 'connect-by-code' ); ?></button>
					<?php if ( ! $cbc_row['main'] ) : ?>
				<button type="button" class="btn btn--link" data-source-action="main"><?php echo esc_html__( 'Postavi kao glavni', 'connect-by-code' ); ?></button>
				<button type="button" class="btn btn--link" data-source-action="drop"><?php echo esc_html__( 'Ukloni', 'connect-by-code' ); ?></button>
					<?php endif; ?>
				<?php endif; ?>
			</td>
		</tr>
		<?php endforeach; ?>
	</tbody>
</table>
