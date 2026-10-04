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
	 * @param array<string, mixed> $supplier One entry from Suppliers::all().
	 */
	public static function render( array $supplier ): void {
		foreach ( $supplier['fields'] as $field ) {
			self::field( $supplier['id'], $field );
		}
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function field( string $slug, array $field ): void {
		$name = $field['name'];
		$type = $field['type'];

		if ( 'note' === $type ) {
			self::note( $field );
			return;
		}

		$input_id = 'cbc_' . $slug . '_' . $name;
		$input_nm = 'credentials[' . $slug . '][' . $name . ']';
		$required = $field['required'];
		$classes  = array( 'cdc-form-row' );

		if ( in_array( $type, array( 'url', 'choice' ), true ) || ( in_array( $slug, array( 'also', 'asbis' ), true ) && 'link' === $name ) ) {
			$classes[] = 'full-width';
		}

		if ( 'also' === $slug && in_array( $name, array( 'sftp_user', 'sftp_password', 'sci' ), true ) ) {
			$classes[] = 'is-third';
		}

		printf(
			'<div class="%s"%s>',
			esc_attr( implode( ' ', $classes ) ),
			'' !== $field['show_when'] ? ' data-show-when="' . esc_attr( $field['show_when'] ) . '"' : ''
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
				self::password( $input_id, $input_nm, $required );
				break;

			case 'file':
				self::file( $input_id, $input_nm, $field['accept'], $required );
				break;

			case 'choice':
				self::choice( $slug, $field );
				break;

			default:
				self::text( $input_id, $input_nm, $type, $field['default'], $required );
				break;
		}

		if ( '' !== $field['description'] ) {
			printf( '<p class="cdc-form-hint">%s</p>', esc_html( $field['description'] ) );
		}

		echo '</div>';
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

	private static function password( string $id, string $name, bool $required ): void {
		?>
		<div class="cdc-form-input-wrap">
			<input type="password" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-input" value="" autocomplete="new-password"<?php echo $required ? ' data-cbc-required="1"' : ''; ?>>
			<button type="button" class="cdc-form-input-toggle" aria-label="<?php esc_attr_e( 'Prikaži/sakrij lozinku', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-visibility"></span>
			</button>
		</div>
		<?php
	}

	private static function file( string $id, string $name, string $accept, bool $required ): void {
		$empty = __( 'Nije odabrana datoteka', 'connect-by-code' );
		?>
		<div class="cdc-form-file">
			<input type="file" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-file-input"<?php echo '' !== $accept ? ' accept="' . esc_attr( $accept ) . '"' : ''; ?><?php echo $required ? ' data-cbc-required="1"' : ''; ?>>
			<label class="cdc-form-file__btn" for="<?php echo esc_attr( $id ); ?>">
				<span class="dashicons dashicons-upload" aria-hidden="true"></span>
				<?php esc_html_e( 'Odaberi datoteku', 'connect-by-code' ); ?>
			</label>
			<span class="cdc-form-file__name" data-empty="<?php echo esc_attr( $empty ); ?>"><?php echo esc_html( $empty ); ?></span>
			<button type="button" class="cdc-form-file-remove" hidden
				aria-label="<?php esc_attr_e( 'Ukloni odabranu datoteku', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function choice( string $slug, array $field ): void {
		$name  = $field['name'];
		$group = 'cbc_' . $slug . '_' . $name;

		printf(
			'<span class="cdc-form-label">%s</span><div class="cdc-choice-group cdc-supplier-grid" data-toggle-group="%s">',
			esc_html( $field['label'] ),
			esc_attr( $name )
		);

		foreach ( $field['options'] as $key => $option ) {
			$key     = (string) $key;
			$checked = $key === $field['default'];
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
