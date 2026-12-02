<?php
/**
 * One-time MobileSentrix sign-in (same as the "Authorise" button in the WordPress plugin).
 * Open this page in your browser, sign in to MobileSentrix, and you are sent back here.
 * Protected by the cron_key: open authorize.php?key=CRON_KEY
 */
require __DIR__ . '/bootstrap.php';
header( 'Content-Type: text/html; charset=utf-8' );
session_start();
$key = isset( $_GET['key'] ) ? (string) $_GET['key'] : '';
$ms  = new C4P_MobileSentrix( $c4p_cfg, $c4p_data );

if ( isset( $_GET['oauth_token'], $_GET['oauth_verifier'] ) ) {
	if ( empty( $_SESSION['c4p_auth'] ) ) {
		http_response_code( 403 );
		exit( 'Start from authorize.php?key=... first.' );
	}
	unset( $_SESSION['c4p_auth'] );
	try {
		$ms->finish_authorize( (string) $_GET['oauth_token'], (string) $_GET['oauth_verifier'] );
		exit( '<p>Connected to MobileSentrix. You can close this page. The sync will use this connection from now on.</p>' );
	} catch ( Throwable $e ) {
		exit( '<p>MobileSentrix sign-in failed: ' . htmlspecialchars( $e->getMessage() ) . '</p>' );
	}
}
if ( '' === (string) $c4p_cfg['cron_key'] || ! hash_equals( (string) $c4p_cfg['cron_key'], $key ) ) {
	http_response_code( 403 );
	exit( 'Forbidden' );
}
if ( empty( $c4p_cfg['ms_consumer_key'] ) || empty( $c4p_cfg['ms_consumer_secret'] ) || empty( $c4p_cfg['ms_consumer_name'] ) ) {
	exit( '<p>Fill in the MobileSentrix consumer name, key and secret in config.php first.</p>' );
}
$_SESSION['c4p_auth'] = 1;
header( 'Location: ' . $ms->authorize_url() );
