<?php
/**
 * Step Povezivanje: the supplier picked in one row (the templates' logos and "Vlastiti dobavljač"),
 * then only its form, and one primary button "Testiraj vezu"; the probe's progress follows in the
 * panel connect, then the mapping.
 *
 * A template's form (Quick Connect): its logo, name and description, the variables a shop enters
 * (a secret is never shown; a preset value is filled in and may be changed), on a grid of four
 * columns (span: 1–4; addresses and certificates the whole row, others half), and each optional
 * group of sources (Profile::settle()) behind its toggle, closed as the template says; its fields
 * are sent only while it is on. A custom supplier: its name and logo, and the source form
 * (partials/source-form.php) once per source: "Dodaj izvor" adds another from the template (any
 * transport; FTP, FTPS and SFTP may take the access data of a source above it), all tested together. Only Quick Connect templates are offered (not "quick": false); one
 * already added stays in the row, disabled and marked Povezano.
 *
 * @var array<string, array> $cbc_templates
 * @var string               $cbc_list_url
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Profile\Profiles;

defined( 'ABSPATH' ) || exit;

$cbc_quick = array_filter( $cbc_templates, static fn( $t ) => $t['quick'] ?? true );
$cbc_open  = array_diff_key( $cbc_quick, Profiles::all() );
$cbc_row       = static function ( string $form, string $name, array $def ): void {
	$cbc_var_form   = $form;
	$cbc_var_name   = $name;
	$cbc_var_def    = $def;
	$cbc_var_stored = null;
	include CBC_PATH . 'templates/partials/var-field.php';
};
// Where the access data stay, under every form.
$cbc_note = static function (): void {
	?>
	<p class="wizard__note"><span><?php echo esc_html__( 'Pristupni podaci spremaju se šifrirano i služe samo za dohvat podataka.', 'connect-by-code' ); ?></span></p>
	<?php
};
?>
<section class="wizard__panel is-active" data-step="source" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__head">
			<h2><?php echo esc_html__( 'Poveži dobavljača', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Odaberi dobavljača i upiši pristupne podatke koje si od njega dobio.', 'connect-by-code' ); ?></p>
		</div>

		<div class="wizard__picker" role="radiogroup" aria-label="<?php echo esc_attr__( 'Dobavljač', 'connect-by-code' ); ?>">
			<?php foreach ( $cbc_quick as $cbc_id => $cbc_tpl ) : ?>
				<?php $cbc_done = ! isset( $cbc_open[ $cbc_id ] ); ?>
			<label class="wizard__pick<?php echo $cbc_done ? ' is-connected' : ''; ?>">
				<input type="radio" name="template" value="<?php echo esc_attr( $cbc_id ); ?>"<?php disabled( $cbc_done ); ?>>
				<span class="wizard__pick-body">
					<span class="wizard__pick-logo"><?php echo Supplier_List::mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Supplier_List::mark(). ?></span>
					<span class="wizard__pick-name"><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></span>
					<?php if ( $cbc_done ) : ?>
					<span class="wizard__pick-status"><?php echo esc_html__( 'Povezano', 'connect-by-code' ); ?></span>
					<?php endif; ?>
				</span>
			</label>
			<?php endforeach; ?>
			<label class="wizard__pick wizard__pick--custom">
				<input type="radio" name="template" value="custom">
				<span class="wizard__pick-body">
					<span class="wizard__pick-logo" aria-hidden="true"></span>
					<span class="wizard__pick-name"><?php echo esc_html__( 'Vlastiti dobavljač', 'connect-by-code' ); ?></span>
				</span>
			</label>
		</div>

		<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
			<?php
			$cbc_vars   = (array) ( $cbc_tpl['vars'] ?? array() );
			$cbc_groups = (array) ( $cbc_tpl['groups'] ?? array() );
			?>
		<fieldset class="connect wizard__fields" data-wizard-form="<?php echo esc_attr( $cbc_id ); ?>" hidden disabled>
			<div class="wizard__form-head">
				<span class="wizard__form-logo"><?php echo Supplier_List::mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Supplier_List::mark(). ?></span>
				<div>
					<h3><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></h3>
					<p><?php echo esc_html( (string) ( $cbc_tpl['description'] ?? '' ) ); ?></p>
				</div>
			</div>
			<div class="connect__grid wizard__grid">
				<?php
				foreach ( $cbc_vars as $cbc_var => $cbc_def ) {
					if ( ! isset( $cbc_groups[ $cbc_def['group'] ?? '' ] ) ) {
						$cbc_row( $cbc_id, (string) $cbc_var, (array) $cbc_def );
					}
				}
				?>
			</div>
			<?php foreach ( $cbc_groups as $cbc_group => $cbc_def ) : ?>
				<?php
				$cbc_own = array_filter( $cbc_vars, static fn( $v ) => ( $v['group'] ?? '' ) === $cbc_group );
				$cbc_opt = ! empty( $cbc_def['optional'] );
				$cbc_on  = ! $cbc_opt || ! array_key_exists( 'enabled', $cbc_def ) || ! empty( $cbc_def['enabled'] );
				?>
			<div class="wizard__group" data-wizard-group>
				<?php if ( $cbc_opt ) : ?>
				<input type="hidden" name="groups[<?php echo esc_attr( $cbc_group ); ?>]" value="0">
				<label class="toggle wizard__group-toggle">
					<input type="checkbox" name="groups[<?php echo esc_attr( $cbc_group ); ?>]" value="1" data-wizard-group-toggle<?php checked( $cbc_on ); ?>>
					<span></span>
					<strong><?php echo esc_html( (string) ( $cbc_def['toggle'] ?? $cbc_def['label'] ?? $cbc_group ) ); ?></strong>
				</label>
				<?php else : ?>
				<h4 class="connect__title"><?php echo esc_html( (string) ( $cbc_def['label'] ?? $cbc_group ) ); ?></h4>
				<?php endif; ?>
				<?php if ( ! empty( $cbc_def['hint'] ) ) : ?>
				<p class="wizard__group-hint"><?php echo esc_html( (string) $cbc_def['hint'] ); ?></p>
				<?php endif; ?>
				<?php if ( $cbc_own ) : ?>
				<fieldset class="connect__grid wizard__grid wizard__group-body" data-wizard-group-body<?php echo $cbc_on ? '' : ' hidden disabled'; ?>>
					<?php
					foreach ( $cbc_own as $cbc_var => $cbc_vdef ) {
						$cbc_row( $cbc_id, (string) $cbc_var, (array) $cbc_vdef );
					}
					?>
				</fieldset>
				<?php endif; ?>
			</div>
			<?php endforeach; ?>
			<?php $cbc_note(); ?>
		</fieldset>
		<?php endforeach; ?>

		<fieldset class="connect wizard__fields" data-wizard-form="custom" hidden disabled>
			<div class="connect__identity">
				<?php
				$cbc_logo_supplier = '';
				$cbc_logo_name     = '';
				include CBC_PATH . 'templates/partials/logo.php';
				?>
				<div class="connect__field">
					<label for="cbc-custom-name"><?php echo esc_html__( 'Naziv dobavljača', 'connect-by-code' ); ?> <span>*</span></label>
					<input id="cbc-custom-name" name="values[name]" type="text" autocomplete="off" spellcheck="false" required>
				</div>
			</div>
			<div class="wizard__source-list" data-wizard-source-list>
				<div class="wizard__source" data-wizard-source="feed">
					<?php
					$cbc_source_form  = 'cbc-custom';
					$cbc_source_field = 'values';
					$cbc_source_named = false;
					$cbc_source_level = 'h3';
					include CBC_PATH . 'templates/partials/source-form.php';
					?>
				</div>
			</div>
			<template data-wizard-source-template>
				<div class="wizard__source wizard__source--more" data-wizard-source="__KEY__">
					<div class="wizard__source-head">
						<h3 data-wizard-source-title></h3>
						<button type="button" class="btn btn--ghost btn--icon btn--trash" aria-label="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Ukloni izvor', 'connect-by-code' ); ?>" data-wizard-source-drop></button>
					</div>
					<?php
					$cbc_source_form  = 'cbc-src-__KEY__';
					$cbc_source_field = 'more';
					$cbc_source_named = true;
					$cbc_source_level = 'h4';
					include CBC_PATH . 'templates/partials/source-form.php';
					?>
				</div>
			</template>
			<div class="wizard__source-add">
				<button type="button" class="btn btn--ghost btn--plus" data-wizard-source-add><?php echo esc_html__( 'Dodaj izvor', 'connect-by-code' ); ?></button>
			</div>
			<?php $cbc_note(); ?>
		</fieldset>

		<div class="wizard__footer">
			<a href="<?php echo esc_url( $cbc_list_url ); ?>" class="btn btn--ghost"><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></a>
			<span class="wizard__hint" data-wizard-hint><?php echo esc_html__( 'Odaberi dobavljača.', 'connect-by-code' ); ?></span>
			<button type="button" class="btn btn--primary btn--next" data-wizard="start" disabled><?php echo esc_html__( 'Testiraj vezu', 'connect-by-code' ); ?></button>
		</div>
	</div>
</section>
