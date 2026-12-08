<?php
/**
 * Tab Raspored: on or off, and how often prices and stock and the content run. Intervals shorter
 * than the supplier allows (a source's min_interval) are not offered.
 *
 * @var Profile  $cbc_profile
 * @var array    $cbc_row
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 * @var callable $cbc_hint
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

$cbc_settings = Scheduler::settings( $cbc_profile );
$cbc_kinds    = array(
	'offer'   => array( __( 'Cijene i zalihe', 'connect-by-code' ), __( 'Brzi put: samo nabavna cijena, zaliha i dostupnost.', 'connect-by-code' ) ),
	'content' => array( __( 'Sadržaj kataloga', 'connect-by-code' ), __( 'Nazivi, opisi, kategorije i novi proizvodi.', 'connect-by-code' ) ),
);
?>
<form class="panel panel--clock" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
	<?php $cbc_hidden( 'schedule' ); ?>
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Raspored', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Uvoz radi u pozadini (Action Scheduler). Isključen raspored znači da se uvoz pokreće samo ručno.', 'connect-by-code' ); ?></p>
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
		<?php foreach ( $cbc_kinds as $cbc_kind => [ $cbc_label, $cbc_tip ] ) : ?>
		<div class="panel__row">
			<label for="cbc-every-<?php echo esc_attr( $cbc_kind ); ?>"><?php echo esc_html( $cbc_label ); ?>
				<?php echo $cbc_hint( $cbc_tip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?>
			</label>
			<select id="cbc-every-<?php echo esc_attr( $cbc_kind ); ?>" name="<?php echo esc_attr( $cbc_kind ); ?>">
				<?php foreach ( Supplier_Page::INTERVALS as $cbc_every ) : ?>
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
			<p><?php echo esc_html( trim( __( 'Zadnji:', 'connect-by-code' ) . ' ' . $cbc_row['cycles'][ $cbc_kind ]['last'] . ', ' . $cbc_row['cycles'][ $cbc_kind ]['next'], ', ' ) ); ?></p>
		</div>
		<?php endforeach; ?>
	</div>
	<div class="supplier__foot">
		<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi raspored', 'connect-by-code' ); ?></button>
	</div>
</form>
