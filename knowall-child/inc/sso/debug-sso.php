<?php
/**
* SSO debug harness.
*
* Run from the command line, from this directory:
*
*   php debug-sso.php check              show the current configuration
*   php debug-sso.php token AGENT        mint a token for a role, print it
*   php debug-sso.php login AGENT        mint a token, POST it, print everything
*   php debug-sso.php log [n]            print the last n log rows (default 20)
*   php debug-sso.php users              list every SSO provisioned user
*   php debug-sso.php debug on|off       toggle arrival and raw token logging
*   php debug-sso.php scrub              remove logged tokens right now
*   php debug-sso.php json AGENT         mint, POST, print request and response as JSON
*   php debug-sso.php decode <token>     print a token's claims and the profile built from it
*
* This file is a diagnostic tool, not part of the theme's runtime. Nothing
* includes it, and it refuses to run over HTTP.
*/

//command line only - this mints valid tokens, so it must never be web reachable
if( 'cli' !== php_sapi_name() ){
	http_response_code( 403 );
	exit( "debug-sso.php is command line only.\n" );
}

//walk up from inc/sso/ to the WordPress root
$root = dirname( __FILE__ );
for( $i = 0; $i < 8; $i++ ){
	$root = dirname( $root );

	if( file_exists( $root . '/wp-load.php' ) ){
		break;
	}
}

if( !file_exists( $root . '/wp-load.php' ) ){
	exit( "could not locate wp-load.php\n" );
}

//wp-load needs these before it will bootstrap in CLI
$site = getenv( 'SSO_DEBUG_HOST' ) ? getenv( 'SSO_DEBUG_HOST' ) : 'microsite-collaboration.test';

$_SERVER['HTTP_HOST']      = $site;
$_SERVER['REQUEST_SCHEME'] = 'http';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['SERVER_NAME']    = $site;

define( 'WP_USE_THEMES', false );
require_once $root . '/wp-load.php';

$command = isset( $argv[1] ) ? strtolower( $argv[1] ) : 'check';
$arg     = isset( $argv[2] ) ? $argv[2] : '';

/**
* Adding "noemail" to a token, login or json command mints a token with no email
* claim, to exercise the fallback address path.
*/
$omit_email = in_array( 'noemail', array_map( 'strtolower', array_slice( $argv, 2 ) ), true );

if( $omit_email && 'noemail' === strtolower( $arg ) ){
	$arg = '';
}

/**
* base64url, the variant JWT uses.
*/
function sso_dbg_b64u( $data ){
	return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
}

/**
* Mint a token the same way the application will.
*/
function sso_dbg_mint( $role, $omit_email = false ){
	$settings = SSO_Settings::all();
	$secret   = $settings['shared_secret'];

	if( '' === $secret ){
		exit( "no shared secret configured - set it in Settings > SSO\n" );
	}

	if( 0 !== strpos( strtoupper( $settings['algorithm'] ), 'HS' ) ){
		exit( "algorithm is {$settings['algorithm']}; this helper only mints HS tokens\n" );
	}

	$now  = time();
	$slug = strtolower( $role );

	$header = sso_dbg_b64u( wp_json_encode( array( 'alg' => strtoupper( $settings['algorithm'] ), 'typ' => 'JWT' ) ) );

	$user = array(
		'id'         => 'DEBUG-' . strtoupper( $role ),
		'username'   => 'debug_' . $slug,
		'email'      => 'debug_' . $slug . '@example.test',
		'first_name' => 'Debug',
		'last_name'  => ucfirst( $slug ),
		'role'       => strtoupper( $role ),
		'status'     => 'ACTIVE',
	);

	//reproduce an application that does not send an email at all
	if( $omit_email ){
		unset( $user['email'] );
	}

	$payload = sso_dbg_b64u( wp_json_encode( array(
		'iss'  => $settings['issuer'],
		'aud'  => $settings['audience'],
		'sub'  => 'DEBUG-' . strtoupper( $role ),
		'user' => $user,
		'iat' => $now,
		'nbf' => $now,
		'exp' => $now + 600,
		'jti' => 'debug-' . bin2hex( random_bytes( 12 ) ),
	) ) );

	$digest = array( 'HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512' );
	$alg    = strtoupper( $settings['algorithm'] );
	$hash   = isset( $digest[ $alg ] ) ? $digest[ $alg ] : 'sha256';

	$input = $header . '.' . $payload;

	return $input . '.' . sso_dbg_b64u( hash_hmac( $hash, $input, $secret, true ) );
}

switch( $command ){

	case 'check':
		$s = SSO_Settings::all();

		echo "CONFIGURATION\n";
		printf( "  %-18s %s\n", 'SSO enabled', $s['enabled'] ? 'yes' : 'NO - every request is rejected' );
		printf( "  %-18s %s\n", 'algorithm', $s['algorithm'] );
		printf( "  %-18s %s\n", 'issuer', '' === $s['issuer'] ? '(empty - claim NOT checked)' : $s['issuer'] );
		printf( "  %-18s %s\n", 'audience', '' === $s['audience'] ? '(empty - claim NOT checked)' : $s['audience'] );

		$key = SSO_Settings::get_verification_key();
		printf( "  %-18s %s\n", 'verification key', '' === $key ? 'MISSING - all logins will fail' : '(set, ' . strlen( $key ) . ' chars)' );

		printf( "  %-18s %s\n", 'single use jti', $s['require_jti'] ? 'enforced' : 'not enforced' );
		printf( "  %-18s %s\n", 'expiry', $s['enforce_expiry'] ? 'enforced' : 'not enforced' );
		printf( "  %-18s %s\n", 'logging', $s['logging'] ? 'on' : 'OFF - nothing will be recorded' );
		printf( "  %-18s %s\n", 'token logging', !empty( $s['debug_tokens'] ) ? 'ON - raw tokens are in the log' : 'off' );
		printf( "  %-18s %s\n", 'lands on', $s['redirect_to'] );

		echo "\nTHIS ENVIRONMENT\n";
		printf( "  %-18s %s\n", 'home_url()', home_url() );

		$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$local = in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true )
			|| preg_match( '/\.(test|local|localhost)$/', $host );

		printf( "  %-18s %s\n", 'reachable', $local
			? 'NO - this host resolves only on this machine, so the application cannot reach it'
			: 'yes - this is a routable host' );

		echo "\nENDPOINTS  (give these to the application team)\n";
		printf( "  GET  %s\n", home_url( '/sso?token=JWT' ) );
		printf( "  POST %s\n", rest_url( 'company/v1/sso/login' ) );

		//the checks that most often explain "nothing is happening on this server"
		$problems = array();

		if( empty( $s['enabled'] ) ){
			$problems[] = 'SSO is disabled, so every request is rejected.';
		}

		if( '' === SSO_Settings::get_verification_key() ){
			$problems[] = 'No verification key, so every token fails its signature check.';
		}

		if( '' === trim( (string) $s['issuer'] ) || '' === trim( (string) $s['audience'] ) ){
			$problems[] = 'Issuer or audience is empty, so that claim is not being checked.';
		}

		if( $local ){
			$problems[] = 'This site is not reachable from outside this machine, so no external request can arrive.';
		}

		if( empty( $s['logging'] ) ){
			$problems[] = 'Logging is off, so arrivals and failures are not being recorded.';
		}

		/**
		* The mismatch that makes a sign-in look successful while leaving the user
		* logged out: an HTTPS site whose PHP process does not know it is HTTPS.
		*/
		$site_https = ( 'https' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) ) );

		printf( "\n  %-18s %s\n", 'site scheme', $site_https ? 'https' : 'http' );
		printf( "  %-18s %s\n", 'is_ssl()', is_ssl() ? 'true' : 'false' );

		if( $site_https && !is_ssl() ){
			echo "  " . str_repeat( '-', 60 ) . "\n";
			echo "  NOTE: run over the web rather than the command line to test this\n";
			echo "  properly - is_ssl() is always false in CLI. If it is also false\n";
			echo "  for real web requests, TLS is being terminated by a proxy and the\n";
			echo "  auth cookie would be set without the secure flag.\n";
		}

		if( !empty( $problems ) ){
			echo "\nPROBLEMS ON THIS ENVIRONMENT\n";
			foreach( $problems as $problem ){
				echo '  - ' . $problem . "\n";
			}
		} else {
			echo "\n  configuration looks complete on this environment\n";
		}

		echo "\nROLE MAP\n";
		foreach( (array) $s['role_map'] as $code => $wp_role ){
			printf( "  %-12s -> %s\n", $code, $wp_role );
		}
		break;

	case 'token':
		$role = '' === $arg ? 'AGENT' : $arg;
		echo sso_dbg_mint( $role, $omit_email ) . "\n";
		break;

	case 'login':
		$role  = '' === $arg ? 'AGENT' : $arg;
		$token = sso_dbg_mint( $role, $omit_email );

		echo "ROLE REQUESTED  $role\n";
		echo "TOKEN           " . substr( $token, 0, 48 ) . "...\n\n";

		$url = rest_url( 'company/v1/sso/login' );

		$response = wp_remote_post( $url, array(
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'token' => $token ) ),
			'timeout' => 20,
		) );

		if( is_wp_error( $response ) ){
			echo "REQUEST FAILED  " . $response->get_error_message() . "\n";
			break;
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );

		printf( "HTTP %d\n\n", $status );
		echo "RESPONSE BODY\n";

		$decoded = json_decode( $body, true );
		echo '  ' . ( null === $decoded ? $body : wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . "\n";

		echo "\nSESSION COOKIES SET\n";
		$cookies = wp_remote_retrieve_header( $response, 'set-cookie' );
		$cookies = is_array( $cookies ) ? $cookies : array( $cookies );
		$found   = false;

		/**
		* WordPress emits several Set-Cookie headers for the same name: the
		* earlier ones clear stale cookies from other paths and carry Max-Age=0,
		* while the last one is the live session. Reporting all of them makes it
		* look as though the cookie is not HttpOnly, so the deletions are skipped
		* and only the effective cookie per name is shown.
		*/
		$effective = array();

		foreach( $cookies as $cookie ){
			if( false === strpos( $cookie, 'logged_in' ) ){
				continue;
			}

			//Max-Age=0 is a deletion, not a session
			if( preg_match( '/max-age=0\b/i', $cookie ) ){
				continue;
			}

			$effective[ strtok( $cookie, '=' ) ] = $cookie;
		}

		foreach( $effective as $name => $cookie ){
			//the value is a live credential, so only its presence is reported
			$http = ( false !== stripos( $cookie, 'httponly' ) );

			printf( "  %s  (value hidden)%s\n", $name, $http ? '  HttpOnly' : '  *** NOT HttpOnly - readable by JavaScript ***' );

			$found = true;
		}

		if( !$found ){
			echo "  none - the response set no login cookie\n";
		} else {
			echo "\n  HttpOnly means JavaScript cannot read this cookie, so it will NOT\n";
			echo "  appear in localStorage, sessionStorage or document.cookie. That is\n";
			echo "  intentional: the session lives in the cookie, not in storage.\n";
		}
		break;

	case 'log':
		$limit = '' === $arg ? 20 : (int) $arg;
		$rows  = SSO_Log::get_recent( $limit );

		if( empty( $rows ) ){
			echo "log is empty\n";
			break;
		}

		foreach( array_reverse( $rows ) as $row ){
			printf( "%s  %-9s %-8s %s\n",
				gmdate( 'H:i:s', (int) $row->logged_at ),
				$row->event,
				$row->outcome,
				'' === $row->subject ? '' : $row->subject
			);

			if( (int) $row->user_id ){
				printf( "          wp user %d%s\n", (int) $row->user_id, '' === $row->role ? '' : ' (' . $row->role . ')' );
			}

			/**
			* Printed on its own lines rather than in a column: an arrival row
			* holds a whole JWT, which no fixed width column can show.
			*/
			$message = trim( (string) $row->message );

			if( '' !== $message ){
				foreach( explode( ' | ', $message ) as $part ){
					echo '          ' . $part . "\n";
				}
			}

			echo "\n";
		}
		break;

	case 'users':
		$users = get_users( array(
			'meta_key'     => 'application_user_id',
			'meta_compare' => 'EXISTS',
			'orderby'      => 'ID',
		) );

		if( empty( $users ) ){
			echo "no SSO provisioned users yet\n";
			break;
		}

		printf( "%-5s %-14s %-18s %-26s %-12s %s\n", 'ID', 'login', 'display name', 'email', 'WP role', 'app id' );
		echo str_repeat( '-', 100 ) . "\n";

		foreach( $users as $user ){
			printf( "%-5d %-14s %-18s %-26s %-12s %s\n",
				$user->ID,
				$user->user_login,
				$user->display_name,
				$user->user_email,
				implode( ',', $user->roles ),
				get_user_meta( $user->ID, 'application_user_id', true )
			);
		}
		break;

	case 'json':
		$role  = '' === $arg ? 'AGENT' : $arg;
		$token = sso_dbg_mint( $role, $omit_email );

		$url = rest_url( 'company/v1/sso/login' );

		$response = wp_remote_post( $url, array(
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'token' => $token ) ),
			'timeout' => 20,
		) );

		//the claims the token carries, so the request and the result sit together
		$claims  = SSO_JWT::peek( $token );
		$decoded = SSO_JWT::decode( $token, SSO_Settings::get_jwt_config() );

		$profile = is_wp_error( $decoded ) ? null : SSO_Profile_Client::get_profile( $decoded, $token );

		$out = array(
			'request' => array(
				'method'   => 'POST',
				'url'      => $url,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => array( 'token' => $token ),
				'claims'   => $claims,
			),
			'profile_built_from_token' => is_wp_error( $profile ) ? array(
				'error'   => $profile->get_error_code(),
				'message' => $profile->get_error_message(),
			) : $profile,
		);

		if( is_wp_error( $response ) ){
			$out['response'] = array(
				'transport_error' => $response->get_error_message(),
			);
		} else {
			$body = wp_remote_retrieve_body( $response );

			$out['response'] = array(
				'status'       => (int) wp_remote_retrieve_response_code( $response ),
				'body'         => json_decode( $body, true ),
				'body_raw'     => $body,
				'session_set'  => false,
			);

			$cookies = wp_remote_retrieve_header( $response, 'set-cookie' );
			$cookies = is_array( $cookies ) ? $cookies : array( $cookies );

			foreach( $cookies as $cookie ){
				if( false !== strpos( (string) $cookie, 'logged_in' ) && !preg_match( '/max-age=0\b/i', (string) $cookie ) ){
					$out['response']['session_set'] = true;
					break;
				}
			}
		}

		echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
		break;

	case 'decode':
		if( '' === $arg ){
			exit( "usage: php debug-sso.php decode <token>\n" );
		}

		$claims  = SSO_JWT::peek( $arg );
		$decoded = SSO_JWT::decode( $arg, SSO_Settings::get_jwt_config() );

		$out = array(
			'claims_unverified' => $claims,
			'verification'      => is_wp_error( $decoded ) ? array(
				'passed'  => false,
				'error'   => $decoded->get_error_code(),
				'message' => $decoded->get_error_message(),
			) : array( 'passed' => true ),
		);

		if( !is_wp_error( $decoded ) ){
			$profile = SSO_Profile_Client::get_profile( $decoded, $arg );

			$out['profile'] = is_wp_error( $profile ) ? array(
				'error'   => $profile->get_error_code(),
				'message' => $profile->get_error_message(),
			) : $profile;

			if( !is_wp_error( $profile ) ){
				$out['profile']['_wp_role_it_maps_to'] = SSO_Roles::map( $profile['role_code'] );
			}
		}

		echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
		break;

	case 'debug':
		$on = ( 'on' === strtolower( $arg ) );

		if( '' === $arg || !in_array( strtolower( $arg ), array( 'on', 'off' ), true ) ){
			exit( "usage: php debug-sso.php debug on|off\n" );
		}

		$saved = get_option( SSO_Settings::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		$saved['debug_tokens'] = $on ? 1 : 0;
		update_option( SSO_Settings::OPTION, $saved );

		if( $on ){
			echo "token logging is now ON\n\n";
			echo "  every request to the SSO endpoint writes an 'arrived' row\n";
			echo "  containing the raw token. A token is a credential - switch this\n";
			echo "  off when you are done:  php debug-sso.php debug off\n";
		} else {
			//true: remove every logged token, not just the ones over an hour old
			$n = SSO_Log::scrub_tokens( true );
			echo "token logging is now OFF\n";
			printf( "  tokens removed from %d existing row(s)\n", $n );
		}
		break;

	case 'scrub':
		//'all' removes every token regardless of age
		$all = ( 'all' === strtolower( $arg ) );
		$n   = SSO_Log::scrub_tokens( $all );

		printf( "tokens removed from %d row(s)%s\n", $n, $all ? '' : ' older than an hour' );
		echo "  (rows are kept, only the token text is replaced)\n";

		if( !$all && 0 === $n ){
			echo "  use 'php debug-sso.php scrub all' to remove recent ones too\n";
		}
		break;

	default:
		echo "unknown command: $command\n\n";
		echo "  php debug-sso.php check          configuration and endpoints\n";
		echo "  php debug-sso.php token AGENT    mint a token\n";
		echo "  php debug-sso.php login AGENT    mint, POST, print the response\n";
		echo "  php debug-sso.php log 20         recent log rows\n";
		echo "  php debug-sso.php users          provisioned users\n";
		echo "  php debug-sso.php debug on|off   arrival and raw token logging\n";
		echo "  php debug-sso.php scrub          remove logged tokens now\n";
}
