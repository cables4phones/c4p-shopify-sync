<?php
/**
 * MobileSentrix REST (OAuth 1.0a PLAINTEXT, as in the WordPress plugin) and Shopify Admin GraphQL clients.
 */

final class C4P_Http {
	/** @return array [status, body, error] */
	public static function request( $method, $url, array $headers = array(), $body = null, $timeout = 60 ) {
		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_TIMEOUT        => $timeout,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_USERAGENT      => 'C4P-Shopify-Sync/1.0',
			)
		);
		if ( null !== $body ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
		}
		$res  = curl_exec( $ch );
		$err  = curl_error( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );
		return array( $code, false === $res ? '' : $res, $err );
	}
}

final class C4P_MobileSentrix {
	private $cfg;
	private $data_dir;

	public function __construct( array $cfg, $data_dir ) {
		$this->cfg      = $cfg;
		$this->data_dir = $data_dir;
	}

	public function base() {
		return rtrim( (string) $this->cfg['ms_base_url'], '/' );
	}

	public function token() {
		if ( ! empty( $this->cfg['ms_access_token'] ) && ! empty( $this->cfg['ms_access_token_secret'] ) ) {
			return array( 'access_token' => $this->cfg['ms_access_token'], 'access_token_secret' => $this->cfg['ms_access_token_secret'] );
		}
		$f = $this->data_dir . '/ms_token.json';
		if ( is_file( $f ) ) {
			$t = json_decode( (string) file_get_contents( $f ), true );
			if ( ! empty( $t['access_token'] ) && ! empty( $t['access_token_secret'] ) ) {
				return $t;
			}
		}
		return null;
	}

	private function auth_header( $token ) {
		$p     = array(
			'oauth_consumer_key'     => (string) $this->cfg['ms_consumer_key'],
			'oauth_token'            => $token['access_token'],
			'oauth_signature_method' => 'PLAINTEXT',
			'oauth_signature'        => rawurlencode( (string) $this->cfg['ms_consumer_secret'] ) . '&' . rawurlencode( $token['access_token_secret'] ),
			'oauth_timestamp'        => (string) time(),
			'oauth_nonce'            => bin2hex( random_bytes( 12 ) ),
			'oauth_version'          => '1.0',
		);
		$parts = array();
		foreach ( $p as $k => $v ) {
			$parts[] = $k . '="' . rawurlencode( $v ) . '"';
		}
		return 'OAuth ' . implode( ', ', $parts );
	}

	/** GET {base}/api/rest/{path}. Returns decoded JSON or throws. */
	public function get( $path, array $query = array() ) {
		$token = $this->token();
		if ( ! $token ) {
			throw new RuntimeException( 'Not connected to MobileSentrix yet: open authorize.php once, or fill in the access token in config.php.' );
		}
		$url = $this->base() . '/api/rest/' . ltrim( $path, '/' );
		if ( $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		for ( $try = 1; $try <= 3; $try++ ) {
			list( $code, $body, $err ) = C4P_Http::request( 'GET', $url, array( 'Authorization: ' . $this->auth_header( $token ), 'Accept: application/json' ) );
			if ( $code >= 200 && $code < 300 ) {
				$json = json_decode( $body, true );
				if ( null === $json && JSON_ERROR_NONE !== json_last_error() ) {
					throw new RuntimeException( 'MobileSentrix sent back something that is not JSON.' );
				}
				return $json;
			}
			if ( $code >= 400 && $code < 500 && 429 !== $code ) {
				break;
			}
			sleep( 3 * $try );
		}
		throw new RuntimeException( 'MobileSentrix HTTP ' . $code . ( $err ? ' (' . $err . ')' : '' ) . ': ' . substr( trim( strip_tags( (string) $body ) ), 0, 300 ) );
	}

	/** Splits a products response into [ records[], page_info|null ]. */
	public static function split_records( $json ) {
		$records = array();
		$info    = null;
		if ( ! is_array( $json ) ) {
			return array( $records, $info );
		}
		foreach ( $json as $k => $v ) {
			if ( 'page_info' === $k && is_array( $v ) ) {
				$info = $v;
			} elseif ( is_array( $v ) && isset( $v['entity_id'] ) ) {
				$records[] = $v;
			}
		}
		if ( ! $records && isset( $json['entity_id'] ) ) {
			$records[] = $json;
		}
		return array( $records, $info );
	}

	/* ---------- one-time sign-in (same MobileSentrix flow the WordPress plugin uses) ---------- */

	public function authorize_url() {
		return $this->base() . '/oauth/authorize/identifier?' . http_build_query(
			array(
				'consumer'        => $this->cfg['ms_consumer_name'],
				'authtype'        => 1,
				'flowentry'       => 'SignIn',
				'consumer_key'    => $this->cfg['ms_consumer_key'],
				'consumer_secret' => $this->cfg['ms_consumer_secret'],
				'callback'        => $this->cfg['ms_callback_url'],
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	public function finish_authorize( $oauth_token, $oauth_verifier ) {
		list( $code, $body ) = C4P_Http::request(
			'POST',
			$this->base() . '/oauth/authorize/identifiercallback',
			array( 'Content-Type: application/json' ),
			json_encode(
				array(
					'consumer_key'    => $this->cfg['ms_consumer_key'],
					'consumer_secret' => $this->cfg['ms_consumer_secret'],
					'oauth_token'     => $oauth_token,
					'oauth_verifier'  => $oauth_verifier,
				)
			),
			45
		);
		$json = json_decode( (string) $body, true );
		if ( $code < 200 || $code >= 300 || empty( $json['data']['access_token'] ) || empty( $json['data']['access_token_secret'] ) ) {
			throw new RuntimeException( 'MobileSentrix did not return an access token (HTTP ' . $code . ').' );
		}
		$t = array(
			'access_token'        => (string) $json['data']['access_token'],
			'access_token_secret' => (string) $json['data']['access_token_secret'],
			'created'             => time(),
		);
		file_put_contents( $this->data_dir . '/ms_token.json', json_encode( $t ), LOCK_EX );
		@chmod( $this->data_dir . '/ms_token.json', 0600 ); // phpcs:ignore
		return true;
	}
}

final class C4P_Shopify {
	private $cfg;
	private $data_dir;
	private $token;

	public function __construct( array $cfg, $data_dir ) {
		$this->cfg      = $cfg;
		$this->data_dir = $data_dir;
	}

	private function shop() {
		return preg_replace( '#^https?://#', '', rtrim( (string) $this->cfg['shopify_shop'], '/' ) );
	}

	/** Static shpat_ token, or a 24-hour token from the app's client ID + secret (client credentials grant). */
	private function access_token() {
		if ( ! empty( $this->cfg['shopify_access_token'] ) ) {
			return $this->cfg['shopify_access_token'];
		}
		if ( $this->token && $this->token['expires'] > time() + 300 ) {
			return $this->token['access_token'];
		}
		$f = $this->data_dir . '/shopify_token.json';
		if ( is_file( $f ) ) {
			$t = json_decode( (string) file_get_contents( $f ), true );
			if ( ! empty( $t['access_token'] ) && (int) $t['expires'] > time() + 300 ) {
				$this->token = $t;
				return $t['access_token'];
			}
		}
		if ( empty( $this->cfg['shopify_client_id'] ) || empty( $this->cfg['shopify_client_secret'] ) ) {
			throw new RuntimeException( 'Shopify app details missing in config.php (client ID + secret, or an access token).' );
		}
		list( $code, $body ) = C4P_Http::request(
			'POST',
			'https://' . $this->shop() . '/admin/oauth/access_token',
			array( 'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json' ),
			http_build_query(
				array(
					'grant_type'    => 'client_credentials',
					'client_id'     => $this->cfg['shopify_client_id'],
					'client_secret' => $this->cfg['shopify_client_secret'],
				)
			)
		);
		$json = json_decode( (string) $body, true );
		if ( $code < 200 || $code >= 300 || empty( $json['access_token'] ) ) {
			throw new RuntimeException( 'Shopify would not give an access token (HTTP ' . $code . '). Check the app is installed on the store and the client ID/secret are right.' );
		}
		$this->token = array(
			'access_token' => $json['access_token'],
			'expires'      => time() + ( isset( $json['expires_in'] ) ? (int) $json['expires_in'] : 86399 ),
		);
		file_put_contents( $f, json_encode( $this->token ), LOCK_EX );
		@chmod( $f, 0600 ); // phpcs:ignore
		return $this->token['access_token'];
	}

	/** Runs a GraphQL query; waits and retries when Shopify says slow down. Returns "data". */
	public function gql( $query, array $vars = array() ) {
		$url  = 'https://' . $this->shop() . '/admin/api/' . $this->cfg['shopify_api_version'] . '/graphql.json';
		$body = json_encode( array( 'query' => $query, 'variables' => (object) $vars ) );
		for ( $try = 1; $try <= 6; $try++ ) {
			list( $code, $res, $err ) = C4P_Http::request(
				'POST',
				$url,
				array( 'Content-Type: application/json', 'X-Shopify-Access-Token: ' . $this->access_token() ),
				$body,
				90
			);
			if ( 401 === $code && empty( $this->cfg['shopify_access_token'] ) ) {
				$this->token = null;
				@unlink( $this->data_dir . '/shopify_token.json' ); // phpcs:ignore
				continue;
			}
			if ( 429 === $code || $code >= 500 || 0 === $code ) {
				sleep( 2 * $try );
				continue;
			}
			$json = json_decode( (string) $res, true );
			if ( ! is_array( $json ) ) {
				throw new RuntimeException( 'Shopify HTTP ' . $code . ': ' . substr( (string) $res, 0, 300 ) . ( $err ? ' ' . $err : '' ) );
			}
			if ( ! empty( $json['errors'] ) ) {
				$throttled = false;
				foreach ( (array) $json['errors'] as $e ) {
					if ( isset( $e['extensions']['code'] ) && 'THROTTLED' === $e['extensions']['code'] ) {
						$throttled = true;
					}
				}
				if ( $throttled ) {
					sleep( 2 * $try );
					continue;
				}
				throw new RuntimeException( 'Shopify: ' . substr( json_encode( $json['errors'] ), 0, 600 ) );
			}
			// Stay well inside the rate limit.
			if ( isset( $json['extensions']['cost']['throttleStatus'] ) ) {
				$ts = $json['extensions']['cost']['throttleStatus'];
				if ( $ts['currentlyAvailable'] < 300 && $ts['restoreRate'] > 0 ) {
					usleep( (int) min( 10, ( 300 - $ts['currentlyAvailable'] ) / $ts['restoreRate'] ) * 1000000 );
				}
			}
			return isset( $json['data'] ) ? $json['data'] : array();
		}
		throw new RuntimeException( 'Shopify kept refusing (rate limit / server error).' );
	}

	/** Throws when a mutation returns userErrors. */
	public static function check( $payload, $what ) {
		if ( ! empty( $payload['userErrors'] ) ) {
			$msgs = array();
			foreach ( $payload['userErrors'] as $e ) {
				$msgs[] = ( isset( $e['field'] ) ? implode( '.', (array) $e['field'] ) . ': ' : '' ) . $e['message'];
			}
			throw new RuntimeException( $what . ' failed: ' . implode( '; ', $msgs ) );
		}
		return $payload;
	}
}
