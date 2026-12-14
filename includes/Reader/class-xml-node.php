<?php
/**
 * One XML record: a DOM element expanded from the stream, plus the attributes of the elements
 * above it (e.g. /items/@baseURLForPictures).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Xml_Node implements Node_Interface {

	/**
	 * @param \DOMElement           $element The record.
	 * @param array<string, string> $above   Attributes above the record by absolute path.
	 */
	public function __construct( private \DOMElement $element, private array $above = array() ) {}

	public function values( string $path ): array {
		if ( 0 === strpos( $path, '/' ) ) {
			$value = trim( $this->above[ $path ] ?? '' );

			return '' === $value ? array() : array( $value );
		}

		$parsed = Path::parse( $path );
		$values = array();

		foreach ( $this->select( array( $this->element ), $parsed['steps'] ) as $element ) {
			$value = '' === $parsed['attr'] ? $element->textContent : $element->getAttribute( $parsed['attr'] );
			$value = trim( $value );

			if ( '' !== $value ) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/** @return string[] The paths of the attributes above the record (data of the whole feed: /items/@baseURLForPictures). */
	public function above(): array {
		return array_keys( $this->above );
	}

	public function has( string $path ): bool {
		if ( 0 === strpos( $path, '/' ) ) {
			return array_key_exists( $path, $this->above );
		}

		$parsed = Path::parse( $path );

		foreach ( $this->select( array( $this->element ), $parsed['steps'] ) as $element ) {
			if ( '' === $parsed['attr'] || $element->hasAttribute( $parsed['attr'] ) ) {
				return true;
			}
		}

		return false;
	}

	public function pairs( string $path, string $name, string $value = '.' ): array {
		$pairs = array();

		foreach ( $this->select( array( $this->element ), Path::parse( $path )['steps'] ) as $element ) {
			$node = new self( $element );
			$key  = $node->values( $name )[0] ?? '';

			if ( '' !== $key ) {
				$pairs[ $key ] ??= array();
				array_push( $pairs[ $key ], ...$node->values( $value ) );
			}
		}

		return $pairs;
	}

	public function leaves(): array {
		$leaves = array();

		foreach ( $this->element->attributes as $attr ) {
			$leaves[] = array(
				'path'  => '@' . $attr->name,
				'attrs' => array(),
				'text'  => trim( $attr->value ),
			);
		}

		$this->walk( $this->element, '', $leaves );

		return $leaves;
	}

	/**
	 * @param \DOMElement[] $elements Where to start.
	 * @param array         $steps    Parsed steps.
	 * @return \DOMElement[]
	 */
	private function select( array $elements, array $steps ): array {
		foreach ( $steps as $step ) {
			$next = array();

			foreach ( $elements as $element ) {
				foreach ( $element->childNodes as $child ) {
					if ( $child instanceof \DOMElement && Path::matches( $step, $child->localName ) && ( '' === $step['attr'] || $child->getAttribute( $step['attr'] ) === $step['eq'] ) ) {
						$next[] = $child;
					}
				}
			}

			$elements = $next;
		}

		return $elements;
	}

	private function walk( \DOMElement $element, string $prefix, array &$leaves ): void {
		foreach ( $element->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}

			$path  = $prefix . Path::generalize( $child->localName );
			$attrs = array();

			foreach ( $child->attributes as $attr ) {
				$attrs[ $attr->name ] = trim( $attr->value );
			}

			$has_children = false;

			foreach ( $child->childNodes as $grandchild ) {
				if ( $grandchild instanceof \DOMElement ) {
					$has_children = true;
					break;
				}
			}

			if ( $has_children ) {
				$this->walk( $child, $path . '/', $leaves );
			}

			if ( ! $has_children || $attrs ) {
				$leaves[] = array(
					'path'  => $path,
					'attrs' => $attrs,
					'text'  => $has_children ? '' : trim( $child->textContent ),
				);
			}
		}
	}
}
