<?php
/**
* SSO_JWT
*
* JWT decoding and verification. No Composer dependency: RS256 is verified with
* openssl_verify() and HS256 with hash_hmac(), both of which ship with PHP.
*
* Security notes, because this class is the entire trust boundary:
*
*  - The algorithm is taken from OUR configuration, never from the token header.
*    Trusting the header's `alg` is the classic JWT vulnerability: an attacker
*    sends alg=none, or swaps RS256 for HS256 and signs with the public key.
*  - Signature verification happens BEFORE the payload is used for anything.
*  - Every claim in the spec is checked: signature, issuer, audience, expiry,
*    not-before, and issued-at.
*  - Comparisons use hash_equals() so a wrong signature cannot be found by
*    timing the response.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_JWT' ) ){

	class SSO_JWT {

		//how much clock drift between the two servers is tolerated, in seconds
		const LEEWAY = 60;

		//algorithms this class knows how to verify
		const SUPPORTED = array( 'RS256', 'RS384', 'RS512', 'HS256', 'HS384', 'HS512' );

		/**
		* Decode and fully verify a token.
		*
		* @param (String) $token The raw JWT
		* @param (Array) $config Verification settings:
		*                        algorithm, key, issuer, audience
		* @return (Array|WP_Error) The decoded payload, or an error describing
		*                          which check failed
		*/
		public static function decode( $token, array $config ){
			if( !is_string( $token ) || '' === trim( $token ) ){
				return new WP_Error( 'sso_no_token', __( 'No token supplied.', 'knowall-child' ) );
			}

			$parts = explode( '.', $token );

			if( 3 !== count( $parts ) ){
				return new WP_Error( 'sso_malformed', __( 'The token is not a well formed JWT.', 'knowall-child' ) );
			}

			list( $encoded_header, $encoded_payload, $encoded_signature ) = $parts;

			$header = self::json_decode( self::base64url_decode( $encoded_header ) );

			if( is_wp_error( $header ) ){
				return new WP_Error( 'sso_bad_header', __( 'The token header could not be read.', 'knowall-child' ) );
			}

			$payload = self::json_decode( self::base64url_decode( $encoded_payload ) );

			if( is_wp_error( $payload ) ){
				return new WP_Error( 'sso_bad_payload', __( 'The token payload could not be read.', 'knowall-child' ) );
			}

			/**
			* The algorithm comes from configuration, NOT from $header['alg'].
			*
			* This is deliberate. Accepting the header's algorithm allows two
			* well known attacks: alg=none (no signature at all), and swapping
			* RS256 for HS256 so the public key - which is not secret - becomes
			* the HMAC key and the attacker can sign their own tokens.
			*/
			$algorithm = isset( $config['algorithm'] ) ? strtoupper( (string) $config['algorithm'] ) : 'RS256';

			if( !in_array( $algorithm, self::SUPPORTED, true ) ){
				return new WP_Error( 'sso_bad_algorithm', __( 'The configured signing algorithm is not supported.', 'knowall-child' ) );
			}

			//still reject a token that claims a different algorithm than we expect
			$claimed = isset( $header['alg'] ) ? strtoupper( (string) $header['alg'] ) : '';

			if( $claimed !== $algorithm ){
				return new WP_Error(
					'sso_algorithm_mismatch',
					sprintf(
						/* translators: 1: algorithm in the token, 2: configured algorithm */
						__( 'The token is signed with %1$s but %2$s is configured.', 'knowall-child' ),
						$claimed ? $claimed : __( 'none', 'knowall-child' ),
						$algorithm
					)
				);
			}

			$key = isset( $config['key'] ) ? trim( (string) $config['key'] ) : '';

			if( '' === $key ){
				return new WP_Error( 'sso_no_key', __( 'No verification key is configured.', 'knowall-child' ) );
			}

			//verify the signature before trusting a single claim
			$signing_input = $encoded_header . '.' . $encoded_payload;
			$signature     = self::base64url_decode( $encoded_signature );

			$verified = self::verify_signature( $signing_input, $signature, $key, $algorithm );

			if( is_wp_error( $verified ) ){
				return $verified;
			}

			//claims - only now that the signature is known good
			$claims = self::verify_claims( $payload, $config );

			if( is_wp_error( $claims ) ){
				return $claims;
			}

			return $payload;
		}

		/**
		* Verify the signature for the configured algorithm.
		* @param (String) $input The signing input (header.payload)
		* @param (String) $signature The raw signature bytes
		* @param (String) $key Public key (RS*) or shared secret (HS*)
		* @param (String) $algorithm The algorithm
		* @return (Bool|WP_Error) True when valid
		*/
		private static function verify_signature( $input, $signature, $key, $algorithm ){
			if( '' === $signature ){
				return new WP_Error( 'sso_no_signature', __( 'The token has no signature.', 'knowall-child' ) );
			}

			$digest = 'sha' . substr( $algorithm, 2 );

			//HMAC family
			if( 0 === strpos( $algorithm, 'HS' ) ){
				$expected = hash_hmac( $digest, $input, $key, true );

				//constant time, so a near-miss cannot be discovered by timing
				if( !hash_equals( $expected, $signature ) ){
					return new WP_Error( 'sso_bad_signature', __( 'The token signature is invalid.', 'knowall-child' ) );
				}

				return true;
			}

			//RSA family
			if( !function_exists( 'openssl_verify' ) ){
				return new WP_Error( 'sso_no_openssl', __( 'The openssl extension is required to verify RS256 tokens.', 'knowall-child' ) );
			}

			$public_key = openssl_pkey_get_public( $key );

			if( false === $public_key ){
				return new WP_Error( 'sso_bad_key', __( 'The configured public key could not be read.', 'knowall-child' ) );
			}

			$result = openssl_verify( $input, $signature, $public_key, $digest );

			//openssl_verify returns 1 valid, 0 invalid, -1 error
			if( 1 !== $result ){
				return new WP_Error( 'sso_bad_signature', __( 'The token signature is invalid.', 'knowall-child' ) );
			}

			return true;
		}

		/**
		* Verify issuer, audience and the time based claims.
		* @param (Array) $payload The decoded payload
		* @param (Array) $config Verification settings
		* @return (Bool|WP_Error) True when every claim passes
		*/
		private static function verify_claims( $payload, array $config ){
			$now = time();

			//expiry - the spec's one hour window
			if( !isset( $payload['exp'] ) ){
				return new WP_Error( 'sso_no_expiry', __( 'The token has no expiry claim.', 'knowall-child' ) );
			}

			if( ( (int) $payload['exp'] + self::LEEWAY ) < $now ){
				return new WP_Error( 'sso_expired', __( 'The token has expired.', 'knowall-child' ) );
			}

			//not before, when present
			if( isset( $payload['nbf'] ) && ( (int) $payload['nbf'] - self::LEEWAY ) > $now ){
				return new WP_Error( 'sso_not_yet_valid', __( 'The token is not valid yet.', 'knowall-child' ) );
			}

			//issued at - a token from the future means clock skew or forgery
			if( isset( $payload['iat'] ) && ( (int) $payload['iat'] - self::LEEWAY ) > $now ){
				return new WP_Error( 'sso_future_token', __( 'The token was issued in the future.', 'knowall-child' ) );
			}

			//issuer
			$expected_issuer = isset( $config['issuer'] ) ? trim( (string) $config['issuer'] ) : '';

			if( '' !== $expected_issuer ){
				$issuer = isset( $payload['iss'] ) ? (string) $payload['iss'] : '';

				if( !hash_equals( $expected_issuer, $issuer ) ){
					return new WP_Error( 'sso_bad_issuer', __( 'The token issuer is not recognised.', 'knowall-child' ) );
				}
			}

			//audience - may be a string or an array per the JWT spec
			$expected_audience = isset( $config['audience'] ) ? trim( (string) $config['audience'] ) : '';

			if( '' !== $expected_audience ){
				$audience = isset( $payload['aud'] ) ? $payload['aud'] : '';
				$audience = is_array( $audience ) ? $audience : array( $audience );

				$matched = false;

				foreach( $audience as $entry ){
					if( hash_equals( $expected_audience, (string) $entry ) ){
						$matched = true;
						break;
					}
				}

				if( !$matched ){
					return new WP_Error( 'sso_bad_audience', __( 'The token audience does not match this site.', 'knowall-child' ) );
				}
			}

			return true;
		}

		/**
		* Decode base64url, the URL safe variant JWT uses.
		* @param (String) $input Encoded string
		* @return (String) Decoded bytes, or empty string
		*/
		private static function base64url_decode( $input ){
			$input = strtr( (string) $input, '-_', '+/' );

			//restore the padding base64url strips
			$remainder = strlen( $input ) % 4;

			if( $remainder ){
				$input .= str_repeat( '=', 4 - $remainder );
			}

			$decoded = base64_decode( $input, true );

			return ( false === $decoded ) ? '' : $decoded;
		}

		/**
		* Decode JSON into an array.
		* @param (String) $json JSON string
		* @return (Array|WP_Error) Decoded array
		*/
		private static function json_decode( $json ){
			if( '' === $json ){
				return new WP_Error( 'sso_empty_json', __( 'Empty token segment.', 'knowall-child' ) );
			}

			$data = json_decode( $json, true );

			if( JSON_ERROR_NONE !== json_last_error() || !is_array( $data ) ){
				return new WP_Error( 'sso_bad_json', __( 'A token segment is not valid JSON.', 'knowall-child' ) );
			}

			return $data;
		}

		/**
		* Extract the unverified payload, for logging a rejected token only.
		* Never use the result for an authorization decision.
		* @param (String) $token The raw JWT
		* @return (Array) The payload, or an empty array
		*/
		public static function peek( $token ){
			$parts = explode( '.', (string) $token );

			if( 3 !== count( $parts ) ){
				return array();
			}

			$payload = self::json_decode( self::base64url_decode( $parts[1] ) );

			return is_wp_error( $payload ) ? array() : $payload;
		}

	}
}
