<?php
/**
* SSO_Users
*
* User Provisioning Module - Phases 5, 6 and 7 of the workflow.
*
* Finds a user by application_user_id, creates one if needed, keeps the profile
* in step with the application, and stores the metadata the rest of the system
* reads.
*
* Lookup is by application_user_id and never by email or username, because those
* change in the application while the id does not. Matching on email would also
* be a vulnerability: an application user whose email happened to equal an
* existing WordPress administrator's would take over that account.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Users' ) ){

	class SSO_Users {

		//meta keys, matching the Phase 7 table in the spec
		const META_APP_ID    = 'application_user_id';
		const META_ROLE_ID   = 'application_role_id';
		const META_ROLE_CODE = 'application_role_code';
		const META_ROLE_NAME = 'application_role_name';
		const META_STATUS    = 'account_status';
		const META_EXPIRY    = 'token_expiry';
		const META_LAST_SSO  = 'last_sso_login';

		/**
		* Find the WordPress user for an application user id.
		*
		* @param (String) $app_user_id The application's primary key
		* @return (WP_User|null) The user, or null
		*/
		public static function find( $app_user_id ){
			$app_user_id = trim( (string) $app_user_id );

			if( '' === $app_user_id ){
				return null;
			}

			$query = new WP_User_Query( array(
				'meta_key'   => self::META_APP_ID,
				'meta_value' => $app_user_id,
				'number'     => 2,
				'fields'     => 'all',
				//meta_query on a non-indexed value is the only option here; the
				//usermeta meta_key index keeps it cheap
				'count_total' => false,
			) );

			$found = $query->get_results();

			if( empty( $found ) ){
				return null;
			}

			/**
			* Two users sharing an application id means a provisioning bug or a
			* manual edit. Returning the oldest keeps behaviour deterministic
			* instead of depending on query order, and the caller logs it.
			*/
			if( count( $found ) > 1 ){
				usort( $found, function( $a, $b ){
					return $a->ID <=> $b->ID;
				} );
			}

			return $found[0];
		}

		/**
		* Create or update the WordPress user for a profile, then store the
		* metadata and apply the role.
		*
		* @param (Array) $profile Normalized profile from SSO_Profile_Client
		* @return (Array|WP_Error) { user_id, created, role } or an error
		*/
		public static function provision( array $profile ){
			$app_user_id = isset( $profile['application_user_id'] ) ? (string) $profile['application_user_id'] : '';

			if( '' === $app_user_id ){
				return new WP_Error( 'sso_no_app_id', __( 'The profile has no application user id.', 'knowall-child' ) );
			}

			$existing = self::find( $app_user_id );
			$created  = false;

			if( $existing ){
				$user_id = $existing->ID;
				$result  = self::update_user( $existing, $profile );

				if( is_wp_error( $result ) ){
					return $result;
				}
			} else {
				$user_id = self::create_user( $profile );

				if( is_wp_error( $user_id ) ){
					return $user_id;
				}

				$created = true;
			}

			self::store_meta( $user_id, $profile );

			$role = SSO_Roles::apply( $user_id, isset( $profile['role_code'] ) ? $profile['role_code'] : '' );

			/**
			* Fires after a user has been provisioned, for site specific
			* synchronisation - department, manager, custom fields:
			*
			*   add_action( 'company_sso_user_provisioned',
			*       function( $user_id, $profile, $created ){ ... }, 10, 3 );
			*/
			do_action( 'company_sso_user_provisioned', $user_id, $profile, $created );

			return array(
				'user_id' => $user_id,
				'created' => $created,
				'role'    => $role,
			);
		}

		/**
		* Create the WordPress user - Phase 6.
		*
		* @param (Array) $profile Normalized profile
		* @return (Int|WP_Error) The new user ID
		*/
		private static function create_user( array $profile ){
			$username = self::unique_username( $profile['username'] );

			/**
			* WordPress requires the email to be unique, so a collision fails the
			* whole registration.
			*
			* This is reachable now that an absent email is synthesized from the
			* username: two different application users both called "jdoe" would
			* produce the same address. Matching is by application_user_id, so a
			* collision here is always two distinct people, never the same person
			* arriving twice.
			*/
			$email = self::unique_email( $profile['email'], $username );

			/**
			* A long random password is generated and immediately discarded.
			*
			* Authentication lives entirely in the application, so this password
			* is never used, never sent, and never needs to be known. It exists
			* because wp_insert_user requires one, and it must be strong so the
			* account cannot be brute forced through wp-login.
			*/
			$password = wp_generate_password( 64, true, true );

			$user_id = wp_insert_user( array(
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => $password,
				'display_name' => $profile['display_name'],
				'nickname'     => $profile['display_name'],
				//stored as their own fields: the profile screen and author
				//templates read these rather than display_name
				'first_name'   => isset( $profile['first_name'] ) ? $profile['first_name'] : '',
				'last_name'    => isset( $profile['last_name'] ) ? $profile['last_name'] : '',
				//no role yet - SSO_Roles::apply sets it after the meta is stored
				'role'         => '',
			) );

			if( is_wp_error( $user_id ) ){
				return $user_id;
			}

			return (int) $user_id;
		}

		/**
		* Bring an existing user's profile back in step with the application.
		*
		* @param (WP_User) $user The existing user
		* @param (Array) $profile Normalized profile
		* @return (Bool|WP_Error) True on success
		*/
		private static function update_user( $user, array $profile ){
			$changes = array( 'ID' => $user->ID );

			//email, when it has changed and is not taken by a different account
			if( !empty( $profile['email'] ) && $profile['email'] !== $user->user_email ){
				$owner = email_exists( $profile['email'] );

				if( !$owner || (int) $owner === (int) $user->ID ){
					$changes['user_email'] = $profile['email'];
				}
			}

			if( !empty( $profile['display_name'] ) && $profile['display_name'] !== $user->display_name ){
				$changes['display_name'] = $profile['display_name'];
			}

			/**
			* Names are compared against the stored value so an unchanged profile
			* produces no write at all. A name cleared in the application is left
			* alone rather than blanked, since an absent field in the token is more
			* often "not sent" than "deliberately emptied".
			*/
			foreach( array( 'first_name', 'last_name' ) as $field ){
				if( !empty( $profile[ $field ] ) && $profile[ $field ] !== $user->$field ){
					$changes[ $field ] = $profile[ $field ];
				}
			}

			/**
			* user_login is deliberately never updated. WordPress treats it as
			* immutable, and changing it would break anything keyed on it. A
			* renamed user in the application keeps their original WordPress
			* login and is still found by application_user_id.
			*/

			if( count( $changes ) > 1 ){
				$result = wp_update_user( $changes );

				if( is_wp_error( $result ) ){
					return $result;
				}
			}

			return true;
		}

		/**
		* Store the Phase 7 metadata.
		*
		* @param (Int) $user_id The WordPress user ID
		* @param (Array) $profile Normalized profile
		*/
		private static function store_meta( $user_id, array $profile ){
			$user_id = absint( $user_id );

			update_user_meta( $user_id, self::META_APP_ID, (string) $profile['application_user_id'] );
			update_user_meta( $user_id, self::META_ROLE_ID, absint( isset( $profile['role_id'] ) ? $profile['role_id'] : 0 ) );
			update_user_meta( $user_id, self::META_ROLE_CODE, (string) ( isset( $profile['role_code'] ) ? $profile['role_code'] : '' ) );
			update_user_meta( $user_id, self::META_ROLE_NAME, (string) ( isset( $profile['role_name'] ) ? $profile['role_name'] : '' ) );
			update_user_meta( $user_id, self::META_STATUS, (string) ( isset( $profile['status'] ) ? $profile['status'] : 'ACTIVE' ) );
			/**
			* The session expiry is this site's own, not the token's.
			*
			* The token's exp claim says how long the token may be redeemed for, which
			* is a different question from how long someone may then browse - the
			* application keeps its tokens short lived (a couple of minutes) precisely
			* so a leaked one is worthless, and inheriting that as the session length
			* would sign everyone out moments after they arrived.
			*
			* Stamped once here and never extended, so the window is fixed from
			* sign-in. Set under Settings > SSO.
			*/
			update_user_meta( $user_id, self::META_EXPIRY, SSO_Settings::get_session_expiry() );
			update_user_meta( $user_id, self::META_LAST_SSO, time() );
		}

		/**
		* A username that is free, derived from the requested one.
		*
		* @param (String) $username The desired login
		* @return (String) A username not currently in use
		*/
		private static function unique_username( $username ){
			$username = sanitize_user( (string) $username, true );

			if( '' === $username ){
				$username = 'app_user';
			}

			if( !username_exists( $username ) ){
				return $username;
			}

			/**
			* Suffix until free. The existing holder is a different application
			* user - matching is by application_user_id, so this is a genuine
			* name collision between two people, not the same person twice.
			*/
			$base = $username;

			for( $i = 2; $i < 200; $i++ ){
				$candidate = $base . $i;

				if( !username_exists( $candidate ) ){
					return $candidate;
				}
			}

			//pathological case - fall back to something guaranteed unique
			return $base . '_' . wp_generate_password( 6, false, false );
		}

		/**
		* An email address not already used by another account.
		*
		* Mirrors unique_username. A taken address gets a +n tag on the local part
		* rather than a digit, so the result still reads as the same person's
		* address and stays valid.
		*
		* @param (String) $email The desired address
		* @param (String) $username Used to rebuild the address if it is unusable
		* @return (String) A free address
		*/
		private static function unique_email( $email, $username ){
			$email = sanitize_email( (string) $email );

			if( '' === $email || !is_email( $email ) ){
				//should not happen - the profile client guarantees an address
				$email = sanitize_email( strtolower( $username ) . '@' . SSO_Settings::get_email_domain() );
			}

			if( '' === $email || !email_exists( $email ) ){
				return $email;
			}

			$at = strrpos( $email, '@' );

			if( false === $at ){
				return $email;
			}

			$local  = substr( $email, 0, $at );
			$domain = substr( $email, $at + 1 );

			for( $i = 2; $i < 200; $i++ ){
				$candidate = sanitize_email( $local . '+' . $i . '@' . $domain );

				if( '' !== $candidate && is_email( $candidate ) && !email_exists( $candidate ) ){
					return $candidate;
				}
			}

			//pathological case - guaranteed unique
			return sanitize_email( $local . '+' . wp_generate_password( 6, false, false ) . '@' . $domain );
		}

		/**
		* Whether a user signed in through SSO, used by the session module so it
		* never logs out someone who authenticated through wp-login.
		* @param (Int) $user_id The user ID
		* @return (Bool) True for SSO provisioned users
		*/
		public static function is_sso_user( $user_id ){
			$app_id = get_user_meta( absint( $user_id ), self::META_APP_ID, true );

			return ( '' !== (string) $app_id );
		}

		/**
		* The stored token expiry for a user.
		* @param (Int) $user_id The user ID
		* @return (Int) Unix timestamp, or 0
		*/
		public static function get_token_expiry( $user_id ){
			return absint( get_user_meta( absint( $user_id ), self::META_EXPIRY, true ) );
		}

		/**
		* The stored account status for a user.
		* @param (Int) $user_id The user ID
		* @return (String) Status, defaulting to ACTIVE
		*/
		public static function get_status( $user_id ){
			$status = (string) get_user_meta( absint( $user_id ), self::META_STATUS, true );

			return ( '' !== $status ) ? strtoupper( $status ) : 'ACTIVE';
		}

	}
}
