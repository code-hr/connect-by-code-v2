<?php
/**
 * Page header: logo, title, subtitle, actions.
 *
 * Set before the include:
 * @var string $cbc_head_title      Title (required).
 * @var string $cbc_head_subtitle   Subtitle (optional).
 * @var string $cbc_head_new_url    URL of the "Novi dobavljač" button (optional).
 * @var string $cbc_head_extra      Extra HTML in the actions (optional).
 * @var string $cbc_head_brand_logo Logo on the right instead of "Pomoć" (optional).
 * @var string $cbc_head_brand_alt  Alt text of that logo (optional).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;

$cbc_head_title      = (string) ( $cbc_head_title ?? '' );
$cbc_head_subtitle   = (string) ( $cbc_head_subtitle ?? '' );
$cbc_head_new_url    = (string) ( $cbc_head_new_url ?? '' );
$cbc_head_extra      = (string) ( $cbc_head_extra ?? '' );
$cbc_head_brand_logo = (string) ( $cbc_head_brand_logo ?? '' );
$cbc_head_brand_alt  = (string) ( $cbc_head_brand_alt ?? $cbc_head_title );
?>
<header class="header">
	<a class="header__logo" href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code' ) ); ?>">
		<img src="<?php echo esc_url( CBC_URL . 'assets/img/connect-logo.svg' ); ?>" alt="Connect by CODE.">
	</a>
	<div class="header__titles">
		<h1><?php echo esc_html( $cbc_head_title ); ?></h1>
		<?php if ( '' !== $cbc_head_subtitle ) : ?>
		<p><?php echo esc_html( $cbc_head_subtitle ); ?></p>
		<?php endif; ?>
	</div>
	<div class="header__actions">
		<?php if ( '' !== $cbc_head_brand_logo ) : ?>
		<img class="header__brand" src="<?php echo esc_url( $cbc_head_brand_logo ); ?>" alt="<?php echo esc_attr( $cbc_head_brand_alt ); ?>">
		<?php else : ?>
		<a class="btn btn--ghost btn--help" href="<?php echo esc_url( Links::CONTACT ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Pomoć', 'connect-by-code' ); ?></a>
		<?php endif; ?>
		<?php echo $cbc_head_extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped by the page. ?>
		<?php if ( '' !== $cbc_head_new_url ) : ?>
		<a class="btn btn--primary btn--plus" href="<?php echo esc_url( $cbc_head_new_url ); ?>"><?php echo esc_html__( 'Novi dobavljač', 'connect-by-code' ); ?></a>
		<?php endif; ?>
	</div>
</header>
