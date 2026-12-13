<?php
/**
 * One access field of a profile's variable (Quick Connect): in the wizard's form and in the unit
 * dialog of the tab Povezivanje (partials/connection-unit.php), the same markup. On a grid of four
 * columns (span: 1–4; addresses and certificates the whole row, others half). In the wizard a
 * preset value is filled in and a required field is marked; on the tab a secret is never shown
 * ("Upiši samo ako mijenjaš" when one is stored), an empty field keeps what is stored, a certificate
 * goes as files (cbc_cert) and its stored state is said under it.
 *
 * @var string     $cbc_var_form   Prefix of the field's id.
 * @var string     $cbc_var_name   The variable.
 * @var array      $cbc_var_def    label, type, secret, default, optional, hint, span.
 * @var array|null $cbc_var_stored Tab: value (never a secret's), set, note (a certificate's state); null in the wizard.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_var_id   = 'cbc-' . $cbc_var_form . '-' . $cbc_var_name;
$cbc_var_type = (string) ( $cbc_var_def['type'] ?? '' );
$cbc_var_span = (int) ( $cbc_var_def['span'] ?? ( 'certificate' === $cbc_var_type || str_ends_with( $cbc_var_name, 'url' ) ? 4 : 2 ) );
$cbc_var_tab  = null !== ( $cbc_var_stored ?? null );
$cbc_var_need = empty( $cbc_var_def['optional'] ) && ( ! $cbc_var_tab || ( ! $cbc_var_stored['set'] && '' === (string) ( $cbc_var_def['default'] ?? '' ) ) );
$cbc_var_hint = (string) ( $cbc_var_def['hint'] ?? '' );
$cbc_var_keep = $cbc_var_tab && ! empty( $cbc_var_def['secret'] ) && $cbc_var_stored['set'];
?>
<div class="connect__field wizard__span-<?php echo esc_attr( (string) max( 1, min( 4, $cbc_var_span ) ) ); ?>">
	<label for="<?php echo esc_attr( $cbc_var_id ); ?>"><?php echo esc_html( (string) ( $cbc_var_def['label'] ?? $cbc_var_name ) ); ?><?php echo $cbc_var_need ? ' <span>*</span>' : ''; ?></label>
	<?php if ( 'certificate' === $cbc_var_type ) : ?>
	<span class="upload">
		<input id="<?php echo esc_attr( $cbc_var_id ); ?>" class="upload__input" name="<?php echo esc_attr( $cbc_var_tab ? 'cbc_cert[' . $cbc_var_name . '][]' : 'values[' . $cbc_var_name . ']' ); ?>" type="file" accept=".p12,.pfx,.pem,.crt,.key" multiple<?php echo $cbc_var_tab ? '' : ' data-wizard-cert'; ?><?php echo $cbc_var_need && ! $cbc_var_tab ? ' required' : ''; ?>>
		<label for="<?php echo esc_attr( $cbc_var_id ); ?>" class="btn btn--ghost btn--upload"><?php echo esc_html__( 'Odaberi datoteke', 'connect-by-code' ); ?></label>
		<span class="upload__name" data-cbc-upload-empty="<?php echo esc_attr__( 'Nije odabrana datoteka', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Nije odabrana datoteka', 'connect-by-code' ); ?></span>
	</span>
	<p><?php echo esc_html( ( $cbc_var_tab && '' !== (string) ( $cbc_var_stored['note'] ?? '' ) ? $cbc_var_stored['note'] . ' ' : '' ) . __( '.p12 ili PEM datoteke (ca.pem, client.pem, key.pem): odaberi sve odjednom.', 'connect-by-code' ) ); ?></p>
	<?php else : ?>
	<input id="<?php echo esc_attr( $cbc_var_id ); ?>" name="values[<?php echo esc_attr( $cbc_var_name ); ?>]" type="<?php echo ! empty( $cbc_var_def['secret'] ) ? 'password' : 'text'; ?>" value="<?php echo esc_attr( $cbc_var_tab ? (string) $cbc_var_stored['value'] : (string) ( $cbc_var_def['default'] ?? '' ) ); ?>" autocomplete="<?php echo $cbc_var_tab && ! empty( $cbc_var_def['secret'] ) ? 'new-password' : 'off'; ?>" spellcheck="false"<?php echo str_ends_with( $cbc_var_name, 'port' ) ? ' inputmode="numeric" maxlength="5"' : ''; ?><?php echo $cbc_var_need && ! $cbc_var_tab ? ' required' : ''; ?><?php echo $cbc_var_keep ? ' placeholder="' . esc_attr__( 'Upiši samo ako mijenjaš', 'connect-by-code' ) . '"' : ( $cbc_var_tab && '' !== (string) ( $cbc_var_def['default'] ?? '' ) ? ' placeholder="' . esc_attr( (string) $cbc_var_def['default'] ) . '"' : '' ); ?>>
		<?php if ( '' !== $cbc_var_hint ) : ?>
	<p><?php echo esc_html( $cbc_var_hint ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
</div>
