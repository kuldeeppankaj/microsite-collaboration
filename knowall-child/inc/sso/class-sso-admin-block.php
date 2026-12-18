<?php
/**
* SSO_Admin_Block
*
* Keeps users who arrived from the training portal out of the WordPress dashboard.
*
* The role ceiling in SSO_Roles stops a portal user from holding a role that can
* manage the site, but even the lowest role (read) is allowed to open
* /wp-admin/ - the dashboard landing page and the profile screen. A portal user
* has no business there: their account lives in the application, and the
* WordPress dashboard is for accounts created in WordPress.
*
* This is the second layer. It does not depend on the role being right, so it
* still protects the dashboard if a role is ever misconfigured.
*
* Scope is deliberately narrow:
*
*  - only portal users are affected, recognised by application_user_id, the same
*    test the rest of the SSO module uses. Accounts created in WordPress -
*    administrators included - never carry it.
*  - admin-ajax.php and admin-post.php stay reachable. They live inside wp-admin
*    but exist for the front end: live search, voting and form handlers all go
*    through them.
*  - REST, cron and WP-CLI are not touched.
*  - a user who can manage_options is never blocked. That only happens when
*    SSO_Roles refused to demote a portal administrator because no administrator
*    created in WordPress exists, and locking that account out of the dashboard
*    would leave nobody able to fix the site.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Admin_Block' ) ){

	class SSO_Admin_Block {

		//wp-admin entry points that exist for the front end
		const FRONT_END_SCRIPTS = array( 'admin-ajax.php', 'admin-post.php' );

		//Constructor
		function __construct(){
			/**
			* init, not just admin_init. WordPress refuses some dashboard pages itself
			* (Settings, post lists) with a bare 403 before admin_init is reached, so
			* hooking only there would leave those pages answering differently from the
			* rest. At init - priority 20, once the current user is resolved - every
			* wp-admin request gets the same redirect.
			*
			* admin_init stays as a fallback for anything that loads wp-admin late.
			*/
			add_action( 'init', array( $this, 'maybe_block' ), 20 );
			add_action( 'admin_init', array( $this, 'maybe_block' ), 1 );
		}

		/**
		* Send a portal user away from the dashboard.
		* @return (Void)
		*/
		function maybe_block(){
			//init also runs on the front end, which this class has nothing to say about
			if( !is_admin() ){
				return;
			}

			if( !self::should_block() ){
				return;
			}

			$user_id = get_current_user_id();

			if( class_exists( 'SSO_Log' ) ){
				SSO_Log::record( 'admin_block', 'failure', array(
					'user_id' => $user_id,
					'subject' => (string) get_user_meta( $user_id, SSO_Users::META_APP_ID, true ),
					'message' => 'Portal user kept out of wp-admin: ' . self::current_script(),
				) );
			}

			/**
			* Where the user is sent. The site home by default - the same page a
			* portal user lands on after signing in - and filterable for a site that
			* wants somewhere else.
			*/
			$destination = apply_filters( 'company_sso_admin_block_redirect', home_url( '/' ), $user_id );

			wp_safe_redirect( $destination );
			exit;
		}

		/**
		* Whether the current admin request should be turned away.
		*
		* Separate from maybe_block() so the decision can be tested without a
		* redirect ending the process.
		*
		* @return (Bool) True when the request must not reach the dashboard
		*/
		public static function should_block(){
			//the front end uses these two, so they have to keep working
			if( in_array( self::current_script(), self::FRONT_END_SCRIPTS, true ) ){
				return false;
			}

			if( wp_doing_ajax() || wp_doing_cron() || defined( 'WP_CLI' ) ){
				return false;
			}

			if( !is_user_logged_in() ){
				return false;
			}

			if( !class_exists( 'SSO_Users' ) ){
				return false;
			}

			$user_id = get_current_user_id();

			//accounts created in WordPress have no application id and are never affected
			if( !SSO_Users::is_sso_user( $user_id ) ){
				return false;
			}

			//see the class comment: never lock out the last way into the dashboard
			if( user_can( $user_id, 'manage_options' ) ){
				return false;
			}

			return (bool) apply_filters( 'company_sso_block_admin', true, $user_id );
		}

		/**
		* The wp-admin script being requested, e.g. index.php or admin-ajax.php.
		* @return (String) File name
		*/
		private static function current_script(){
			global $pagenow;

			if( !empty( $pagenow ) ){
				return (string) $pagenow;
			}

			$script = isset( $_SERVER['SCRIPT_NAME'] ) ? (string) wp_unslash( $_SERVER['SCRIPT_NAME'] ) : '';

			return basename( $script );
		}

	}
}
