<?php
/**
 * Turns a supplier's declarative credential fields into wizard markup.
 *
 * Reuses the existing .cdc-form-* classes so generated fields look identical to
 * the hand-written ones.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Suppliers\Supplier_Interface;

defined( 'ABSPATH' ) || exit;

class Credential_Renderer {

	/**
	 * Render every field for one supplier.
	 *
	 * @param array<string, mixed> $values Existing values when editing.
	 */
	public static function render( Supplier_Interface $supplier, array $values = array() ): void {
		$slug = $supplier->id();

		foreach ( $supplier->credential_fields() as $field ) {
			self::field( $slug, $field, $values );
		}
	}

	/**
	 * @param array<string, mixed> $field
	 * @param array<string, mixed> $values
	 */
	private static function field( string $slug, array $field, array $values ): void {
		$name = (string) ( $field['name'] ?? '' );

		if ( '' === $name ) {
			return;
		}

		$type = (string) ( $field['type'] ?? 'text' );

		if ( 'note' === $type ) {
			self::note( $field );
			return;
		}

		$input_id  = 'cbc_' . $slug . '_' . $name;
		$input_nm  = 'credentials[' . $slug . '][' . $name . ']';
		$required  = ! empty( $field['required'] );
		$advanced  = ! empty( $field['advanced'] );
		$show_when = (string) ( $field['show_when'] ?? '' );
		$value     = (string) ( $values[ $name ] ?? ( $field['default'] ?? '' ) );

		$classes = array( 'cdc-form-row' );

		if ( in_array( $type, array( 'url', 'choice' ), true ) ) {
			$classes[] = 'full-width';
		}

		if ( $advanced ) {
			$classes[] = 'is-advanced';
		}

		printf(
			'<div class="%s"%s>',
			esc_attr( implode( ' ', $classes ) ),
			'' !== $show_when ? ' data-show-when="' . esc_attr( $show_when ) . '"' : ''
		);

		if ( 'choice' !== $type ) {
			printf(
				'<label class="cdc-form-label" for="%s">%s%s</label>',
				esc_attr( $input_id ),
				esc_html( (string) ( $field['label'] ?? $name ) ),
				$required ? ' <span class="cdc-required">*</span>' : ''
			);
		}

		switch ( $type ) {
			case 'password':
				self::password( $input_id, $input_nm, $value, $required );
				break;

			case 'file':
				self::file( $input_id, $input_nm, $field, ! empty( $values[ $name ] ) );
				break;

			case 'choice':
				self::choice( $slug, $name, $field, $value );
				break;

			default:
				self::text( $input_id, $input_nm, $type, $value, $required );
				break;
		}

		if ( ! empty( $field['description'] ) ) {
			printf( '<p class="cdc-form-hint">%s</p>', esc_html( (string) $field['description'] ) );
		}

		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function note( array $field ): void {
		printf(
			'<div class="cdc-form-row full-width cdc-form-note"><strong>%s</strong>%s</div>',
			esc_html( (string) ( $field['label'] ?? '' ) ),
			! empty( $field['description'] )
				? '<p class="cdc-form-hint">' . esc_html( (string) $field['description'] ) . '</p>'
				: ''
		);
	}

	private static function text( string $id, string $name, string $type, string $value, bool $required ): void {
		printf(
			'<input type="%s" id="%s" name="%s" class="cdc-form-input" value="%s"%s>',
			esc_attr( in_array( $type, array( 'url', 'number', 'text' ), true ) ? $type : 'text' ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value ),
			$required ? ' data-cbc-required="1"' : ''
		);
	}

	private static function password( string $id, string $name, string $value, bool $required ): void {
		?>
		<div class="cdc-form-input-wrap">
			<input type="password" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-input" value="<?php echo esc_attr( $value ); ?>"
				autocomplete="new-password"<?php echo $required ? ' data-cbc-required="1"' : ''; ?>>
			<button type="button" class="cdc-form-input-toggle" aria-label="<?php esc_attr_e( 'Prikaži/sakrij lozinku', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-visibility"></span>
			</button>
		</div>
		<?php
	}

	/**
	 * File inputs post as base64 through the wizard, so the raw file never
	 * needs a separate upload round trip.
	 *
	 * @param array<string, mixed> $field
	 */
	private static function file( string $id, string $name, array $field, bool $stored ): void {
		$empty = __( 'Nije odabrana datoteka', 'connect-by-code' );
		?>
		<div class="cdc-form-file<?php echo $stored ? ' is-stored' : ''; ?>">
			<input type="file" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>"
				class="cdc-form-file-input"
				<?php echo ! empty( $field['accept'] ) ? 'accept="' . esc_attr( (string) $field['accept'] ) . '"' : ''; ?>>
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
		<?php if ( $stored ) : ?>
			<p class="cdc-form-hint is-stored">
				<span class="dashicons dashicons-yes"></span>
				<?php esc_html_e( 'Datoteka je već spremljena — učitaj novu samo ako je mijenjaš.', 'connect-by-code' ); ?>
			</p>
		<?php endif;
	}

	/**
	 * @param array<string, mixed> $field
	 */
	private static function choice( string $slug, string $name, array $field, string $value ): void {
		$options = (array) ( $field['options'] ?? array() );
		$group   = 'cbc_' . $slug . '_' . $name;

		printf(
			'<span class="cdc-form-label">%s</span><div class="cdc-choice-group cdc-supplier-grid" data-toggle-group="%s">',
			esc_html( (string) ( $field['label'] ?? $name ) ),
			esc_attr( $name )
		);

		foreach ( $options as $key => $option ) {
			$key      = (string) $key;
			$checked  = $key === $value;
			$icon     = (string) ( $option['icon'] ?? 'dashicons-admin-network' );
			$type     = (string) ( $option['type'] ?? ( $option['text'] ?? '' ) );
			$features = (array) ( $option['features'] ?? array() );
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
					<strong class="cdc-supplier-card__name"><?php echo esc_html( (string) ( $option['label'] ?? $key ) ); ?></strong>
					<?php if ( '' !== $type ) : ?>
						<span class="cdc-supplier-card__type"><?php echo esc_html( $type ); ?></span>
					<?php endif; ?>
					<?php if ( $features ) : ?>
						<ul class="cdc-supplier-card__features">
							<?php foreach ( $features as $feature ) : ?>
								<li>
									<span class="dashicons <?php echo esc_attr( (string) ( $feature['icon'] ?? 'dashicons-yes' ) ); ?>"></span>
									<?php echo esc_html( (string) ( $feature['text'] ?? '' ) ); ?>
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
