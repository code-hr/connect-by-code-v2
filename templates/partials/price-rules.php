<?php
/**
 * Pricing rules (Pricing): minimum profit, what the recommended price does, rounding. The same rows
 * on Postavke → Cijene (what a new supplier starts with) and on a supplier's tab Ponuda (its own).
 * Rows of a panel body; the form around them saves them (Pricing::clean()).
 *
 * Set before the include:
 * @var array $cbc_pricing Pricing::NONE keys.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Pricing;

defined( 'ABSPATH' ) || exit;

$cbc_symbol = html_entity_decode( get_woocommerce_currency_symbol() );
$cbc_round  = $cbc_pricing['round'] ?? null;
$cbc_steps  = array(
	'0'   => __( 'Bez zaokruživanja (na cent)', 'connect-by-code' ),
	'0.1' => __( 'Na 0,10', 'connect-by-code' ),
	'1'   => __( 'Na cijeli iznos', 'connect-by-code' ),
	'5'   => __( 'Na 5', 'connect-by-code' ),
	'10'  => __( 'Na 10', 'connect-by-code' ),
	'50'  => __( 'Na 50', 'connect-by-code' ),
	'100' => __( 'Na 100', 'connect-by-code' ),
);
$cbc_step   = null === $cbc_round ? '0' : rtrim( rtrim( number_format( (float) $cbc_round['step'], 2, '.', '' ), '0' ), '.' );
?>
<div class="panel__row">
	<label for="cbc-price-min"><?php echo esc_html__( 'Minimalna zarada po proizvodu', 'connect-by-code' ); ?></label>
	<div class="suffix">
		<input type="text" inputmode="decimal" id="cbc-price-min" name="min_profit" value="<?php echo esc_attr( null === $cbc_pricing['min_profit'] ? '' : number_format( (float) $cbc_pricing['min_profit'], 2, ',', '' ) ); ?>">
		<span><?php echo esc_html( $cbc_symbol ); ?></span>
	</div>
	<p><?php echo esc_html__( 'Iznos bez PDV-a: prodajna cijena nikad nije niža od nabavne uvećane za taj iznos, ni uz preporučenu cijenu ni uz zaokruživanje. Prazno: bez zaštite.', 'connect-by-code' ); ?></p>
</div>
<div class="panel__row">
	<label for="cbc-price-msrp"><?php echo esc_html__( 'Preporučena prodajna cijena', 'connect-by-code' ); ?></label>
	<select id="cbc-price-msrp" name="msrp" data-cbc-dropdown>
		<option value="off" <?php selected( $cbc_pricing['msrp'], 'off' ); ?>><?php echo esc_html__( 'Ne koristi', 'connect-by-code' ); ?></option>
		<option value="cap" <?php selected( $cbc_pricing['msrp'], 'cap' ); ?>><?php echo esc_html__( 'Prodajna cijena ne viša od preporučene', 'connect-by-code' ); ?></option>
		<option value="regular" <?php selected( $cbc_pricing['msrp'], 'regular' ); ?>><?php echo esc_html__( 'Preporučena kao redovna, naša kao akcijska', 'connect-by-code' ); ?></option>
	</select>
	<p><?php echo esc_html__( 'Samo za proizvode za koje dobavljač daje preporučenu cijenu (mapiranu uz odabir PDV-a). Akcijska cijena upisuje se samo kad je naša niža od preporučene i nikad preko akcije koju je postavila trgovina.', 'connect-by-code' ); ?></p>
</div>
<div class="panel__row">
	<label for="cbc-price-step"><?php echo esc_html__( 'Zaokruživanje prodajne cijene', 'connect-by-code' ); ?></label>
	<select id="cbc-price-step" name="round_step" data-cbc-dropdown>
		<?php foreach ( $cbc_steps as $cbc_value => $cbc_label ) : ?>
		<option value="<?php echo esc_attr( $cbc_value ); ?>" <?php selected( $cbc_step, $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
		<?php endforeach; ?>
	</select>
	<p><?php echo esc_html__( 'Zaokružuje se cijena koju kupac vidi (s PDV-om kad ga trgovina upisuje u cijene).', 'connect-by-code' ); ?></p>
</div>
<div class="panel__row">
	<label for="cbc-price-end"><?php echo esc_html__( 'Završetak cijene', 'connect-by-code' ); ?></label>
	<input type="text" inputmode="decimal" id="cbc-price-end" name="round_end" placeholder="0,99" value="<?php echo esc_attr( null === $cbc_round || ! (float) $cbc_round['end'] ? '' : number_format( (float) $cbc_round['end'], 2, ',', '' ) ); ?>">
	<p><?php echo esc_html__( 'Neobavezno, manji od koraka: uz korak „Na cijeli iznos” 0,99 daje 12,99; uz korak „Na 5” 4,99 daje 14,99.', 'connect-by-code' ); ?></p>
</div>
<div class="panel__row">
	<label for="cbc-price-dir"><?php echo esc_html__( 'Smjer zaokruživanja', 'connect-by-code' ); ?></label>
	<select id="cbc-price-dir" name="round_dir" data-cbc-dropdown>
		<?php
		foreach ( array_combine( Pricing::DIRECTIONS, array( __( 'Na više', 'connect-by-code' ), __( 'Najbliže', 'connect-by-code' ), __( 'Na niže', 'connect-by-code' ) ) ) as $cbc_value => $cbc_label ) :
			?>
		<option value="<?php echo esc_attr( $cbc_value ); ?>" <?php selected( $cbc_round['dir'] ?? 'up', $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
		<?php endforeach; ?>
	</select>
	<p><?php echo esc_html__( 'Na niže i najbliže nikad ne spuštaju cijenu ispod minimalne zarade.', 'connect-by-code' ); ?></p>
</div>
