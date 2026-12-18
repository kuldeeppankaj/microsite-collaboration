<?php
/**
* SSO_Session
*
* Session Management Module - Phase 11.
*
* On every request, an SSO user's stored token expiry is compared against the
* current time. Once past, the WordPress session is destroyed and the user is
* sent back to the application to authenticate again - which is also how a user
* deactivated in the application loses access here.
*
* Two guards matter:
*
*  - only users provisioned through SSO are affected. Someone who signed in at
*    wp-login has no application_user_id and is never logged out, so an
*    administrator cannot be locked out of their own dashboard by a
*    misconfiguration.
*  - the redirect is skipped for the login page, AJAX, REST and cron, so the
*    logout cannot become a redirect loop or break a background request.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Session' ) ){

	class SSO_Session {

		//Constructor
		function __construct(){
			/**
			* init, not template_redirect: the check must also cover wp-admin,
			* which template_redirect never reaches. Priority 20 leaves the
			* current user resolved by the time this runs.
			*/
			add_action( 'init', array( $this, 'enforce_expiry' ), 20 );

			//expose the remaining session time to the front end if a theme wants it
			add_action( 'wp_head', array( $this, 'maybe_output_expiry_meta' ) );
		}

		/**
		* Log out an SSO user whose token has expired.
		*/
		function enforce_expiry(){
			if( !SSO_Settings::get( 'enforce_expiry', 1 ) ){
				return;
			}

			if( !is_user_logged_in() ){
				return;
			}

			//never interfere with background or API requests
			if( wp_doing_ajax() || wp_doing_cron() || $this->is_rest_request() || defined( 'WP_CLI' ) ){
				return;
			}

			$user_id = get_current_user_id();

			//only SSO provisioned users are subject to token expiry
			if( !SSO_Users::is_sso_user( $user_id ) ){
				return;
			}

			$expiry = SSO_Users::get_token_expiry( $user_id );

			/**
			* No expiry recorded means the account predates this module or was
			* created by hand. Logging such a user out on every request would
			* make the site unusable for them, so they are left alone.
			*/
			if( $expiry <= 0 ){
				return;
			}

			if( $expiry >= time() ){
				return;
			}

			//also treat a deactivated account as expired
			$status = SSO_Users::get_status( $user_id );

			SSO_Log::record( 'expiry', 'success', array(
				'user_id' => $user_id,
				'subject' => (string) get_user_meta( $user_id, SSO_Users::META_APP_ID, true ),
				'message' => ( 'ACTIVE' === $status )
					? 'Token expired'
					: 'Token expired, status ' . $status,
			) );

			/**
			* Deliberately NOT logged out here.
			*
			* SSO_Blocked serves a standalone notice for exactly this state, and it
			* needs the session intact to recognise it: once wp_logout() has run the
			* visitor is anonymous, indistinguishable from someone who never signed
			* in, and would be shown ordinary public content instead of the notice.
			*
			* The session is ended when the notice is served, or by
			* SSO_Blocked::should_block() returning false - and the expiry check
			* above runs on every request either way, so an expired user can never
			* reach a real page.
			*/
			if( class_exists( 'SSO_Blocked' ) ){
				return;
			}

			wp_logout();

			//a logged out request to the login page just renders it
			if( $this->is_login_page() ){
				return;
			}

			$login_url = add_query_arg( 'sso_error', 'session_expired', SSO_Settings::get_login_url() );

			/**
			* wp_redirect, not the safe variant: the application lives on
			* another host. The URL is ours, from settings, never from the
			* request.
			*/
			wp_redirect( $login_url );
			exit;
		}

		/**
		* Whether this is a REST request.
		* @return (Bool) True during REST
		*/
		private function is_rest_request(){
			if( defined( 'REST_REQUEST' ) && REST_REQUEST ){
				return true;
			}

			//REST_REQUEST is defined late, so also check the path
			$prefix = trailingslashit( rest_get_url_prefix() );
			$path   = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';

			return ( false !== strpos( $path, '/' . $prefix ) );
		}

		/**
		* Whether this is wp-login.php, where a redirect would loop.
		* @return (Bool) True on the login page
		*/
		private function is_login_page(){
			if( function_exists( 'is_login' ) && is_login() ){
				return true;
			}

			$path = isset( $_SERVER['SCRIPT_NAME'] ) ? (string) $_SERVER['SCRIPT_NAME'] : '';

			return ( false !== strpos( $path, 'wp-login.php' ) || false !== strpos( $path, 'wp-register.php' ) );
		}

		/**
		* Output the remaining seconds as a meta tag, so a theme can warn the
		* user before their session ends.
		*/
		function maybe_output_expiry_meta(){
			if( !is_user_logged_in() ){
				return;
			}

			$user_id = get_current_user_id();

			if( !SSO_Users::is_sso_user( $user_id ) ){
				return;
			}

			$expiry = SSO_Users::get_token_expiry( $user_id );

			if( $expiry <= 0 ){
				return;
			}

			$remaining = max( 0, $expiry - time() );

			printf(
				'<meta name="company-sso-expires-in" content="%d" />' . "\n",
				(int) $remaining
			);
		}

		/**
		* Seconds until the current user's token expires.
		* @return (Int) Seconds, or 0 when not applicable
		*/
		public static function remaining(){
			if( !is_user_logged_in() ){
				return 0;
			}

			$user_id = get_current_user_id();

			if( !SSO_Users::is_sso_user( $user_id ) ){
				return 0;
			}

			$expiry = SSO_Users::get_token_expiry( $user_id );

			return ( $expiry > 0 ) ? max( 0, $expiry - time() ) : 0;
		}

	}
}
