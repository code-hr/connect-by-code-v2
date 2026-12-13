<?php
/**
 * The source list (Source_Edit::list_html()): the main source first, then the ones joined to it,
 * each with its transport, format, records of the test and how it is joined. In the wizard every
 * source of the draft: name, Uredi, Postavi kao glavni, Ukloni. On the
 * supplier page the sources tested but not saved yet: how each is joined (partials/source-link.php:
 * the main sku or another source's key, as the probe found it or picked), Spremi izvor and Odbaci. A source whose SFTP server offered a fingerprint has Potvrdi ključ,
 * one whose ZIP has several data files the choice of its file (both places). sources.js runs the buttons.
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
<div class="table__scroll">
	<table class="table">
		<thead>
			<tr>
				<th><?php echo esc_html__( 'Izvor', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Uloga', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Prijenos', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Format', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Zapisa', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Povezivanje', 'connect-by-code' ); ?></th>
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
				<td><?php echo esc_html( ( $cbc_row['zip'] ? 'ZIP · ' : '' ) . ( '' !== $cbc_row['format'] ? $cbc_row['format'] : '—' ) ); ?></td>
				<td>
					<?php
					if ( '' !== $cbc_row['error'] ) {
						echo esc_html( __( 'Greška:', 'connect-by-code' ) . ' ' . $cbc_row['error'] );
					} elseif ( $cbc_row['tested'] ) {
						echo esc_html( number_format_i18n( $cbc_row['records'] ) );

						// Local data the user chose: what it is, honestly (no call, no fetch).
						if ( '' !== $cbc_row['local'] ) {
							$cbc_tip = 'file' === $cbc_row['local'] ? __( 'Analizirana je učitana datoteka. To nije dohvat: vrijeme zadnjeg dohvata i ograničenje poziva dobavljača se ne mijenjaju.', 'connect-by-code' ) : sprintf(
								/* translators: %s: how old the kept copy is */
								__( 'Analizirana je postojeća lokalna kopija, preuzeta prije %s. Dobavljač nije pozvan; vrijeme zadnjeg dohvata i ograničenje poziva se ne mijenjaju.', 'connect-by-code' ),
								human_time_diff( time() - $cbc_row['age'], time() )
							);
							?>
					<button type="button" class="hint hint--info" data-tooltip="<?php echo esc_attr( $cbc_tip ); ?>" aria-label="<?php echo esc_attr( $cbc_tip ); ?>"></button>
							<?php
						} elseif ( $cbc_row['age'] ) {
							// A limited source answered from its last download: why, how old and when a new call may go, in the tooltip.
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
					<span class="sources__join" data-source-join="<?php echo esc_attr( $cbc_row['join']['status'] ); ?>"><?php echo esc_html( $cbc_row['note'] ); ?></span>
						<?php
						if ( $cbc_source_saved ) {
							$cbc_link = $cbc_row['link'];
							include __DIR__ . '/source-link.php';
						}
						?>
					<?php elseif ( $cbc_row['tested'] ) : ?>
					<?php echo esc_html__( 'Postojećim ključem spajanja', 'connect-by-code' ); ?>
					<?php else : ?>
					—
					<?php endif; ?>
				</td>
				<td>
					<div class="table__actions">
					<?php if ( '' !== $cbc_row['host_key'] && ! $cbc_busy ) : ?>
					<button type="button" class="btn btn--primary btn--yes" data-source-action="trust" data-source-hostkey="<?php echo esc_attr( $cbc_row['host_key'] ); ?>"><?php echo esc_html__( 'Potvrdi ključ', 'connect-by-code' ); ?></button>
					<?php endif; ?>
					<?php if ( $cbc_row['entries'] && ! $cbc_busy ) : ?>
					<select aria-label="<?php echo esc_attr__( 'Datoteka u ZIP arhivi', 'connect-by-code' ); ?>" data-source-entry data-cbc-dropdown>
						<?php foreach ( $cbc_row['entries'] as $cbc_entry ) : ?>
						<option value="<?php echo esc_attr( $cbc_entry ); ?>"<?php selected( $cbc_entry, $cbc_row['entry'] ); ?>><?php echo esc_html( $cbc_entry ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="btn btn--primary" data-source-action="entry"><?php echo esc_html__( 'Koristi datoteku', 'connect-by-code' ); ?></button>
					<?php endif; ?>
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
</div>
