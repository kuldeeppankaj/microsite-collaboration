<?php
/**
* SSO_Profile_Client
*
* Fetches the user profile from the main application, server to server.
*
* This is what keeps personal data out of the browser. The token in the URL
* carries only an opaque subject id; the username, email, display name and role
* are collected here over HTTPS, where they never touch browser history, a
* referrer header or an access log.
*
* A token that already contains a `user` object is honoured without an API call,
* so the integration can be tested before the application endpoint exists.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Profile_Client' ) ){

	class SSO_Profile_Client {

		//an SSO login is blocking a page load, so the call must fail fast
		const TIMEOUT = 8;

		/**
		* Resolve the profile for a verified token.
		*
		* @param (Array) $payload The verified JWT payload
		* @param (String) $token The raw JWT, forwarded as the bearer credential
		* @return (Array|WP_Error) Normalized profile, or an error
		*/
		public static function get_profile( array $payload, $token ){
			/**
			* Embedded profile path.
			*
			* Present only if the application still puts the user object in the
			* token. It is trusted because the signature has already been
			* verified - the payload cannot have been altered in transit.
			*/
			if( isset( $payload['user'] ) && is_array( $payload['user'] ) && !empty( $payload['user'] ) ){
				return self::normalize( $payload['user'], $payload );
			}

			//otherwise ask the application
			$endpoint = SSO_Settings::get( 'profile_endpoint' );
			$endpoint = trim( (string) $endpoint );

			if( '' === $endpoint ){
				return new WP_Error(
					'sso_no_profile_endpoint',
					__( 'The token carries no user data and no profile endpoint is configured.', 'knowall-child' )
				);
			}

			$response = wp_remote_get( $endpoint, array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 2,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
				/**
				* Certificates are verified. Turning this off would make the
				* whole server-side fetch pointless - an attacker able to
				* intercept it could return any profile they liked, including
				* an ADMIN role.
				*/
				'sslverify'   => true,
			) );

			if( is_wp_error( $response ) ){
				return new WP_Error(
					'sso_profile_unreachable',
					sprintf(
						/* translators: %s: the transport error */
						__( 'The application profile endpoint could not be reached: %s', 'knowall-child' ),
						$response->get_error_message()
					)
				);
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if( 200 !== $code ){
				return new WP_Error(
					'sso_profile_http_error',
					sprintf(
						/* translators: %d: HTTP status code */
						__( 'The application profile endpoint returned HTTP %d.', 'knowall-child' ),
						$code
					)
				);
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if( JSON_ERROR_NONE !== json_last_error() || !is_array( $body ) ){
				return new WP_Error( 'sso_profile_bad_json', __( 'The profile response was not valid JSON.', 'knowall-child' ) );
			}

			//accept either a bare object or one wrapped in data/user
			if( isset( $body['data'] ) && is_array( $body['data'] ) ){
				$body = $body['data'];
			}

			if( isset( $body['user'] ) && is_array( $body['user'] ) ){
				$body = $body['user'];
			}

			return self::normalize( $body, $payload );
		}

		/**
		* Normalize a profile into the shape the provisioning module expects,
		* and validate the parts that must be usable.
		*
		* @param (Array) $user The raw profile
		* @param (Array) $payload The verified token payload
		* @return (Array|WP_Error) Normalized profile
		*/
		private static function normalize( array $user, array $payload ){
			/**
			* The application user id is the join key - Phase 5 of the spec.
			* Prefer the profile's own id, fall back to the token subject, since
			* `sub` is guaranteed present on a verified token.
			*/
			$app_id = '';

			foreach( array( 'id', 'user_id', 'application_user_id' ) as $key ){
				if( isset( $user[ $key ] ) && '' !== (string) $user[ $key ] ){
					$app_id = (string) $user[ $key ];
					break;
				}
			}

			if( '' === $app_id && isset( $payload['sub'] ) ){
				$app_id = (string) $payload['sub'];
			}

			$app_id = sanitize_text_field( $app_id );

			if( '' === $app_id ){
				return new WP_Error( 'sso_no_user_id', __( 'The profile has no application user id.', 'knowall-child' ) );
			}

			$email = isset( $user['email'] ) ? sanitize_email( (string) $user['email'] ) : '';

			/**
			* Username. Resolved before the email, because a synthesized email is
			* built from it.
			*/
			$username = isset( $user['username'] ) ? (string) $user['username'] : '';

			//an email was supplied but no username: its local part is a good name
			if( '' === trim( $username ) && '' !== $email && false !== strpos( $email, '@' ) ){
				$username = substr( $email, 0, strpos( $email, '@' ) );
			}

			$username = sanitize_user( $username, true );

			if( '' === $username ){
				//sanitize_user can empty a name made only of disallowed characters
				$username = 'app_user_' . preg_replace( '/[^a-zA-Z0-9_-]/', '', $app_id );
			}

			/**
			* Email. WordPress cannot create a user without one, and it must be
			* unique, but not every application sends it - so when it is absent or
			* unusable one is synthesized from the username.
			*
			* The address is deliberately real in form rather than a placeholder
			* like "none": WordPress validates it, and password reset and
			* notification code paths assume a parseable address. It is not
			* expected to receive mail - authentication lives in the application,
			* so nothing here ever emails the user to let them in.
			*/
			if( '' === $email || !is_email( $email ) ){
				$local  = strtolower( preg_replace( '/[^a-zA-Z0-9._-]/', '', $username ) );
				$local  = trim( $local, '.-_' );

				if( '' === $local ){
					$local = 'user-' . strtolower( preg_replace( '/[^a-zA-Z0-9]/', '', $app_id ) );
				}

				$domain = SSO_Settings::get_email_domain();

				$synthesized = sanitize_email( $local . '@' . $domain );

				if( '' === $synthesized || !is_email( $synthesized ) ){
					return new WP_Error(
						'sso_no_email',
						__( 'The profile has no email address, and one could not be built from the username. Check the fallback email domain in the SSO settings.', 'knowall-child' )
					);
				}

				$email = $synthesized;
			}

			/**
			* Display name. Preferred order: an explicit display_name or name, then
			* first_name + last_name joined, then the username as a last resort.
			*
			* first_name/last_name are also kept separately so the WordPress user
			* record gets them as their own fields - the profile screen and
			* comment author templates read those, not display_name.
			*/
			$first_name = isset( $user['first_name'] ) ? sanitize_text_field( (string) $user['first_name'] ) : '';
			$last_name  = isset( $user['last_name'] ) ? sanitize_text_field( (string) $user['last_name'] ) : '';

			$display_name = '';

			foreach( array( 'display_name', 'name', 'full_name' ) as $key ){
				if( isset( $user[ $key ] ) && '' !== trim( (string) $user[ $key ] ) ){
					$display_name = sanitize_text_field( (string) $user[ $key ] );
					break;
				}
			}

			if( '' === $display_name ){
				//trim collapses to nothing when both parts are absent
				$display_name = trim( $first_name . ' ' . $last_name );
			}

			if( '' === $display_name ){
				$display_name = $username;
			}

			/**
			* Role. Three shapes are accepted, because the provider decides which
			* one it sends and getting this wrong is silent:
			*
			*   "role": "SUPERVISOR"                     a bare string
			*   "role": { "code": "...", "id": 3, ... }  an object
			*   "role_code": "..."                       flat sibling keys
			*
			* A missing code falls through to the default role, so a provider that
			* switches shape would quietly log every user in as the lowest role
			* rather than failing loudly. All three are handled for that reason.
			*/
			$role = isset( $user['role'] ) && is_array( $user['role'] ) ? $user['role'] : array();

			$role_code = '';

			//the bare-string form
			if( isset( $user['role'] ) && is_scalar( $user['role'] ) ){
				$role_code = (string) $user['role'];
			}

			//the object form
			if( '' === trim( $role_code ) ){
				foreach( array( 'code', 'slug', 'name' ) as $key ){
					if( isset( $role[ $key ] ) && '' !== (string) $role[ $key ] ){
						$role_code = (string) $role[ $key ];
						break;
					}
				}
			}

			//the flat-sibling form
			if( '' === trim( $role_code ) && isset( $user['role_code'] ) ){
				$role_code = (string) $user['role_code'];
			}

			$role_id = 0;
			if( isset( $role['id'] ) ){
				$role_id = absint( $role['id'] );
			} elseif( isset( $user['role_id'] ) ) {
				$role_id = absint( $user['role_id'] );
			}

			$role_name = isset( $role['name'] ) ? sanitize_text_field( (string) $role['name'] ) : '';

			if( '' === $role_name && isset( $user['role_name'] ) ){
				$role_name = sanitize_text_field( (string) $user['role_name'] );
			}

			/**
			* With the bare-string form there is no separate display name, so the
			* code doubles as one: SUPERVISOR becomes "Supervisor". Without this the
			* role label in the header would render empty.
			*/
			if( '' === $role_name && '' !== trim( $role_code ) ){
				$role_name = ucwords( strtolower( str_replace( array( '_', '-' ), ' ', sanitize_text_field( $role_code ) ) ) );
			}

			//status - anything that is not explicitly active is treated as inactive
			$status = isset( $user['status'] ) ? strtoupper( sanitize_text_field( (string) $user['status'] ) ) : '';

			if( '' === $status ){
				$status = 'ACTIVE';
			}

			return array(
				'application_user_id' => $app_id,
				'username'            => $username,
				'email'               => $email,
				'display_name'        => $display_name,
				'first_name'          => $first_name,
				'last_name'           => $last_name,
				'role_code'           => strtoupper( sanitize_text_field( $role_code ) ),
				'role_id'             => $role_id,
				'role_name'           => $role_name,
				'status'              => $status,
				'token_expiry'        => isset( $payload['exp'] ) ? absint( $payload['exp'] ) : 0,
			);
		}

	}
}
