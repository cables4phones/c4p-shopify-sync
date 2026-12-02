<?php
/** Loads settings and code. Settings come from config.php, or from environment variables (GitHub Actions secrets). */
$c4p_cfg = require __DIR__ . '/config.sample.php';
if ( is_file( __DIR__ . '/config.php' ) ) {
	$c4p_cfg = array_merge( $c4p_cfg, require __DIR__ . '/config.php' );
}
$c4p_env = array(
	'shopify_shop'           => 'SHOPIFY_SHOP',
	'shopify_client_id'      => 'SHOPIFY_CLIENT_ID',
	'shopify_client_secret'  => 'SHOPIFY_CLIENT_SECRET',
	'shopify_access_token'   => 'SHOPIFY_ACCESS_TOKEN',
	'ms_consumer_name'       => 'MS_CONSUMER_NAME',
	'ms_consumer_key'        => 'MS_CONSUMER_KEY',
	'ms_consumer_secret'     => 'MS_CONSUMER_SECRET',
	'ms_access_token'        => 'MS_ACCESS_TOKEN',
	'ms_access_token_secret' => 'MS_ACCESS_TOKEN_SECRET',
	'max_seconds'            => 'C4P_MAX_SECONDS',
);
foreach ( $c4p_env as $k => $env ) {
	$v = getenv( $env );
	if ( false !== $v && '' !== trim( $v ) ) {
		$c4p_cfg[ $k ] = 'max_seconds' === $k ? (int) $v : trim( $v );
	}
}
require __DIR__ . '/lib/rules.php';
require __DIR__ . '/lib/clients.php';
require __DIR__ . '/lib/engine.php';
$c4p_data = __DIR__ . '/data';
if ( ! is_dir( $c4p_data ) ) {
	mkdir( $c4p_data, 0700, true );
}
date_default_timezone_set( 'UTC' );
