<?php
/**
 * Turns the credential fields the server describes into wizard markup.
 *
 * Reuses the .cdc-form-* classes so the fields match the rest of the wizard.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

defined( 'ABSPATH' ) || exit;

class Credential_Renderer {

	/**
	 * @param array<string, mixed>  $supplier One entry from Suppliers::all().
	 * @param array<string, string> $values   Saved fields for the supplier page. Empty in the wizard.
	 */
	public static function render( array $supplier, array $values = array() ): void {
		$sole  = self::sole( $supplier['fields'] );
		$modal = false;

		// An own supplier's sources (2.1.8): the list stays in the step, every field after it is the source
		// editor, opened in a dialog for one source at a time.
		foreach ( $supplier['fields'] as $field ) {
			self::field( $supplier['id'], $field, $values, $sole, $modal );

			if ( 'sources' === $field['type'] ) {
				$modal = true;
				self::modal_open();
			}
		}

		if ( $modal ) {
			self::modal_close();
		}
	}

	private static function modal_open(): void {
		?>
		<dialog class="cdc-confirm cdc-source-modal" data-source-modal aria-labelledby="cbc-source-modal-title">
			<div class="cdc-confirm-box">
				<button type="button" class="cdc-confirm-close" data-source-modal-cancel aria-label="<?php esc_attr_e( 'Zatvori', 'connect-by-code' ); ?>">
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				</button>
				<div class="cdc-confirm-head">
					<span class="cdc-confirm-icon dashicons dashicons-database" aria-hidden="true"></span>
					<h1 id="cbc-source-modal-title" class="cdc-confirm-title" data-source-modal-title><?php esc_html_e( 'Izvor podataka', 'connect-by-code' ); ?></h1>
				</div>
				<p class="cdc-source-modal__error" data-source-modal-error role="alert" hidden><?php esc_html_e( 'Ispuni označena polja.', 'connect-by-code' ); ?></p>
				<div class="cdc-wizard-form cdc-source-modal__fields">
		<?php
	}

	private static function modal_close(): void {
		?>
				</div>
				<div class="cdc-confirm-actions">
					<button type="button" class="cdc-btn cdc-btn--ghost" data-source-modal-cancel><?php esc_html_e( 'Odustani', 'connect-by-code' ); ?></button>
					<button type="button" class="cdc-btn cdc-btn--primary" data-source-modal-save><?php esc_html_e( 'Spremi izvor', 'connect-by-code' ); ?></button>
				</div>
			</div>
		</dialog>
		<?php
	}

	/**
	 * A mode with a single visible input spans the row. Two inputs, such as code and password, stay side by side.
	 *
	 * @param list<array<string, mixed>> $fields
	 * @return array<string, true> Field names.
	 */
	private static function sole( array $fields ): array {
		$modes  = array();
		$inputs = array();

		foreach ( $fields as $field ) {
			if ( 'choice' === $field['type'] ) {
				foreach ( array_keys( $field['options'] ) as $key ) {
					$modes[ (string) $key ] = true;
				}
			}

			if ( ! in_array( $field['type'], array( 'choice', 'note', 'sources' ), true ) && empty( $field['source_only'] ) ) {
				$inputs[] = $field;
			}
		}

		if ( array() === $modes ) {
			$modes[''] = true;
		}

		$sole = array();

		foreach ( array_keys( $modes ) as $mode ) {
			$visible = array();

			foreach ( $inputs as $field ) {
				$when = array_map( 'trim', explode( ',', (string) $field['show_when'] ) );

				if ( '' === (string) $field['show_when'] || in_array( $mode, $when, true ) ) {
					$visible[] = (string) $field['name'];
				}
			}

			if ( 1 === count( $visible ) ) {
				$sole[ $visible[0] ] = true;
			}
		}

		return $sole;
	}

	/**
	 * @param array<string, mixed>  $field
	 * @param array<string, string> $values
	 * @param array<string, true>   $sole
	 * @param bool                  $modal In the source dialog: choices are compact dropdowns.
	 */
	private static function field( string $slug, array $field, array $values, array $sole, bool $modal = false ): void {
		$name = $field['name'];
		$type = $field['type'];

		if ( 'note' === $type ) {
			self::note( $field );
			return;
		}

		if ( 'sources' === $type ) {
			self::sources( $slug, $field, (string) ( $values['sources_view'] ?? '' ) );
			return;
		}

		$input_id = 'cbc_' . $slug . '_' . $name;
		$input_nm = 'credentials[' . $slug . '][' . $name . ']';
		$stored   = (string) ( $values[ 'file_' . $name ] ?? '' );
		$required = $field['required'] && ( 'file' !== $type || '' === $stored );
		$value    = (string) ( $values[ $name ] ?? '' );
		$classes  = array( 'cdc-form-row' );

		if ( ! empty( $field['wide'] ) || isset( $sole[ $name ] ) || 'url' === $type || ( 'choice' === $type && ! $modal ) || ( in_array( $slug, array( 'also', 'asbis' ), true ) && 'link' === $name ) ) {
			$classes[] = 'full-width';
		}

		if ( 'also' === $slug && in_array( $name, array( 'sftp_user', 'sftp_password', 'sci' ), true ) ) {
			$classes[] = 'is-third';
		}

		printf(
			'<div class="%s"%s%s>',
			esc_attr( implode( ' ', $classes ) ),
			'' !== $field['show_when'] ? ' data-show-when="' . esc_attr( $field['show_when'] ) . '"' : '',
			( ! empty( $field['source_only'] ) ? ' data-source-only hidden' : '' ) . ( ! empty( $field['main_only'] ) ? ' data-main-only' : '' )
		);

		if ( 'choice' !== $type ) {
			printf(
				'<label class="cdc-form-label" for="%s">%s%s</label>',
				esc_attr( $input_id ),
				esc_html( $field['label'] ),
				$required ? ' <span class="cdc-required">*</span>' : ''
			);
		}

		switch ( $type ) {
			case 'password':
				self::password( $input_id, $input_nm, $required, $value );
				break;

			case 'file':
				self::file( $input_id, $input_nm, $field['accept'], $required, $stored, 'logo' === $name ? (string) ( $values['logo_preview'] ?? '' ) : '' );
				break;

			case 'choice':
				$modal
					? self::choice_menu( $slug, $field, '' !== $value ? $value : (string) $field['default'] )
					: self::choice( $slug, $field, '' !== $value ? $value : (string) $field['default'] );
				break;

			case 'dropdown':
				self::dropdown( $input_id, $input_nm, $field['options'] );
				break;

			default:
				self::text( $input_id, $input_nm, $type, '' !== $value ? $value : (string) $field['default'], $required );
				break;
		}

		if ( '' !== $field['description'] ) {
			printf( '<p class="cdc-form-hint">%s</p>', esc_html( $field['description'] ) );
		}

		if ( 'file' === $type && '' !== $stored ) {
			$kept = 'logo' === $name
				? __( 'Ako ne odabereš novu sliku, ostaje spremljeni logo.', 'connect-by-code' )
				: __( 'Ako ne odabereš novu datoteku, ostaje spremljeni certifikat.', 'connect-by-code' );

			echo '<p class="cdc-form-hint is-stored">' . esc_html( $kept ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The list of an own supplier's sources (2.1.8). The rows are drawn by the wizard from the saved view
	 * (no secret in it); the list goes back as JSON in the hidden field.
	 *
	 * @param array<string, mixed> $field
	 */
	private static function sources( string $slug, array $field, string $saved ): void {
		$saved = json_decode( $saved, true );
		?>
		<div class="cdc-form-row full-width cdc-sources" data-sources>
			<span class="cdc-form-label"><?php echo esc_html( $field['label'] ); ?></span>
			<ul class="cdc-sources__list" data-sources-list></ul>
			<button type="button" class="cdc-btn cdc-btn--ghost cdc-sources__add" data-sources-add>
				<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
				<?php esc_html_e( 'Dodaj izvor podataka', 'connect-by-code' ); ?>
			</button>
			<?php if ( '' !== $field['description'] ) : ?>
			<p class="cdc-form-hint"><?php echo esc_html( $field['description'] ); ?></p>
			<?php endif; ?>
			<input type="hidden" name="credentials[<?php echo esc_attr( $slug ); ?>][sources]" value="" data-sources-input>
			<script type="application/json" data-sources-saved><?php echo wp_json_encode( is_array( $saved ) ? $saved : array(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE ); ?></script>
		</div>
		<?php
	}

	/**
	 * @param array<string, string> $options
	 */
	private static function dropdown( string $id, string $name, array $options ): void {
		$first = (string) array_key_first( $options );
		?>
		<input type="hidden" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $first ); ?>">
		<div class="cdc-dropdown" data-source-dropdown="<?php echo esc_attr( $id ); ?>" data-value="<?php echo esc_attr( $first ); ?>">
			<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
				<span class="cdc-dropdown__trigger-text"><?php echo esc_html( (string) ( $options[ $first ] ?? '' ) ); ?></span>
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
			</button>
			<ul class="cdc-dropdown__menu" role="listbox" data-options="<?php echo esc_attr( (string) wp_json_encode( $options ) ); ?>"></ul>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function note( array $field ): void {
		printf(
			'<div class="cdc-form-row full-width cdc-form-note"><strong>%s</strong>%s</div>',
			esc_html( $field['label'] ),
			'' !== $field['description'] ? '<p class="cdc-form-hint">' . esc_html( $field['description'] ) . '</p>' : ''
		);
	}

	private static function text( string $id, string $name, string $type, string $value, bool $required ): void {
		printf(
			'<input type="%s" id="%s" name="%s" class="cdc-form-input" value="%s"%s>',
			esc_attr( $type ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value ),
			$required ? ' data-cbc-required="1"' : ''
		);
	}

	private static function password( string $id, string $name, bool $required, string $value ): void {
		?>
		<div class="cdc-form-input-wrap">
			<input type="password" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-input" value="<?php echo esc_attr( $value ); ?>" autocomplete="<?php echo '' !== $value ? 'off' : 'new-password'; ?>"<?php echo $required ? ' data-cbc-required="1"' : ''; ?>>
			<button type="button" class="cdc-form-input-toggle" aria-label="<?php esc_attr_e( 'Prikaži/sakrij lozinku', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-visibility"></span>
			</button>
		</div>
		<?php
	}

	private static function file( string $id, string $name, string $accept, bool $required, string $stored, string $preview = '' ): void {
		$empty = __( 'Nije odabrana datoteka', 'connect-by-code' );
		$label = '' !== $stored ? $stored : $empty;
		?>
		<div class="cdc-form-file<?php echo '' !== $stored ? ' has-file' : ''; ?>">
			<?php if ( '' !== $preview ) : ?>
			<img class="cdc-form-file__preview" src="<?php echo esc_url( $preview ); ?>" alt="">
			<?php endif; ?>
			<input type="file" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-file-input"<?php echo '' !== $accept ? ' accept="' . esc_attr( $accept ) . '"' : ''; ?><?php echo $required ? ' data-cbc-required="1"' : ''; ?>>
			<label class="cdc-form-file__btn" for="<?php echo esc_attr( $id ); ?>">
				<span class="dashicons dashicons-upload" aria-hidden="true"></span>
				<?php esc_html_e( 'Odaberi datoteku', 'connect-by-code' ); ?>
			</label>
			<span class="cdc-form-file__name" data-empty="<?php echo esc_attr( $empty ); ?>"<?php echo '' !== $stored ? ' data-stored="' . esc_attr( $stored ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></span>
			<button type="button" class="cdc-form-file-remove" hidden
				aria-label="<?php esc_attr_e( 'Ukloni odabranu datoteku', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</div>
		<?php
	}

	/**
	 * A choice as a compact dropdown (source dialog, 2.1.8). The radios stay the value, so the form, the
	 * shown fields and the server read it as before; the dropdown only picks one.
	 *
	 * @param array<string, mixed> $field
	 */
	private static function choice_menu( string $slug, array $field, string $selected ): void {
		$name  = $field['name'];
		$group = 'cbc_' . $slug . '_' . $name;
		$label = (string) ( $field['options'][ $selected ]['label'] ?? '' );

		printf(
			'<span class="cdc-form-label" id="%1$s_label">%2$s</span><div class="cdc-choice-menu" data-toggle-group="%3$s">',
			esc_attr( $group ),
			esc_html( $field['label'] ),
			esc_attr( $name )
		);

		echo '<span class="cdc-choice-menu__radios" hidden>';

		foreach ( $field['options'] as $key => $option ) {
			$key = (string) $key;

			printf(
				'<input type="radio" name="credentials[%1$s][%2$s]" value="%3$s" data-toggle-value="%3$s" data-label="%4$s" id="%5$s"%6$s>',
				esc_attr( $slug ),
				esc_attr( $name ),
				esc_attr( $key ),
				esc_attr( $option['label'] ),
				esc_attr( $group . '_' . $key ),
				checked( $key === $selected, true, false )
			);
		}

		echo '</span>';
		?>
		<div class="cdc-dropdown" data-choice-menu="<?php echo esc_attr( $name ); ?>" data-value="<?php echo esc_attr( $selected ); ?>">
			<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false" aria-labelledby="<?php echo esc_attr( $group ); ?>_label">
				<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $label ); ?></span>
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
			</button>
			<ul class="cdc-dropdown__menu" role="listbox">
				<?php foreach ( $field['options'] as $key => $option ) : ?>
				<li class="cdc-dropdown__option<?php echo (string) $key === $selected ? ' is-selected' : ''; ?>" role="option" data-value="<?php echo esc_attr( (string) $key ); ?>" aria-selected="<?php echo (string) $key === $selected ? 'true' : 'false'; ?>">
					<span class="dashicons <?php echo esc_attr( '' !== $option['icon'] ? $option['icon'] : 'dashicons-admin-network' ); ?>" aria-hidden="true"></span>
					<?php echo esc_html( $option['label'] ); ?>
				</li>
				<?php endforeach; ?>
			</ul>
		</div>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function choice( string $slug, array $field, string $selected ): void {
		$name  = $field['name'];
		$group = 'cbc_' . $slug . '_' . $name;

		printf(
			'<span class="cdc-form-label">%s</span><div class="cdc-choice-group cdc-supplier-grid" data-toggle-group="%s">',
			esc_html( $field['label'] ),
			esc_attr( $name )
		);

		foreach ( $field['options'] as $key => $option ) {
			$key     = (string) $key;
			$checked = $key === $selected;
			$icon    = '' !== $option['icon'] ? $option['icon'] : 'dashicons-admin-network';
			?>
			<label class="cdc-choice cdc-supplier-card<?php echo $checked ? ' is-selected' : ''; ?>">
				<input type="radio" name="credentials[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $name ); ?>]"
					value="<?php echo esc_attr( $key ); ?>" <?php checked( $checked ); ?>
					data-toggle-value="<?php echo esc_attr( $key ); ?>"
					id="<?php echo esc_attr( $group . '_' . $key ); ?>">
				<div class="cdc-supplier-card__inner">
					<div class="cdc-supplier-card__logo">
						<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
					</div>
					<strong class="cdc-supplier-card__name"><?php echo esc_html( $option['label'] ); ?></strong>
					<?php if ( '' !== $option['type'] ) : ?>
						<span class="cdc-supplier-card__type"><?php echo esc_html( $option['type'] ); ?></span>
					<?php endif; ?>
					<?php if ( $option['features'] ) : ?>
						<ul class="cdc-supplier-card__features">
							<?php foreach ( $option['features'] as $feature ) : ?>
								<li>
									<span class="dashicons <?php echo esc_attr( $feature['icon'] ); ?>"></span>
									<?php echo esc_html( $feature['text'] ); ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			</label>
			<?php
		}

		echo '</div>';
	}
}
