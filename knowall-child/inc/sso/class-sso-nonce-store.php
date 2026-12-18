<?php
/**
* SSO_Nonce_Store
*
* Single-use token enforcement.
*
* A signed JWT is valid until it expires, so anything that can read one - a
* browser history entry, a server access log, a referrer header, a proxy - can
* replay it and log in as that user. Recording each token's jti and refusing a
* second use closes that window: a leaked token is already spent.
*
* Storage is a dedicated table rather than options or transients, because:
*   - the claim must be atomic. Two simultaneous requests with the same token
*     must not both succeed, which a UNIQUE index guarantees and a read-then-
*     write against an option cannot.
*   - rows expire, so the table stays small and self-cleaning.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Nonce_Store' ) ){

	class SSO_Nonce_Store {

		//bumped when the schema changes, to trigger dbDelta on the next load
		const DB_VERSION        = '1';
		const DB_VERSION_OPTION = 'company_sso_nonce_db_version';

		//how long a consumed jti is remembered - see maybe_install()
		const RETENTION = 7200;

		//Constructor
		function __construct(){
			add_action( 'init', array( $this, 'maybe_install' ) );

			//prune expired rows daily
			add_action( 'company_sso_prune_nonces', array( $this, 'prune' ) );

			if( !wp_next_scheduled( 'company_sso_prune_nonces' ) ){
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'company_sso_prune_nonces' );
			}
		}

		/**
		* The table name, with the site prefix.
		* @return (String) Table name
		*/
		public static function table(){
			global $wpdb;

			return $wpdb->prefix . 'company_sso_nonces';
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
			* jti is the primary key: the UNIQUE constraint is what makes the
			* claim atomic. A second INSERT for the same jti fails at the
			* database level, so two concurrent requests cannot both win.
			*
			* expires_at is the token's own exp. A jti only needs remembering
			* until the token would have expired anyway - after that the expiry
			* check rejects it regardless.
			*/
			$sql = "CREATE TABLE {$table} (
				jti varchar(191) NOT NULL,
				subject varchar(191) NOT NULL DEFAULT '',
				used_at bigint(20) unsigned NOT NULL DEFAULT 0,
				expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (jti),
				KEY expires_at (expires_at)
			) {$collate};";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );

			update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		}

		/**
		* Claim a token id for one-time use.
		*
		* Returns true only for the FIRST caller. Every later attempt with the
		* same jti returns false, whether it arrives a second or an hour later.
		*
		* @param (String) $jti The token's jti claim
		* @param (String) $subject The token's sub claim, for auditing
		* @param (Int) $expires_at The token's exp claim
		* @return (Bool) True when this call claimed it
		*/
		public static function claim( $jti, $subject = '', $expires_at = 0 ){
			global $wpdb;

			$jti = trim( (string) $jti );

			if( '' === $jti ){
				return false;
			}

			//keys longer than the column would be silently truncated, which
			//would let two different tokens collide - hash instead
			if( strlen( $jti ) > 191 ){
				$jti = 'sha256:' . hash( 'sha256', $jti );
			}

			$table = self::table();

			/**
			* A plain INSERT, relying on the primary key to reject duplicates.
			* $wpdb->insert() returns false on the resulting duplicate-key error,
			* which is exactly the signal needed - no SELECT-then-INSERT race.
			*
			* Errors are suppressed so a duplicate does not surface as a database
			* warning; the return value carries the outcome.
			*/
			$suppress = $wpdb->suppress_errors( true );

			$inserted = $wpdb->insert(
				$table,
				array(
					'jti'        => $jti,
					'subject'    => substr( (string) $subject, 0, 191 ),
					'used_at'    => time(),
					'expires_at' => absint( $expires_at ),
				),
				array( '%s', '%s', '%d', '%d' )
			);

			$wpdb->suppress_errors( $suppress );

			return ( false !== $inserted );
		}

		/**
		* Whether a jti has already been used. Informational only - use claim()
		* to actually consume it, since this check is not atomic.
		* @param (String) $jti The token id
		* @return (Bool) True when already recorded
		*/
		public static function is_used( $jti ){
			global $wpdb;

			$jti = trim( (string) $jti );

			if( '' === $jti ){
				return false;
			}

			if( strlen( $jti ) > 191 ){
				$jti = 'sha256:' . hash( 'sha256', $jti );
			}

			$table = self::table();

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT jti FROM {$table} WHERE jti = %s LIMIT 1", $jti ) );

			return !empty( $found );
		}

		/**
		* Delete rows whose token has expired, plus a retention margin.
		*
		* Once a token's own exp has passed, the expiry check rejects it anyway,
		* so remembering its jti adds nothing. The margin covers clock skew.
		*/
		public static function prune(){
			global $wpdb;

			$table  = self::table();
			$cutoff = time() - self::RETENTION;

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at > 0 AND expires_at < %d", $cutoff ) );

			//rows with no expiry recorded fall back to used_at
			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at = 0 AND used_at < %d", $cutoff ) );
		}

		/**
		* Number of recorded tokens, for the settings screen.
		* @return (Int) Row count
		*/
		public static function count(){
			global $wpdb;

			$table = self::table();

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}

	}
}
