<?php
/**
* SSO_View_As
*
* Role preview switcher - the "VIEWING AS" control in the site header.
*
* Lets a user see the knowledge base as a lower role would see it, so a Manager
* can check what an Agent actually gets. Two rules define the whole feature:
*
*  1. A user may only preview their own role or one BELOW it. Never above.
*     This is enforced server side on every request, not just by hiding buttons -
*     a crafted request must fail, not merely be inconvenient.
*
*  2. Previewing changes what content is VISIBLE, never what the user can DO.
*     The WordPress role and its capabilities are untouched, so a Manager
*     previewing as Agent still cannot be tricked into losing access, and an
*     Agent cannot gain any.
*
* The distinction matters: this is a visibility filter, not an impersonation
* system. Capability checks (edit_post, manage_options) deliberately still see
* the real role.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_View_As' ) ){

	class SSO_View_As {

		//where the current preview is stored, per user
		const META_KEY = '_company_view_as_role';

		//query var and nonce action for the switch links
		const QUERY_VAR = 'company_view_as';
		const NONCE      = 'company_view_as';

		//Constructor
		function __construct(){
			add_action( 'init', array( $this, 'handle_switch' ) );
		}

		/**
		* The role hierarchy, most privileged first.
		*
		* Position in this list is what "above" and "below" mean. It is derived
		* from the SSO role map so the two cannot drift apart, with a filter for
		* sites that add roles.
		*
		* @return (Array) Role slugs, highest privilege first
		*/
		public static function get_hierarchy(){
			/**
			* Order follows the application's own hierarchy from the spec:
			* ADMIN > DIRECTOR > MANAGER > SUPERVISOR > AGENT
			*/
			$codes = array( 'ADMIN', 'DIRECTOR', 'MANAGER', 'SUPERVISOR', 'AGENT' );

			$settings = SSO_Settings::all();
			$map      = isset( $settings['role_map'] ) && is_array( $settings['role_map'] ) ? $settings['role_map'] : SSO_Settings::default_role_map();

			/**
			* The top of the hierarchy is the portal's ADMIN, the Training Admin front
			* end role. The map is resolved through SSO_Roles so a stale value such as
			* "administrator" can never put the WordPress role in the switcher; the
			* site's own administrators (no hierarchy role) still get the top of it.
			*/
			$map['ADMIN'] = SSO_Roles::map( 'ADMIN' );

			$hierarchy = array();

			foreach( $codes as $code ){
				if( isset( $map[ $code ] ) && get_role( $map[ $code ] ) ){
					$hierarchy[] = $map[ $code ];
				}
			}

			//de-duplicate: two codes may map to the same WordPress role
			$hierarchy = array_values( array_unique( $hierarchy ) );

			return apply_filters( 'company_view_as_hierarchy', $hierarchy );
		}

		/**
		* Short labels for the switcher buttons, as in the design.
		* @return (Array) role slug => short label
		*/
		public static function get_labels(){
			$labels = array(
				'administrator' => __( 'Admin', 'knowall-child' ),
				'training_admin' => __( 'Admin', 'knowall-child' ),
				'director'      => __( 'Dir', 'knowall-child' ),
				'manager'       => __( 'Mgr', 'knowall-child' ),
				'supervisor'    => __( 'Sup', 'knowall-child' ),
				'agent'         => __( 'Agent', 'knowall-child' ),
			);

			return apply_filters( 'company_view_as_labels', $labels );
		}

		/**
		* A role's position in the hierarchy. Lower index means more privileged.
		*
		* @param (String) $role Role slug
		* @return (Int) Index, or -1 when the role is not in the hierarchy
		*/
		public static function get_rank( $role ){
			$index = array_search( sanitize_key( $role ), self::get_hierarchy(), true );

			return ( false === $index ) ? -1 : (int) $index;
		}

		/**
		* The user's real, highest ranked role - the ceiling for previewing.
		*
		* A user may hold several roles; the most privileged one decides what
		* they may preview.
		*
		* @param (Int) $user_id Optional user ID, defaults to current
		* @return (String) Role slug, or empty string
		*/
		public static function get_effective_role( $user_id = 0 ){
			$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

			if( !$user_id ){
				return '';
			}

			$user = get_userdata( $user_id );

			if( !$user ){
				return '';
			}

			$best      = '';
			$best_rank = PHP_INT_MAX;

			foreach( (array) $user->roles as $role ){
				$rank = self::get_rank( $role );

				//not part of the hierarchy - ignore for ranking purposes
				if( $rank < 0 ){
					continue;
				}

				if( $rank < $best_rank ){
					$best      = $role;
					$best_rank = $rank;
				}
			}

			/**
			* A WordPress administrator who is not in the SSO hierarchy still
			* gets the top of it, so site owners can use the switcher.
			*/
			if( '' === $best && user_can( $user_id, 'manage_options' ) ){
				$hierarchy = self::get_hierarchy();
				$best      = !empty( $hierarchy ) ? $hierarchy[0] : '';
			}

			return $best;
		}

		/**
		* The roles a user is allowed to preview: their own, and everything below.
		*
		* This is the authorisation function. Both the UI and the switch handler
		* consult it, so what is offered and what is accepted cannot diverge.
		*
		* @param (Int) $user_id Optional user ID, defaults to current
		* @return (Array) Role slugs, highest first
		*/
		public static function get_allowed_roles( $user_id = 0 ){
			$own = self::get_effective_role( $user_id );

			if( '' === $own ){
				return array();
			}

			$hierarchy = self::get_hierarchy();
			$rank      = self::get_rank( $own );

			if( $rank < 0 ){
				return array();
			}

			//everything from the user's own rank downwards
			$allowed = array_slice( $hierarchy, $rank );

			return apply_filters( 'company_view_as_allowed_roles', $allowed, $user_id, $own );
		}

		/**
		* Whether a user may preview as a given role.
		*
		* @param (String) $role Role slug
		* @param (Int) $user_id Optional user ID
		* @return (Bool) True when permitted
		*/
		public static function can_view_as( $role, $user_id = 0 ){
			$role = sanitize_key( $role );

			if( '' === $role ){
				return false;
			}

			return in_array( $role, self::get_allowed_roles( $user_id ), true );
		}

		/**
		* The role currently being previewed, or the user's own when none.
		*
		* Re-validated on every read: a stored preview that is no longer allowed -
		* because the user was demoted, or the hierarchy changed - is discarded
		* rather than honoured.
		*
		* @param (Int) $user_id Optional user ID
		* @return (String) Role slug
		*/
		public static function get_current_role( $user_id = 0 ){
			$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

			if( !$user_id ){
				return '';
			}

			$own    = self::get_effective_role( $user_id );
			$stored = sanitize_key( (string) get_user_meta( $user_id, self::META_KEY, true ) );

			if( '' === $stored || $stored === $own ){
				return $own;
			}

			//a stale or now-forbidden preview is cleared, not obeyed
			if( !self::can_view_as( $stored, $user_id ) ){
				delete_user_meta( $user_id, self::META_KEY );

				return $own;
			}

			return $stored;
		}

		/**
		* Whether the user is currently previewing a role other than their own.
		* @param (Int) $user_id Optional user ID
		* @return (Bool) True while previewing
		*/
		public static function is_previewing( $user_id = 0 ){
			$user_id = $user_id ? absint( $user_id ) : get_current_user_id();

			if( !$user_id ){
				return false;
			}

			return ( self::get_current_role( $user_id ) !== self::get_effective_role( $user_id ) );
		}

		/**
		* Handle a switch request.
		*
		* Guarded by a nonce and by can_view_as(). The nonce stops another site
		* changing a logged in user's view through a crafted link; can_view_as
		* stops the user themselves requesting a role above their own.
		*/
		function handle_switch(){
			if( !isset( $_GET[ self::QUERY_VAR ] ) ){
				return;
			}

			if( !is_user_logged_in() ){
				return;
			}

			$requested = sanitize_key( wp_unslash( $_GET[ self::QUERY_VAR ] ) );
			$nonce     = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ) : '';

			if( !wp_verify_nonce( $nonce, self::NONCE ) ){
				return;
			}

			$user_id = get_current_user_id();

			//"reset" returns the user to their own role
			if( 'reset' === $requested ){
				delete_user_meta( $user_id, self::META_KEY );
				$this->redirect_back();
			}

			/**
			* The authorisation check. A request for a role above the user's own
			* is refused here, so hiding the button in the UI is a convenience
			* rather than the control.
			*/
			if( !self::can_view_as( $requested, $user_id ) ){
				if( class_exists( 'SSO_Log' ) ){
					SSO_Log::failure( 'view_as', array(
						'user_id' => $user_id,
						'role'    => $requested,
						'message' => 'Refused: not at or below the user\'s own role',
					) );
				}

				$this->redirect_back();
			}

			$own = self::get_effective_role( $user_id );

			if( $requested === $own ){
				delete_user_meta( $user_id, self::META_KEY );
			} else {
				update_user_meta( $user_id, self::META_KEY, $requested );
			}

			if( class_exists( 'SSO_Log' ) ){
				SSO_Log::success( 'view_as', array(
					'user_id' => $user_id,
					'role'    => $requested,
					'message' => ( $requested === $own ) ? 'Reset to own role' : 'Previewing as ' . $requested,
				) );
			}

			$this->redirect_back();
		}

		/**
		* Return to the page the switch was made from, without the query args.
		*/
		private function redirect_back(){
			$referer = wp_get_referer();

			$target = $referer ? $referer : home_url( '/' );

			//strip our own args so a refresh does not re-trigger the switch
			$target = remove_query_arg( array( self::QUERY_VAR, '_wpnonce' ), $target );

			wp_safe_redirect( $target );
			exit;
		}

		/**
		* The URL that switches to a role.
		* @param (String) $role Role slug, or 'reset'
		* @return (String) URL
		*/
		public static function get_switch_url( $role ){
			$url = add_query_arg( self::QUERY_VAR, sanitize_key( $role ), home_url( '/' ) );

			return wp_nonce_url( $url, self::NONCE );
		}

	}
}
