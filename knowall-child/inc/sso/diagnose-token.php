<?php
/**
* Explain why a specific token was rejected.
*
* Run on the environment that rejected it, from this directory:
*
*   php diagnose-token.php "<the token exactly as received>"
*   php diagnose-token.php --last
*
* --last reads the most recent arrival row from the SSO log, which needs debug
* logging to have been on when the request came in:
*
*   php debug-sso.php debug on
*
* Command line only, like debug-sso.php: it prints raw tokens.
*/

if( 'cli' !== php_sapi_name() ){
	http_response_code( 403 );
	exit( "diagnose-token.php is command line only.\n" );
}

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

$site = getenv( 'SSO_DEBUG_HOST' );

if( !$site ){
	//read the configured host rather than assuming a local one
	$site = 'localhost';
}

$_SERVER['HTTP_HOST']      = $site;
$_SERVER['REQUEST_SCHEME'] = 'http';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['SERVER_NAME']    = $site;

define( 'WP_USE_THEMES', false );
require_once $root . '/wp-load.php';

/**
* base64url decode, the variant JWT uses. Local to this tool so it does not
* depend on a private method of SSO_JWT.
*/
function sso_diag_b64u( $data ){
	$pad = strlen( $data ) % 4;

	if( $pad ){
		$data .= str_repeat( '=', 4 - $pad );
	}

	return (string) base64_decode( strtr( $data, '-_', '+/' ) );
}

$input = isset( $argv[1] ) ? $argv[1] : '';

if( '' === $input ){
	exit( "usage: php diagnose-token.php \"<token>\"   or   php diagnose-token.php --last\n" );
}

//pull the most recent arrival row out of the log
if( '--last' === $input ){
	global $wpdb;

	$table = SSO_Log::table();

	$row = $wpdb->get_var( $wpdb->prepare(
		"SELECT message FROM {$table} WHERE event = %s AND message LIKE %s ORDER BY id DESC LIMIT 1",
		'arrived',
		'%| token: %'
	) );

	if( !$row ){
		echo "no arrival row with a token found in the log.\n\n";
		echo "  turn debug logging on, then reproduce the sign-in:\n";
		echo "    php debug-sso.php debug on\n";
		exit;
	}

	$at = strpos( $row, '| token: ' );
	$input = trim( substr( $row, $at + 9 ) );

	if( '(removed)' === $input ){
		exit( "the most recent token was already scrubbed from the log. Reproduce the sign-in and run this again.\n" );
	}

	echo "using the most recent token from the SSO log\n\n";
}

echo "RECEIVED\n";
printf( "  length          %d characters\n", strlen( $input ) );
printf( "  first 40        %s\n", substr( $input, 0, 40 ) );
printf( "  last 20         %s\n", substr( $input, -20 ) );

//the checks that explain a malformed token, in the order they bite
$parts = explode( '.', $input );

printf( "  segments        %d  %s\n", count( $parts ), 3 === count( $parts ) ? '(correct)' : '(a JWT has exactly 3)' );

echo "\nWHAT IS WRONG\n";

$problems = array();

if( $input !== trim( $input ) ){
	$problems[] = 'There is leading or trailing whitespace. A newline at the end is the usual cause - it survives being pasted or read from a file.';
}

if( false !== strpos( $input, ' ' ) ){
	$problems[] = 'The token contains a space. A "+" in a URL becomes a space when decoded, so the value probably was not URL encoded before being put in the query string.';
}

if( false !== strpos( $input, '%' ) ){
	$problems[] = 'The token still contains percent escapes, so it was URL encoded twice. Encode it once only.';
}

if( 1 === count( $parts ) ){
	$problems[] = 'There are no dots at all. This is not a JWT - it may be a session id, an opaque access token, or an empty value that picked up other text.';
}

if( 2 === count( $parts ) ){
	$problems[] = 'Only 2 segments. The signature is missing, so the token was cut short - check for a length limit wherever it is stored or forwarded.';
}

if( count( $parts ) > 3 ){
	$problems[] = 'More than 3 segments. Either two tokens were concatenated, or something was appended to the value.';
}

foreach( $parts as $index => $part ){
	if( '' === $part ){
		$problems[] = 'Segment ' . ( $index + 1 ) . ' is empty, so the value was assembled with a missing piece.';
	}
}

if( preg_match( '/[^A-Za-z0-9_\-\.]/', $input, $m ) ){
	$problems[] = 'Contains "' . $m[0] . '", which is not valid in a JWT. Base64url uses only A-Z a-z 0-9 - _ and dots.';
}

if( 0 === strpos( strtolower( $input ), 'bearer ' ) ){
	$problems[] = 'Starts with "Bearer ". Send only the token itself, without the Authorization header prefix.';
}

if( '' !== $input && ( '"' === $input[0] || "'" === $input[0] ) ){
	$problems[] = 'Starts with a quote character, so the JSON string delimiters were included in the value.';
}

if( empty( $problems ) ){
	echo "  Nothing structurally wrong - it has 3 valid segments.\n";
} else {
	foreach( $problems as $problem ){
		echo '  - ' . $problem . "\n";
	}
}

//if it is structurally a JWT, go further and show what it actually contains
if( 3 === count( $parts ) ) {
	echo "\nHEADER\n";

	$header = json_decode( sso_diag_b64u( $parts[0] ), true );

	if( !is_array( $header ) ){
		echo "  could not be decoded - segment 1 is not valid base64url JSON\n";
	} else {
		foreach( $header as $k => $v ){
			printf( "  %-14s %s\n", $k, is_scalar( $v ) ? $v : wp_json_encode( $v ) );
		}
	}

	echo "\nCLAIMS\n";

	$claims = json_decode( sso_diag_b64u( $parts[1] ), true );

	if( !is_array( $claims ) ){
		echo "  could not be decoded - segment 2 is not valid base64url JSON\n";
	} else {
		echo '  ' . str_replace( "\n", "\n  ", wp_json_encode( $claims, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . "\n";

		echo "\nAGAINST THIS SITE'S SETTINGS\n";

		$s = SSO_Settings::all();

		$checks = array(
			'iss' => $s['issuer'],
			'aud' => $s['audience'],
		);

		foreach( $checks as $claim => $expected ){
			$actual = isset( $claims[ $claim ] ) ? $claims[ $claim ] : '(absent)';
			$actual = is_array( $actual ) ? implode( ',', $actual ) : $actual;

			printf( "  %-6s token=%-26s expected=%-26s %s\n", $claim, $actual, '' === $expected ? '(not checked)' : $expected,
				( '' === $expected || (string) $actual === (string) $expected ) ? 'ok' : 'MISMATCH' );
		}

		if( isset( $claims['exp'] ) ){
			$left = (int) $claims['exp'] - time();
			printf( "  %-6s %s  %s\n", 'exp', gmdate( 'Y-m-d H:i:s', (int) $claims['exp'] ) . ' UTC',
				$left > 0 ? '(' . $left . 's remaining)' : '(EXPIRED ' . abs( $left ) . 's ago)' );
		}

		printf( "  %-6s %s\n", 'jti', isset( $claims['jti'] ) ? $claims['jti'] : '(absent - required while single use is on)' );
	}

	echo "\nFULL VERIFICATION\n";

	$result = SSO_JWT::decode( $input, SSO_Settings::get_jwt_config() );

	if( is_wp_error( $result ) ){
		printf( "  REJECTED  %s\n  %s\n", $result->get_error_code(), $result->get_error_message() );
	} else {
		echo "  PASSED - this token is valid for this site\n";
	}
}
