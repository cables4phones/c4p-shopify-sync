<?php
/**
 * C4P MobileSentrix -> Shopify Sync
 *
 * Cron (every 10 minutes):   php /path/to/c4p-shopify-sync/sync.php
 * Start a full run now:      php sync.php full
 * Stock/price-only run now:  php sync.php light
 * Tidy names/links/menu now: php sync.php organise
 * Show progress:             php sync.php status
 * Check both connections:    php sync.php test
 * Web cron (if no CLI cron): https://your-site/c4p-shopify-sync/sync.php?key=CRON_KEY
 */
require __DIR__ . '/bootstrap.php';

$cmd = '';
if ( PHP_SAPI === 'cli' ) {
	$cmd = isset( $argv[1] ) ? strtolower( $argv[1] ) : '';
} else {
	$key = isset( $_GET['key'] ) ? (string) $_GET['key'] : '';
	if ( '' === (string) $c4p_cfg['cron_key'] || ! hash_equals( (string) $c4p_cfg['cron_key'], $key ) ) {
		http_response_code( 403 );
		exit( 'Forbidden' );
	}
	header( 'Content-Type: text/plain; charset=utf-8' );
	ignore_user_abort( true );
	$cmd = isset( $_GET['do'] ) ? strtolower( (string) $_GET['do'] ) : '';
}
@set_time_limit( (int) $c4p_cfg['max_seconds'] + 120 ); // phpcs:ignore

$engine = new C4P_Engine( $c4p_cfg, $c4p_data );

if ( 'status' === $cmd ) {
	echo $engine->status(); // phpcs:ignore
	exit;
}
if ( 'test' === $cmd ) {
	$ok = true;
	try {
		$sh = new C4P_Shopify( $c4p_cfg, $c4p_data );
		$d  = $sh->gql( '{ shop { name } locations(first: 1) { nodes { name } } }' );
		echo 'Shopify OK: ' . $d['shop']['name'] . ' (stock location: ' . $d['locations']['nodes'][0]['name'] . ")\n"; // phpcs:ignore
	} catch ( Throwable $e ) {
		$ok = false;
		echo 'Shopify FAILED: ' . $e->getMessage() . "\n"; // phpcs:ignore
	}
	try {
		$ms  = new C4P_MobileSentrix( $c4p_cfg, $c4p_data );
		$res = $ms->get( 'categories' );
		echo 'MobileSentrix OK: ' . count( (array) $res ) . " top-level categories\n"; // phpcs:ignore
		// A few products, to show the download works (nothing is changed in Shopify).
		$rules = new C4P_Rules( $c4p_cfg );
		list( $recs, $info ) = C4P_MobileSentrix::split_records( $ms->get( 'products', array( 'limit' => 5, 'page' => 1, 'pageinfo' => 1 ) ) );
		echo 'MobileSentrix products available: ' . ( isset( $info['total_pages'] ) ? '~' . ( (int) $info['total_pages'] * 5 ) : '?' ) . "\n"; // phpcs:ignore
		foreach ( $recs as $r ) {
			printf( // phpcs:ignore
				"  - %s | %s | your cost £%s -> sell £%s | stock %s\n",
				isset( $r['sku'] ) ? $r['sku'] : '?',
				isset( $r['name'] ) ? $r['name'] : '?',
				number_format( $rules->source_cost( $r ), 2 ),
				(string) $rules->compute_price( $r ),
				var_export( $rules->stock_qty( $r ), true )
			);
		}
	} catch ( Throwable $e ) {
		$ok = false;
		echo 'MobileSentrix FAILED: ' . $e->getMessage() . "\n"; // phpcs:ignore
	}
	exit( $ok ? 0 : 1 );
}
$engine->run( in_array( $cmd, array( 'full', 'light', 'organise' ), true ) ? $cmd : '' );
echo $engine->status(); // phpcs:ignore
