<?php
/**
* SSO_Handoff
*
* One-time login codes, for the case where the main application calls the SSO
* endpoint from its own server rather than from the user's browser.
*
* The problem this solves: a WordPress session is a cookie, and a cookie is
* delivered to whoever made the HTTP request. When the application's server posts
* the token, the Set-Cookie header arrives at the application's server, which
* cannot pass it to the user's browser - so the user is provisioned but lands
* logged out.
*
* The fix is to move the cookie-setting moment into a request the browser makes
* itself. The endpoint returns a short lived, single use code instead of a
* session; the application redirects the browser to a URL carrying that code; and
* the browser's own request is what receives the cookie.
*
* This is the authorization code exchange that OAuth uses, for the same reason.
* The code is a random lookup key - it carries no user data and no signature, so
* it is not a credential in its own right and reveals nothing if observed. The
* JWT itself never reaches the browser at all, which is why this is preferable to
* putting the token in a URL.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Handoff' ) ){

	class SSO_Handoff {

		//bumped when the schema changes, to trigger dbDelta on the next load
		const DB_VERSION        = '1';
		const DB_VERSION_OPTION = 'company_sso_handoff_db_version';

		/**
		* How long a code stays valid.
		*
		* Deliberately short. The only thing that happens between issuing the code
		* and redeeming it is one HTTP redirect, which takes milliseconds, so a
		* minute is generous. A short window limits the value of a code observed in
		* a proxy log or a browser's history.
		*/
		const TTL = 60;

		//Constructor
		function __construct(){
			add_action( 'init', array( $this, 'maybe_install' ) );

			//expired codes are useless, so they are cleared out hourly
			add_action( 'company_sso_prune_handoff', array( $this, 'prune' ) );

			if( !wp_next_scheduled( 'company_sso_prune_handoff' ) ){
				wp_schedule_event( time() + ( 10 * MINUTE_IN_SECONDS ), 'hourly', 'company_sso_prune_handoff' );
			}
		}

		/**
		* The table name, with the site prefix.
		* @return (String) Table name
		*/
		public static function table(){
			global $wpdb;

			return $wpdb->prefix . 'company_sso_handoff';
		}

		/**
		* Create or update the table when the schema version changes.
		*/
		function maybe_install(){
			if( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ){
				return;
			}

			global $wpdb;

			$table   = self::table();
			$collate = $wpdb->get_charset_collate();

			/**
			* code is the primary key, which is what makes redemption atomic: the
			* DELETE that consumes a code either affects one row or none, so two
			* simultaneous requests cannot both succeed with the same code.
			*
			* Only a user id is stored. The token is not kept - it has already been
			* verified and consumed by the time a code exists, and storing it would
			* leave a reusable credential in the database.
			*/
			$sql = "CREATE TABLE {$table} (
				code varchar(64) NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				token_expiry bigint(20) unsigned NOT NULL DEFAULT 0,
				issued_at bigint(20) unsigned NOT NULL DEFAULT 0,
				expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (code),
				KEY expires_at (expires_at)
			) {$collate};";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );

			update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		}

		/**
		* Issue a code for a user who has just been authenticated.
		*
		* @param (Int) $user_id The provisioned WordPress user
		* @param (Int) $token_expiry The token's exp claim, carried through so the
		*                            session inherits the application's own expiry
		* @return (String|WP_Error) The code, or an error if it could not be stored
		*/
		public static function issue( $user_id, $token_expiry = 0 ){
			$user_id = absint( $user_id );

			if( !$user_id ){
				return new WP_Error( 'sso_handoff_no_user', __( 'A login code needs a user.', 'knowall-child' ) );
			}

			global $wpdb;

			$now = time();

			/**
			* 32 bytes from the CSPRNG, hex encoded. Long enough that guessing is
			* not a concern even without the expiry, and random_bytes throws rather
			* than silently falling back to a weak source.
			*/
			try {
				$code = bin2hex( random_bytes( 32 ) );
			} catch( Exception $e ) {
				return new WP_Error( 'sso_handoff_no_entropy', __( 'A login code could not be generated.', 'knowall-child' ) );
			}

			$stored = $wpdb->insert(
				self::table(),
				array(
					'code'         => $code,
					'user_id'      => $user_id,
					'token_expiry' => absint( $token_expiry ),
					'issued_at'    => $now,
					'expires_at'   => $now + self::TTL,
				),
				array( '%s', '%d', '%d', '%d', '%d' )
			);

			if( !$stored ){
				return new WP_Error( 'sso_handoff_not_stored', __( 'A login code could not be stored.', 'knowall-child' ) );
			}

			return $code;
		}

		/**
		* Redeem a code, consuming it.
		*
		* The row is deleted first and the delete's own return value decides the
		* outcome. Reading the row and then deleting it would leave a window in
		* which two requests could both read the same code before either deleted
		* it; deleting first means only one caller can ever see a row count of 1.
		*
		* @param (String) $code The code from the URL
		* @return (Array|WP_Error) { user_id, token_expiry }
		*/
		public static function redeem( $code ){
			$code = trim( (string) $code );

			//validated before it reaches the database, since the format is fixed
			if( '' === $code || !preg_match( '/^[a-f0-9]{64}$/', $code ) ){
				return new WP_Error( 'sso_handoff_bad_code', __( 'This sign-in link is not valid.', 'knowall-child' ) );
			}

			global $wpdb;

			$table = self::table();

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT user_id, token_expiry, expires_at FROM {$table} WHERE code = %s",
				$code
			) );

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			$claimed = $wpdb->query( $wpdb->prepare(
				"DELETE FROM {$table} WHERE code = %s",
				$code
			) );

			if( !$row || 1 !== (int) $claimed ){
				return new WP_Error( 'sso_handoff_used', __( 'This sign-in link has already been used. Please sign in again from the application.', 'knowall-child' ) );
			}

			if( time() > (int) $row->expires_at ){
				return new WP_Error( 'sso_handoff_expired', __( 'This sign-in link has expired. Please sign in again from the application.', 'knowall-child' ) );
			}

			//the user could have been deleted between issuing and redeeming
			if( !get_userdata( (int) $row->user_id ) ){
				return new WP_Error( 'sso_handoff_no_user', __( 'The account for this sign-in link no longer exists.', 'knowall-child' ) );
			}

			return array(
				'user_id'      => (int) $row->user_id,
				'token_expiry' => (int) $row->token_expiry,
			);
		}

		/**
		* The full URL the application should redirect the browser to.
		*
		* @param (String) $code The issued code
		* @return (String) An absolute URL on this site
		*/
		public static function url( $code ){
			/**
			* Built from home_url so it follows whichever domain the site is
			* installed on - local, staging or live - rather than being stored
			* anywhere that a copied database could carry across environments.
			*/
			return add_query_arg( 'code', rawurlencode( $code ), home_url( '/sso/complete' ) );
		}

		/**
		* Delete codes that can no longer be redeemed.
		* @return (Int) Rows removed
		*/
		public function prune(){
			global $wpdb;

			$table = self::table();

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			return (int) $wpdb->query( $wpdb->prepare(
				"DELETE FROM {$table} WHERE expires_at < %d",
				time()
			) );
		}

	}
}
