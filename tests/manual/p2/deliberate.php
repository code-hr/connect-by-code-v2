<?php
/**
 * Differences from the original Hub (a6c273c) that later steps of 2.1.0 made on purpose (MASTER PLAN), shared by
 * the P2 and P3 comparisons. Everything else must stay equal; what is taken out is counted and printed.
 *
 *  - R09: every catalog row carries offer_at (µs of the price data), so an older price pass or a late catalog never
 *    overwrites newer prices in WooCommerce. Only the local side has it; it must be an integer (or null).
 *  - R04/R04b/R04d/R10: the catalog's field list shows every real source field (label = source path, source, link,
 *    rule) plus the list of sources; per-resolution image keys (image_main, image_small) were added; the sample of
 *    a field is the first value the streaming read saw (field registry), not one product the Hub picked. Each
 *    field the Hub listed must still be there under the same key with the same suggested target.
 *  - R15 (Field_Names) suggests a target where the Hub suggested none (MSAN availability → stock, own suppliers'
 *    fields by name and value); a target the Hub suggested must stay the same.
 *  - R08b: the suggestion for the list of images is "Slika proizvoda" + "Galerija proizvoda" (image + gallery)
 *    instead of the old "Slike" (images), which stays valid for saved mappings (the P3 scenario saves the Hub's).
 *  - R08b: changes read from the shop's own SKUs (fit) mark a product the supplier moved out of the chosen
 *    categories as excluded (the same as a full pass says of it), where the Hub sent the whole item.
 *  - R04/R04b: an own supplier's probe also lists nested source fields under registry keys (f + 12 hex), beside
 *    the Hub's keys; the Hub's keys and their preview values stay.
 *  - R04d: saving an own supplier's settings queues its identity job (custom_identity, in parts) where the Hub
 *    applied the identity inside the request.
 *  - R13: the first connection to an own SFTP server sends no login until the shop confirms the server's key (a
 *    repeated "Testiraj vezu" within 15 min); wrong credentials on a first connection are never sent (host_key,
 *    where the Hub sent them and got "rejected").
 *  - R10: only mapped photos; ASBIS "image" is the gallery (Images/Image) and no longer falls back to the main
 *    Image when the gallery is empty (that one is image_main): such ASBIS items have no images where the Hub had one.
 *    ALSO "image" is the catalog's image; the CNET gallery is its own key (gallery), where the Hub's image list
 *    was the CNET gallery whenever CNET had one.
 *  - R04: a JSON array of several values is a list (own JSON supplier's "images"), where the Hub gave none.
 *  - R04g: the catalog answer tells the state of the per-item source's fields (item_fields).
 *  - 2.1.2: a connection tells until when it waits for the supplier (waiting_until) and carries the technical line
 *    apart from its message (detail).
 *  - 2.1.3: a manually paused connection keeps its catalog prepared and readable (pause stops only the shop's
 *    writes), where the Hub answered 403 paused.
 *  - Key order inside an item's fields (an object the shop reads by name).
 */

/**
 * @return array{0: mixed, 1: mixed} The Hub's and the local answer, each in the shape both can be compared in.
 */
function cbc_p2_deliberate( $hub, $local, array &$noted, string $label = '' ) {
	if ( ! is_array( $hub ) || ! is_array( $local ) ) {
		return array( $hub, $local );
	}

	$count = static function ( string $what ) use ( &$noted ): void {
		$noted[ $what ] = ( $noted[ $what ] ?? 0 ) + 1;
	};

	if ( array_key_exists( 'item_fields', $local ) && ! array_key_exists( 'item_fields', $hub ) ) {
		unset( $local['item_fields'] );
		$count( 'item_fields' );
	}

	$rows = isset( $local['connections'] ) && is_array( $local['connections'] ) ? array_keys( $local['connections'] ) : array();

	foreach ( array_merge( array( null ), $rows ) as $at ) {
		$row  = null === $at ? ( $local['connection'] ?? null ) : $local['connections'][ $at ];
		$them = null === $at ? ( $hub['connection'] ?? null ) : ( $hub['connections'][ $at ] ?? null );

		if ( ! is_array( $row ) || ! is_array( $them ) ) {
			continue;
		}

		foreach ( array( 'waiting_until', 'detail' ) as $key ) {
			if ( array_key_exists( $key, $row ) && ! array_key_exists( $key, $them ) ) {
				unset( $row[ $key ] );
				$count( 'waiting' );
			}
		}

		if ( null === $at ) {
			$local['connection'] = $row;
		} else {
			$local['connections'][ $at ] = $row;
		}
	}

	if ( isset( $local['items'] ) && is_array( $local['items'] ) ) {
		foreach ( $local['items'] as $i => $row ) {
			$theirs = (array) ( $hub['items'][ $i ] ?? array() );

			if ( array( 'sku' => $theirs['sku'] ?? null, 'part' => 'excluded' ) === $row && isset( $theirs['fields'], $theirs['category'] ) ) {
				$hub['items'][ $i ] = $row;
				$count( 'excluded' );
				continue;
			}

			if ( is_array( $row ) && array_key_exists( 'offer_at', $row ) && ! array_key_exists( 'offer_at', $theirs ) && ( null === $row['offer_at'] || is_int( $row['offer_at'] ) ) ) {
				unset( $local['items'][ $i ]['offer_at'] );
				$count( 'offer_at' );
			}

			$urls = static fn ( $list ): array => is_array( $list ) ? array_column( $list, 'url' ) : array( 'x' );

			if ( str_starts_with( $label, 'asbis:' ) && array() === ( $row['images'] ?? null ) && array() !== $urls( $theirs['images'] ?? null ) ) {
				$hub['items'][ $i ]['images'] = array();
				$count( 'image_main' );
			}

			if ( str_starts_with( $label, 'also:' ) && $urls( $row['images'] ?? null ) !== $urls( $theirs['images'] ?? null ) && array() !== $urls( $theirs['images'] ?? null ) && ! in_array( 'x', $urls( $row['images'] ?? null ), true ) ) {
				$hub['items'][ $i ]['images'] = $row['images'];
				$count( 'cnet' );
			}

			if ( str_starts_with( $label, 'custom json:' ) && array() === ( $theirs['images'] ?? null ) && array() !== $urls( $row['images'] ?? null ) && ! in_array( '', $urls( $row['images'] ), true ) ) {
				$local['items'][ $i ]['images'] = array();
				$count( 'list' );
			}

			if ( isset( $local['items'][ $i ]['fields'], $hub['items'][ $i ]['fields'] ) && is_array( $local['items'][ $i ]['fields'] ) && is_array( $hub['items'][ $i ]['fields'] ) ) {
				ksort( $local['items'][ $i ]['fields'] );
				ksort( $hub['items'][ $i ]['fields'] );
			}
		}
	}

	if ( isset( $hub['fields'], $local['fields'] ) && is_array( $hub['fields'] ) && is_array( $local['fields'] ) && isset( $local['fields'][0]['source'] ) ) {
		$mine = array();

		foreach ( $local['fields'] as $field ) {
			$target = $field['target'] ?? '';
			$mine[ (string) ( $field['key'] ?? '' ) ] = array( 'image', 'gallery' ) === $target ? 'images' : $target;
		}

		$theirs = array();
		$same   = array();

		foreach ( $hub['fields'] as $field ) {
			$key            = (string) ( $field['key'] ?? '' );
			$theirs[ $key ] = $field['target'] ?? '';
			$same[ $key ]   = $mine[ $key ] ?? 'nema';

			if ( '' === $theirs[ $key ] && is_string( $same[ $key ] ) && '' !== $same[ $key ] && 'nema' !== $same[ $key ] ) {
				$same[ $key ] = '';
				$count( 'suggested' );
			}
		}

		$hub['fields']   = $theirs;
		$local['fields'] = $same;
		$count( 'fields' );

		if ( isset( $local['sources'] ) && ! isset( $hub['sources'] ) ) {
			unset( $local['sources'] );
		}
	}

	if ( isset( $hub['rounds'], $local['rounds'] ) && is_array( $local['rounds'] ) ) {
		$rounds = array();

		foreach ( $local['rounds'] as $round ) {
			$kept = array_values( array_diff( (array) $round, array( 'custom_identity' ) ) );

			if ( count( $kept ) !== count( (array) $round ) ) {
				$count( 'identity' );
			}

			if ( array() !== $kept ) {
				$rounds[] = $kept;
			}
		}

		$local['rounds'] = $rounds;
	}

	if ( 'paused' === ( $hub['error'][1] ?? '' ) && ! isset( $local['error'] ) && str_ends_with( $label, 'dok je pauziran' ) ) {
		$local = $hub;
		$count( 'pause' );
	}

	if ( 'rejected' === ( $hub['connection']['error'] ?? '' ) && 'host_key' === ( $local['connection']['error'] ?? '' ) && str_contains( (string) ( $local['connection']['message'] ?? '' ), 'Pristupni podaci nisu poslani' ) ) {
		$local['connection']['error']   = 'rejected';
		$local['connection']['message'] = $hub['connection']['message'];
		$count( 'host_key' );
	}

	cbc_p2_probes( $hub, $local, $count );

	return array( $hub, $local );
}

/**
 * Registry keys (f + 12 hex) the Hub never listed, out of every probe in the answer (R04/R04b).
 */
function cbc_p2_probes( &$hub, &$local, callable $count ): void {
	if ( ! is_array( $hub ) || ! is_array( $local ) ) {
		return;
	}

	if ( isset( $hub['probe']['keys'], $local['probe']['keys'] ) && is_array( $hub['probe']['keys'] ) && is_array( $local['probe']['keys'] ) ) {
		$known  = $hub['probe']['keys'];
		$extra  = static fn ( $key ): bool => is_string( $key ) && 1 === preg_match( '/^f[0-9a-f]{12}$/', $key ) && ! in_array( $key, $known, true );
		$before = count( $local['probe']['keys'] );

		$local['probe']['keys'] = array_values( array_filter( $local['probe']['keys'], static fn ( $key ): bool => ! $extra( $key ) ) );

		if ( isset( $local['probe']['preview'] ) && is_array( $local['probe']['preview'] ) ) {
			$local['probe']['preview'] = array_values( array_filter( $local['probe']['preview'], static fn ( $row ): bool => ! $extra( $row['key'] ?? null ) ) );
		}

		if ( count( $local['probe']['keys'] ) !== $before ) {
			$count( 'probe' );
		}
	}

	foreach ( $local as $k => &$value ) {
		if ( is_array( $value ) && isset( $hub[ $k ] ) && is_array( $hub[ $k ] ) ) {
			cbc_p2_probes( $hub[ $k ], $value, $count );
		}
	}
}

function cbc_p2_deliberate_note( array $noted ): string {
	return sprintf(
		'namjerne razlike 2.1.0: offer_at %d (R09), popis polja %d (R04/R04b/R10), novi prijedlog %d (R15), excluded %d (R08b), registarski ključevi probe %d (R04), custom_identity %d (R04d), prvi SFTP ključ %d (R13), ASBIS bez zamjene glavnom slikom %d (R10), ALSO slika kataloga bez CNET galerije %d (R10), JSON popis slika %d (R04), čitanje pauzirane veze %d (2.1.3)',
		$noted['offer_at'] ?? 0,
		$noted['fields'] ?? 0,
		$noted['suggested'] ?? 0,
		$noted['excluded'] ?? 0,
		$noted['probe'] ?? 0,
		$noted['identity'] ?? 0,
		$noted['host_key'] ?? 0,
		$noted['image_main'] ?? 0,
		$noted['cnet'] ?? 0,
		$noted['list'] ?? 0,
		$noted['pause'] ?? 0
	);
}
