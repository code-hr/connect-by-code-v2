<?php
/**
 * Turns a supplier stock signal into instock or outofstock.
 *
 * A real quantity is compared with the merchant's minimum. A code is only what a saved rule says.
 * Zero, false, null, an empty value and an unknown code stay distinct. Unknown is not outofstock.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

defined( 'ABSPATH' ) || exit;

class Availability {

	public const IN = 'instock';

	public const OUT = 'outofstock';

	/**
	 * @param array<string, mixed>|null                                                                 $stock
	 * @param array{mode?: string, minimum?: int, rules?: list<array{value?: string, status?: string}>} $config
	 */
	public static function status( ?array $stock, array $config ): ?string {
		if ( null === $stock || empty( $stock['known'] ) ) {
			return null;
		}

		if ( 'codes' === ( $config['mode'] ?? 'quantity' ) ) {
			$signal = self::signal( $stock );

			if ( null === $signal ) {
				return null;
			}

			foreach ( is_array( $config['rules'] ?? null ) ? $config['rules'] : array() as $rule ) {
				if ( ! is_array( $rule ) || ! self::same( (string) ( $rule['value'] ?? '' ), $signal ) ) {
					continue;
				}

				return self::IN === ( $rule['status'] ?? '' ) ? self::IN : self::OUT;
			}

			return null;
		}

		if ( is_numeric( $stock['quantity'] ?? null ) ) {
			$minimum = max( 0, (int) ( $config['minimum'] ?? 1 ) );

			return (float) $stock['quantity'] >= $minimum ? self::IN : self::OUT;
		}

		if ( array_key_exists( 'in_stock', $stock ) ) {
			return ! empty( $stock['in_stock'] ) ? self::IN : self::OUT;
		}

		return null;
	}

	/**
	 * @param array{mode?: string, minimum?: int|string, rules?: mixed} $raw
	 * @return array{mode: string, minimum: int, rules: list<array{value: string, status: string}>}
	 */
	public static function config( array $raw ): array {
		$rules = array();

		foreach ( array_slice( is_array( $raw['rules'] ?? null ) ? $raw['rules'] : array(), 0, 24 ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$value = trim( (string) ( $rule['value'] ?? '' ) );

			if ( '' === $value || strlen( $value ) > 80 ) {
				continue;
			}

			$rules[] = array(
				'value'  => $value,
				'status' => self::IN === ( $rule['status'] ?? '' ) ? self::IN : self::OUT,
			);
		}

		return array(
			'mode'    => 'codes' === ( $raw['mode'] ?? '' ) ? 'codes' : 'quantity',
			'minimum' => max( 0, (int) ( $raw['minimum'] ?? 1 ) ),
			'rules'   => $rules,
		);
	}

	/**
	 * @param array<string, mixed> $stock
	 */
	private static function signal( array $stock ): ?string {
		$signal = trim( (string) ( $stock['signal'] ?? '' ) );

		return '' === $signal ? null : $signal;
	}

	private static function same( string $rule, string $signal ): bool {
		return function_exists( 'mb_strtolower' )
			? mb_strtolower( $rule ) === mb_strtolower( $signal )
			: strtolower( $rule ) === strtolower( $signal );
	}
}
