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
use ConnectByCode\Source\Recent;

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
					echo esc_html( $cbc_row['cut'] ? sprintf( __( 'najmanje %s (uzorak je skraćen)', 'connect-by-code' ), number_format_i18n( $cbc_row['records'] ) ) : number_format_i18n( $cbc_row['records'] ) );

					// A limited source answered from its last download: why, how old and when a new call may go, in the tooltip.
					if ( $cbc_row['age'] ) {
						$cbc_now   = time();
						$cbc_lines = array(
							/* translators: %s: how old the sample is */
							sprintf( __( 'Uzorak je preuzet prije %s.', 'connect-by-code' ), human_time_diff( $cbc_now - $cbc_row['age'], $cbc_now ) ),
							/* translators: %s: least time between two calls */
							sprintf( __( 'Dobavljač dopušta poziv najviše svakih %s, pa se umjesto novog poziva koristi zadnje preuzimanje.', 'connect-by-code' ), human_time_diff( $cbc_now, $cbc_now + $cbc_row['interval'] ) ),
							$cbc_row['wait'] > 0
								/* translators: 1: time until a new call is allowed, 2: time of day */
								? sprintf( __( 'Novi dohvat moguć je za %1$s (oko %2$s).', 'connect-by-code' ), human_time_diff( $cbc_now, $cbc_now + $cbc_row['wait'] ), wp_date( 'H:i', $cbc_now + $cbc_row['wait'] ) )
								: __( 'Novi dohvat moguć je već sada (Uredi izvor → Testiraj izvor).', 'connect-by-code' ),
							/* translators: 1: how long a download is kept, 2: date and time it is kept until */
							sprintf( __( 'Zadnje preuzimanje čuva se %1$s; prvi uvoz pokrenut do %2$s koristi ga bez novog poziva.', 'connect-by-code' ), human_time_diff( $cbc_now, $cbc_now + Recent::TTL ), wp_date( 'j. n. Y. H:i', $cbc_now - $cbc_row['age'] + Recent::TTL ) ),
						);
						$cbc_tip   = implode( ' ', $cbc_lines );
						?>
				<button type="button" class="hint hint--info" data-tooltip="<?php echo esc_attr( $cbc_tip ); ?>" aria-label="<?php echo esc_attr( $cbc_tip ); ?>"></button>
						<?php
					}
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
				<select aria-label="<?php echo esc_attr__( 'Ključ spajanja', 'connect-by-code' ); ?>" data-source-key data-cbc-dropdown>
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
				<div class="table__actions">
				<?php if ( $cbc_source_saved ) : ?>
					<?php if ( $cbc_row['tested'] && '' === $cbc_row['error'] && ! $cbc_busy ) : ?>
				<button type="button" class="btn btn--primary" data-source-action="commit"><?php echo esc_html__( 'Spremi izvor', 'connect-by-code' ); ?></button>
					<?php endif; ?>
				<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Odbaci', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Odbaci', 'connect-by-code' ); ?>" data-source-action="drop"></button>
				<?php else : ?>
				<button type="button" class="btn btn--ghost btn--icon btn--edit" aria-label="<?php echo esc_attr__( 'Uredi izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Uredi izvor', 'connect-by-code' ); ?>" data-source-action="edit"></button>
					<?php if ( ! $cbc_row['main'] ) : ?>
				<button type="button" class="btn btn--ghost btn--icon btn--main" aria-label="<?php echo esc_attr__( 'Postavi kao glavni izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Postavi kao glavni izvor', 'connect-by-code' ); ?>" data-source-action="main"></button>
				<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>" data-source-action="drop"></button>
					<?php endif; ?>
				<?php endif; ?>
				</div>
			</td>
		</tr>
		<?php endforeach; ?>
	</tbody>
</table>
