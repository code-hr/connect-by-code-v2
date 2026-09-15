<?php
/**
 * Shared admin header: logo, title, subtitle, actions.
 *
 * Varijable koje se postavljaju prije include-a:
 * @var string $cbc_head_title    Naslov stranice (obavezno)
 * @var string $cbc_head_subtitle Podnaslov (opcionalno)
 * @var string $cbc_head_new_url  URL za "Novi dobavljač" gumb (opcionalno)
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = isset( $cbc_head_title )    ? (string) $cbc_head_title    : '';
$cbc_head_subtitle = isset( $cbc_head_subtitle ) ? (string) $cbc_head_subtitle : '';
$cbc_head_new_url  = isset( $cbc_head_new_url )  ? (string) $cbc_head_new_url  : '';
?>
<header class="cdc-head">
	<div class="cdc-head__logo">
		<img src="<?php echo esc_url( CBC_URL . 'assets/img/connect-logo.svg' ); ?>" alt="Connect by CODE">
	</div>
	<div class="cdc-head__titles">
		<h1>
			<?php echo esc_html( $cbc_head_title ); ?>
		</h1>
		<?php if ( '' !== $cbc_head_subtitle ) : ?>
			<p><?php echo esc_html( $cbc_head_subtitle ); ?></p>
		<?php endif; ?>
	</div>
	<div class="cdc-head__actions">
		<button type="button" class="cdc-btn cdc-btn--ghost">
			<span class="dashicons dashicons-editor-help"></span>
			Pomoć
		</button>
		<?php if ( '' !== $cbc_head_new_url ) : ?>
			<a class="cdc-btn cdc-btn--primary" href="<?php echo esc_url( $cbc_head_new_url ); ?>">
				<span class="dashicons dashicons-plus-alt2"></span>
				Novi dobavljač
			</a>
		<?php endif; ?>
	</div>
</header>
