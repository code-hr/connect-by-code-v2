<?php
/**
 * Padajući izbornik sa skrivenim poljem, kakav otvara settings.js.
 *
 * @var string                    $cbc_dd_name    Ime polja.
 * @var string                    $cbc_dd_id      Id polja, može biti prazan.
 * @var string|int                $cbc_dd_value   Odabrana vrijednost.
 * @var array<string|int, string> $cbc_dd_choices Vrijednost => naziv.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_dd_value = (string) $cbc_dd_value;
$cbc_dd_label = '';

foreach ( $cbc_dd_choices as $cbc_dd_key => $cbc_dd_text ) {
	if ( (string) $cbc_dd_key === $cbc_dd_value ) {
		$cbc_dd_label = $cbc_dd_text;
	}
}
?>
<div class="cdc-dropdown">
	<input type="hidden"<?php echo '' !== $cbc_dd_id ? ' id="' . esc_attr( $cbc_dd_id ) . '"' : ''; ?> name="<?php echo esc_attr( $cbc_dd_name ); ?>" value="<?php echo esc_attr( $cbc_dd_value ); ?>">
	<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
		<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_dd_label ); ?></span>
		<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</button>
	<ul class="cdc-dropdown__menu" role="listbox">
		<?php foreach ( $cbc_dd_choices as $cbc_dd_key => $cbc_dd_text ) : ?>
			<?php $cbc_dd_on = (string) $cbc_dd_key === $cbc_dd_value; ?>
		<li class="cdc-dropdown__option<?php echo $cbc_dd_on ? ' is-selected' : ''; ?>" role="option"
			data-value="<?php echo esc_attr( (string) $cbc_dd_key ); ?>" aria-selected="<?php echo $cbc_dd_on ? 'true' : 'false'; ?>">
			<?php echo esc_html( $cbc_dd_text ); ?>
		</li>
		<?php endforeach; ?>
	</ul>
</div>
