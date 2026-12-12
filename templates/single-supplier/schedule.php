<?php
/**
 * Tab Raspored: Rad dobavljača (pause and resume, the supplier's working state; also without a valid
 * profile) beside how often prices and stock and the content run (one under another below $laptop). Intervals shorter than the supplier
 * allows (a source's min_interval) are not offered.
 *
 * @var Profile|null $cbc_profile Null when the stored profile is not valid: only pause and resume.
 * @var array        $cbc_row
 * @var string       $cbc_post_url
 * @var callable     $cbc_hidden
 * @var callable     $cbc_hint
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Format;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

$cbc_pause       = $cbc_row['enabled'] && 'is-error' !== $cbc_row['status']['class'];
// What the rule "Kada se pauzira dobavljač" does to the products, said before the pause is confirmed.
$cbc_paused_rule = Settings::for( $cbc_supplier_id )['paused'];
$cbc_paused_note = array(
	'unavailable' => __( 'Prema pravilu „Kada se pauzira dobavljač” proizvodi koje nitko drugi ne nudi bit će označeni kao nedostupni.', 'connect-by-code' ),
	'draft'       => __( 'Prema pravilu „Kada se pauzira dobavljač” proizvodi koje nitko drugi ne nudi bit će postavljeni kao skica (samo oni koje je stvorio plugin).', 'connect-by-code' ),
	'trash'       => __( 'Prema pravilu „Kada se pauzira dobavljač” proizvodi koje nitko drugi ne nudi bit će premješteni u smeće (samo oni koje je stvorio plugin).', 'connect-by-code' ),
)[ $cbc_paused_rule ] ?? '';
// The working state only: a warning (shown on Pregled) does not stop the schedule.
[ $cbc_run_class, $cbc_run_label, $cbc_run_text ] = match ( true ) {
	'is-error' === $cbc_row['status']['class'] => array( 'is-error', $cbc_row['status']['label'], __( 'Uvoz je zaustavljen; razlog je na Pregledu.', 'connect-by-code' ) ),
	! $cbc_row['enabled']                      => array( 'is-paused', __( 'Pauziran', 'connect-by-code' ), __( 'Raspored je isključen; uvoz se pokreće samo ručno.', 'connect-by-code' ) ),
	default                                    => array( 'is-active', __( 'Aktivan', 'connect-by-code' ), __( 'Dobavljač radi po rasporedu.', 'connect-by-code' ) ),
};
?>
<div class="supplier__schedule">
	<form class="panel panel--pause supplier__run-state" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
		<input type="hidden" name="action" value="cbc_suppliers_pause">
		<input type="hidden" name="cbc_suppliers[]" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_back" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_paused" value="<?php echo $cbc_pause ? '1' : '0'; ?>">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Rad dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Upravljaj aktivnošću i sinkronizacijom dobavljača.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="panel__body">
			<div class="supplier__state <?php echo esc_attr( $cbc_run_class ); ?>">
				<span><?php echo esc_html( $cbc_run_label ); ?></span>
				<p><?php echo esc_html( $cbc_run_text ); ?></p>
			</div>
			<div class="supplier__actions">
				<?php if ( $cbc_pause ) : ?>
				<button type="submit" class="btn btn--ghost btn--pause" data-cbc-confirm-once
					data-cbc-confirm-title="<?php echo esc_attr__( 'Pauzirati dobavljača?', 'connect-by-code' ); ?>"
					data-cbc-confirm="<?php echo esc_attr( trim( sprintf( /* translators: %s: supplier name */ __( 'Automatska sinkronizacija dobavljača %s bit će zaustavljena. Sve postavke ostat će spremljene, a sinkronizaciju možeš pokrenuti ručno.', 'connect-by-code' ), $cbc_row['label'] ) . ' ' . $cbc_paused_note ) ); ?>"
					data-cbc-confirm-ok="<?php echo esc_attr__( 'Pauziraj dobavljača', 'connect-by-code' ); ?>"
					<?php echo in_array( $cbc_paused_rule, array( 'draft', 'trash' ), true ) ? 'data-cbc-confirm-danger' : ''; ?>><?php echo esc_html__( 'Pauziraj dobavljača', 'connect-by-code' ); ?></button>
				<?php else : ?>
				<button type="submit" class="btn btn--primary btn--play" data-cbc-confirm-once
					data-cbc-confirm-title="<?php echo esc_attr__( 'Nastaviti rad dobavljača?', 'connect-by-code' ); ?>"
					data-cbc-confirm="<?php echo esc_attr( sprintf( /* translators: %s: supplier name */ __( 'Dobavljač %s ponovno će biti aktivan, a automatska sinkronizacija nastavit će se prema spremljenom rasporedu ako je uključen.', 'connect-by-code' ), $cbc_row['label'] ) ); ?>"
					data-cbc-confirm-ok="<?php echo esc_attr__( 'Nastavi rad', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?></button>
				<?php endif; ?>
			</div>
		</div>
	</form>

	<?php
	if ( $cbc_profile ) :
		$cbc_settings = Scheduler::settings( $cbc_profile );
		$cbc_kinds    = array(
			'offer'   => array( __( 'Cijene i zalihe', 'connect-by-code' ), __( 'Nabavna cijena, zaliha i dostupnost.', 'connect-by-code' ) ),
			'content' => array( __( 'Sadržaj kataloga', 'connect-by-code' ), __( 'Nazivi, opisi, kategorije i novi proizvodi.', 'connect-by-code' ) ),
		);
		?>
	<form class="panel panel--clock" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
		<?php $cbc_hidden( 'schedule' ); ?>
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Raspored sinkronizacije', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Odredi koliko često se ažuriraju podaci dobavljača.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="panel__body">
			<div class="panel__row">
				<label class="toggle">
					<input type="checkbox" name="enabled" value="1" <?php checked( $cbc_settings['enabled'] ); ?>>
					<span></span>
					<?php echo esc_html__( 'Raspored uključen', 'connect-by-code' ); ?>
				</label>
			</div>
			<div class="supplier__cycles">
				<?php foreach ( $cbc_kinds as $cbc_kind => [ $cbc_label, $cbc_tip ] ) : ?>
				<div class="supplier__cycle">
					<label for="cbc-every-<?php echo esc_attr( $cbc_kind ); ?>"><?php echo esc_html( $cbc_label ); ?>
						<?php echo $cbc_hint( $cbc_tip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?>
					</label>
					<select id="cbc-every-<?php echo esc_attr( $cbc_kind ); ?>" name="<?php echo esc_attr( $cbc_kind ); ?>" data-cbc-dropdown>
						<?php foreach ( Scheduler::INTERVALS as $cbc_every ) : ?>
							<?php if ( $cbc_every >= Scheduler::minimum( $cbc_profile, $cbc_kind ) ) : ?>
						<option value="<?php echo esc_attr( (string) $cbc_every ); ?>" <?php selected( $cbc_settings[ $cbc_kind ], $cbc_every ); ?>>
								<?php
								/* translators: %s: interval, e.g. 1 h */
								echo esc_html( sprintf( __( 'svakih %s', 'connect-by-code' ), Format::duration( $cbc_every ) ) );
								?>
						</option>
							<?php endif; ?>
						<?php endforeach; ?>
					</select>
					<p>
						<?php
						$cbc_next = Scheduler::pending( $cbc_profile->id, $cbc_kind );
						/* translators: %s: when the last cycle ran */
						$cbc_when = sprintf( __( 'Zadnji: %s', 'connect-by-code' ), $cbc_row['cycles'][ $cbc_kind ]['last'] );
						/* translators: 1: when the last cycle ran, 2: when the next one runs */
						echo esc_html( $cbc_next > 0 ? sprintf( __( '%1$s, sljedeći %2$s', 'connect-by-code' ), $cbc_when, Format::when( $cbc_next ) ) : $cbc_when );
						?>
					</p>
				</div>
				<?php endforeach; ?>
			</div>
		</div>
		<div class="supplier__foot">
			<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi raspored', 'connect-by-code' ); ?></button>
		</div>
	</form>
	<?php endif; ?>
</div>
