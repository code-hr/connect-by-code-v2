<?php
/**
 * Tab Raspored: uključen ili isključen, i koliko često idu cijene i zalihe te sadržaj. Intervali
 * kraći od onoga što dobavljač dopušta (min_interval izvora) se ne nude.
 *
 * @var Profile  $cbc_profile
 * @var array    $cbc_row
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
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
<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="cdc-wizard-card">
	<?php $cbc_hidden( 'schedule' ); ?>
	<div class="cdc-wizard-card__head">
		<span class="dashicons dashicons-clock"></span>
		<div class="cdc-wizard-card__title">
			<strong><?php echo esc_html__( 'Raspored', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Uvoz radi u pozadini (Action Scheduler). Isključen raspored znači da se uvoz pokreće samo ručno.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="cdc-wizard-card__body">
		<div class="cdc-wizard-card__body-item">
			<label class="cdc-toggle">
				<input type="checkbox" name="enabled" value="1" <?php checked( $cbc_settings['enabled'] ); ?>>
				<span></span>
				<?php echo esc_html__( 'Raspored uključen', 'connect-by-code' ); ?>
			</label>
		</div>
		<?php foreach ( $cbc_kinds as $cbc_kind => [ $cbc_label, $cbc_tip ] ) : ?>
		<div class="cdc-wizard-card__body-item">
			<label class="cdc-wizard-card__body-item-label" for="cbc-every-<?php echo esc_attr( $cbc_kind ); ?>"><?php echo esc_html( $cbc_label ); ?>
				<?php echo $cbc_help( $cbc_tip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
			</label>
			<select class="cdc-form-select cdc-form-input" id="cbc-every-<?php echo esc_attr( $cbc_kind ); ?>" name="<?php echo esc_attr( $cbc_kind ); ?>">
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
			<p class="cdc-form-hint"><?php echo esc_html( trim( __( 'Zadnji:', 'connect-by-code' ) . ' ' . $cbc_row['cycles'][ $cbc_kind ]['last'] . ', ' . $cbc_row['cycles'][ $cbc_kind ]['next'], ', ' ) ); ?></p>
		</div>
		<?php endforeach; ?>
	</div>
	<div class="cdc-wizard-footer"><div class="cdc-wizard-footer__step is-active"><div class="cdc-wizard-footer__actions">
		<button type="submit" class="cdc-btn cdc-btn--primary"><span class="dashicons dashicons-saved"></span> <?php echo esc_html__( 'Spremi raspored', 'connect-by-code' ); ?></button>
	</div></div></div>
</form>
