<?php
/**
 * R06 interruption of a catalog refresh, in three processes: prepare (A back at 30 000 products, then a
 * catalog without 10 of them queued), kill (the queue runs the refresh and the process dies with SIGKILL
 * after its first write of products) and resume (the queue notices the lost job and goes on). Nothing may
 * go missing before the whole catalog was read, and the shop reads nothing of the half-written refresh.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Import;

require __DIR__ . '/lib.php';

$mode = (string) ( $args[0] ?? '' );
$id   = r06_id( R06_A );
$rows = static function ( iterable $numbers, float $add ): Generator {
	foreach ( $numbers as $i ) {
		yield r06_row( 'A', $i, $add );
	}
};
$pending = static fn (): array => as_get_scheduled_actions(
	array(
		'hook'     => 'cbc_hub_catalog_refresh',
		'status'   => ActionScheduler_Store::STATUS_PENDING,
		'per_page' => 5,
	),
	'ids'
);

if ( 'prepare' === $mode ) {
	r06_csv( 'a.csv', $rows( range( 1, 30000 ), 3.0 ) );
	r06_refresh( R06_A );
	r06_sync( R06_A );
	r06_check( 30000 === r06_active( R06_A ) && null === Store::held( R06_A ) && 20 === r06_shop( R06_A )['publish'], 'prekid: A ponovno s 30 000 proizvoda (rast se ne zadržava)', r06_active( R06_A ) . ' / ' . r06_shop_text( r06_shop( R06_A ) ) );

	// With a long description (unmapped) the file is ~60 MB, so the refresh writes in several batches.
	r06_csv(
		'a.csv',
		( static function () use ( $rows ): Generator {
			foreach ( $rows( array_diff( range( 1, 30000 ), range( 21, 30 ) ), 4.0 ) as $row ) {
				yield $row + array( 'opis' => str_repeat( 'Opis proizvoda ' . $row['sifra'] . '. ', 80 ) );
			}
		} )()
	);
	Catalogs::queue( $id );
	r06_check( 1 === count( $pending() ), 'prekid: osvježavanje bez 10 proizvoda zakazano' );
	r06_summary();
}

if ( 'kill' === $mode ) {
	// Each second: once the refresh wrote products of the new catalog (A-00001 at 10 + 1 + 4), the process
	// dies as a host kills it. The hub writes through its own mysqli calls, so a timer looks, not a WP hook.
	pcntl_async_signals( true );
	pcntl_signal(
		SIGALRM,
		static function () use ( $id ): void {
			$written = 15.0 === (float) Db::value( 'SELECT price FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, 'A-00001' ) );

			if ( $written ) {
				echo "killed after the first products were written\n";
				posix_kill( getmypid(), 9 );
			}

			pcntl_alarm( 1 );
		}
	);
	pcntl_alarm( 1 );

	ActionScheduler::runner()->process_action( (int) $pending()[0], 'cbc-r06' );
	echo "not killed\n";
}

if ( 'resume' === $mode ) {
	$catalog = r06_catalog( R06_A );
	$written = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND price = ? + MOD(CAST(SUBSTRING(sku, 3) AS UNSIGNED), 300)', array( $id, 14.0 ) ); // 10 + i % 300 + 4.
	r06_check( $written > 0 && $written < 29990 && 30000 === r06_active( R06_A ) && null !== $catalog['writing_at'] && 'loading' === $catalog['status'], 'prekid: ništa nije nestalo, osvježavanje ostaje označeno u tijeku', 'upisano novih ' . $written . ', aktivno ' . r06_active( R06_A ) . ' / ' . $catalog['status'] . ' / ' . ( null === $catalog['writing_at'] ? 'bez oznake' : 'oznaka' ) );

	// Shops read whole records as they are written (the hub's incremental feed, as_of from the refresh's start),
	// but nothing goes away before the whole catalog was read.
	$before = r06_shop( R06_A );
	r06_sync( R06_A );
	$after = r06_shop( R06_A );
	r06_check( $before['publish'] === $after['publish'] && 0 === $after['draft'], 'prekid: trgovina ništa ne uklanja dok katalog nije cijeli', r06_shop_text( $after ) );

	// The queue finds the job that died in progress (Action Scheduler marks it failed), as it does by itself.
	$lost = (int) as_get_scheduled_actions(
		array(
			'hook'     => 'cbc_hub_catalog_refresh',
			'status'   => ActionScheduler_Store::STATUS_RUNNING,
			'per_page' => 1,
		),
		'ids'
	)[0];
	ActionScheduler::store()->mark_failure( $lost );
	do_action( 'action_scheduler_failed_action', $lost, 300 );
	r06_jobs();

	$catalog = r06_catalog( R06_A );
	$price   = Db::value( 'SELECT price FROM {catalog_products} WHERE connection_id = ? AND sku = ?', array( $id, 'A-30000' ) );
	r06_check( 29990 === r06_active( R06_A ) && 'ready' === $catalog['status'] && null === $catalog['writing_at'] && null === Store::held( R06_A ) && abs( (float) $price - ( 10 + 0 + 4 ) ) < 0.001, 'nastavak: cijeli katalog upisan, 10 legitimno uklonjenih', r06_active( R06_A ) . ' / ' . $catalog['status'] . ' / A-30000 ' . $price );

	r06_sync( R06_A );
	$shop = r06_shop( R06_A );
	r06_check( 20 === $shop['publish'] && 0 === $shop['draft'], 'nastavak: odabrani proizvodi u trgovini ostaju objavljeni', r06_shop_text( $shop ) );
	r06_check( array() === $pending(), 'nastavak: bez zaostalih poslova osvježavanja', (string) count( $pending() ) );
	r06_summary();
}
