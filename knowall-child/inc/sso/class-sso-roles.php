<?php
/**
* SSO_Roles
*
* Role Mapping Module.
*
* Translates the application's role code into a WordPress role slug, using the
* map from the settings screen.
*
* The important part is what this class refuses to do. A role code arrives from
* outside, so mapping it must never be able to hand out capabilities the site
* owner has not explicitly granted:
*
*  - only codes present in the configured map are honoured; anything else falls
*    back to the configured default role
*  - the target must be a role that actually exists, so a typo cannot leave a
*    user with no role at all
*  - administrator, and any role able to manage the site, is never assigned: a
*    code that would resolve to one lands on the front end ceiling (Director)
*    instead. Dashboard access belongs to accounts created in WordPress, not to
*    users arriving from the training portal.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Roles' ) ){

	class SSO_Roles {

		/**
		* The front end role for the portal's ADMIN. "Training Admin" in the
		* WordPress back end, "Admin" wherever the site shows it to visitors. It sits
		* above Director and, like every portal role, never opens the dashboard.
		*/
		const TRAINING_ADMIN = 'training_admin';

		/**
		* Create the Training Admin role if it does not exist yet.
		*
		* Same capabilities as the other front end roles (read only) - it is
		* deliberately NOT given manage_options or anything else that opens wp-admin.
		* Idempotent, and never touches the role once it exists so edits made in a
		* role editor are kept.
		*
		* @return (Void)
		*/
		public static function ensure_role(){
			if( !get_role( self::TRAINING_ADMIN ) ){
				add_role( self::TRAINING_ADMIN, __( 'Training Admin', 'knowall-child' ), array(
					'read'    => true,
					'level_0' => true,
				) );
			}
		}

		/**
		* Whether the current user holds the Training Admin role.
		*
		* Used where the site gates something to "administrators only": portal admins
		* used to be real administrators and passed those checks, now they are
		* Training Admins and must keep passing them without gaining dashboard access.
		*
		* @return (Bool) True for a signed in Training Admin
		*/
		public static function current_user_is_training_admin(){
			if( !is_user_logged_in() ){
				return false;
			}

			return in_array( self::TRAINING_ADMIN, (array) wp_get_current_user()->roles, true );
		}

		/**
		* Resolve an application role code to a WordPress role slug.
		*
		* @param (String) $code The application role code, e.g. SUPERVISOR
		* @return (String) A WordPress role slug that exists
		*/
		public static function map( $code ){
			$code = strtoupper( trim( (string) $code ) );

			$settings = SSO_Settings::all();
			$map      = isset( $settings['role_map'] ) && is_array( $settings['role_map'] ) ? $settings['role_map'] : array();

			$role = isset( $map[ $code ] ) ? $map[ $code ] : '';

			//unmapped code - use the configured default rather than guessing
			if( '' === $role ){
				$role = isset( $settings['default_role'] ) ? $settings['default_role'] : 'subscriber';
			}

			$role = sanitize_key( $role );

			/**
			* Last chance for a site to override the decision, e.g. to force
			* every SSO user to a read-only role regardless of the token:
			*
			*   add_filter( 'company_sso_mapped_role', function( $role, $code ){
			*       return 'agent';
			*   }, 10, 2 );
			*/
			$role = sanitize_key( apply_filters( 'company_sso_mapped_role', $role, $code, $map ) );

			/**
			* A role that does not exist would strip the user of every
			* capability, so fall back to subscriber - the least privileged
			* role WordPress always has.
			*/
			if( '' === $role || !get_role( $role ) ){
				$role = get_role( 'subscriber' ) ? 'subscriber' : '';
			}

			/**
			* The ceiling. A user arriving from the training portal is a front end
			* user and never receives a role that can open the WordPress dashboard -
			* administrator, or any role carrying manage_options - however the map,
			* a constant or the filter above resolved it. The highest portal role
			* (the app's ADMIN) lands on the most privileged front end role instead,
			* see ceiling().
			*
			* This is deliberately not filterable: the point is that nothing coming
			* from outside can switch it off. Dashboard access is for accounts created
			* in WordPress, which never pass through this class.
			*/
			if( !self::is_assignable( $role ) ){
				$role = self::ceiling();
			}

			return $role;
		}

		/**
		* Whether a role may be handed out to a portal user.
		*
		* Administrator and anything able to manage the site are refused, so a
		* portal user can only ever be a front end role.
		*
		* @param (String) $role Role slug
		* @return (Bool) True when the role exists and is a front end role
		*/
		public static function is_assignable( $role ){
			$role = sanitize_key( (string) $role );

			if( '' === $role || 'administrator' === $role ){
				return false;
			}

			$object = get_role( $role );

			if( !$object ){
				return false;
			}

			//any role that can administer the site is as good as administrator
			foreach( array( 'manage_options', 'edit_users', 'promote_users', 'install_plugins', 'switch_themes' ) as $capability ){
				if( $object->has_cap( $capability ) ){
					return false;
				}
			}

			return true;
		}

		/**
		* The most privileged role a portal user can hold.
		*
		* Training Admin, the portal's ADMIN. Falls back to Director, the configured
		* default role and then to the least privileged roles if it does not exist,
		* so the result is always a real, assignable role.
		*
		* @return (String) Role slug
		*/
		public static function ceiling(){
			$settings   = SSO_Settings::all();
			$candidates = array( self::TRAINING_ADMIN, 'director' );

			if( !empty( $settings['default_role'] ) ){
				$candidates[] = sanitize_key( $settings['default_role'] );
			}

			$candidates[] = 'agent';
			$candidates[] = 'subscriber';

			foreach( $candidates as $candidate ){
				if( self::is_assignable( $candidate ) ){
					return $candidate;
				}
			}

			return 'subscriber';
		}

		/**
		* Whether a WordPress administrator exists who is NOT a portal user.
		*
		* The safety net behind every demotion: portal administrators are only
		* demoted while there is still someone created in WordPress who can open the
		* dashboard, so the site can never be left with nobody in charge of it.
		*
		* @param (Int) $exclude_user_id A user to ignore, e.g. the one being demoted
		* @return (Bool) True when a dashboard administrator exists
		*/
		public static function has_dashboard_administrator( $exclude_user_id = 0 ){
			$found = get_users( array(
				'role'       => 'administrator',
				'exclude'    => $exclude_user_id ? array( absint( $exclude_user_id ) ) : array(),
				'number'     => 1,
				'fields'     => 'ID',
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => SSO_Users::META_APP_ID,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => SSO_Users::META_APP_ID,
						'value'   => '',
						'compare' => '=',
					),
				),
			) );

			return !empty( $found );
		}

		/**
		* One-off cleanup: bring portal users who are already administrators down to
		* the front end ceiling.
		*
		* Needed because the ceiling in map() only acts when someone next signs in,
		* and accounts created while the map still said ADMIN => administrator would
		* otherwise keep dashboard access until then. Runs once; the stamp is stored
		* only after the work is done, so a refused run (no dashboard administrator
		* to fall back on) is retried rather than forgotten.
		*
		* @return (Void)
		*/
		public static function maybe_demote_portal_administrators(){
			if( '1' === (string) get_option( 'company_sso_admin_ceiling_done' ) ){
				return;
			}

			if( !class_exists( 'SSO_Users' ) || !class_exists( 'SSO_Settings' ) ){
				return;
			}

			//a refused run is not retried on every request
			if( get_transient( 'company_sso_admin_ceiling_wait' ) ){
				return;
			}

			$portal_admins = get_users( array(
				'role'         => 'administrator',
				'meta_key'     => SSO_Users::META_APP_ID,
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
			) );

			if( empty( $portal_admins ) ){
				update_option( 'company_sso_admin_ceiling_done', '1', false );
				return;
			}

			if( !self::has_dashboard_administrator() ){
				set_transient( 'company_sso_admin_ceiling_wait', 1, HOUR_IN_SECONDS );

				if( class_exists( 'SSO_Log' ) ){
					SSO_Log::failure( 'role', array(
						'message' => 'Portal administrators not demoted: no administrator created in WordPress exists to fall back on',
					) );
				}

				return;
			}

			foreach( $portal_admins as $user_id ){
				$user = get_userdata( (int) $user_id );

				if( !$user || !SSO_Users::is_sso_user( $user->ID ) ){
					continue;
				}

				//the role their portal code maps to; the ceiling if that is not a front end role
				$code = (string) get_user_meta( $user->ID, SSO_Users::META_ROLE_CODE, true );
				$role = '' !== $code ? self::map( $code ) : self::ceiling();

				$user->set_role( $role );

				if( class_exists( 'SSO_Log' ) ){
					SSO_Log::success( 'role', array(
						'user_id' => $user->ID,
						'subject' => (string) get_user_meta( $user->ID, SSO_Users::META_APP_ID, true ),
						'role'    => $role,
						'message' => 'Portal administrator brought down to ' . $role,
					) );
				}
			}

			update_option( 'company_sso_admin_ceiling_done', '1', false );
		}

		/**
		* Apply the mapped role to a user, replacing any existing roles.
		*
		* set_role() rather than add_role(): the application is authoritative, so
		* a user demoted from MANAGER to AGENT there must lose the manager role
		* here, not accumulate both.
		*
		* @param (Int) $user_id The WordPress user ID
		* @param (String) $code The application role code
		* @return (String) The role that was applied
		*/
		public static function apply( $user_id, $code ){
			$user_id = absint( $user_id );
			$role    = self::map( $code );

			if( !$user_id || '' === $role ){
				return '';
			}

			$user = get_userdata( $user_id );

			if( !$user ){
				return '';
			}

			/**
			* A portal user who still holds administrator is brought down to the
			* role the portal gave them.
			*
			* Everyone reaching this method was found or created by application_user_id,
			* so they are a portal user by definition; accounts created in WordPress
			* never get here. The only exception is the last safety net: if no
			* administrator created in WordPress exists, the demotion is refused so the
			* site is not left without anyone able to open its dashboard.
			*/
			if( in_array( 'administrator', (array) $user->roles, true ) && !self::has_dashboard_administrator( $user_id ) ){
				if( class_exists( 'SSO_Log' ) ){
					SSO_Log::failure( 'role', array(
						'user_id' => $user_id,
						'role'    => $role,
						'message' => 'Not demoted from administrator: no other administrator created in WordPress exists',
					) );
				}

				return 'administrator';
			}

			//no change needed
			if( array( $role ) === (array) $user->roles ){
				return $role;
			}

			$user->set_role( $role );

			return $role;
		}

		/**
		* The role slugs this site will assign through SSO, for the audit log
		* and the settings screen.
		* @return (Array) Role slugs
		*/
		public static function get_mapped_roles(){
			$settings = SSO_Settings::all();
			$map      = isset( $settings['role_map'] ) && is_array( $settings['role_map'] ) ? $settings['role_map'] : array();

			$roles = array_values( $map );

			if( isset( $settings['default_role'] ) ){
				$roles[] = $settings['default_role'];
			}

			//a stored value that can never be assigned (e.g. administrator) stands for the ceiling
			foreach( $roles as $i => $role ){
				if( $role && !self::is_assignable( $role ) ){
					$roles[ $i ] = self::ceiling();
				}
			}

			return array_values( array_unique( array_filter( $roles ) ) );
		}

		/**
		* One-off move to the Training Admin role. Runs once.
		*
		* - makes sure the role exists;
		* - points the stored ADMIN mapping at it when it still says administrator
		*   (refused since the ceiling) or director (the interim ceiling);
		* - moves existing portal users whose portal role is ADMIN onto it. Anyone
		*   able to open the dashboard is left alone.
		*
		* The stamp is stored last, so an interrupted run is simply repeated.
		*
		* @return (Void)
		*/
		public static function maybe_migrate_training_admin(){
			if( '1' === (string) get_option( 'company_sso_training_admin_done' ) ){
				return;
			}

			if( !class_exists( 'SSO_Users' ) || !class_exists( 'SSO_Settings' ) ){
				return;
			}

			self::ensure_role();

			if( !get_role( self::TRAINING_ADMIN ) ){
				return;
			}

			$saved = get_option( SSO_Settings::OPTION, null );

			if( is_array( $saved ) && isset( $saved['role_map'] ) && is_array( $saved['role_map'] ) ){
				$current = isset( $saved['role_map']['ADMIN'] ) ? $saved['role_map']['ADMIN'] : '';

				if( in_array( $current, array( 'administrator', 'director' ), true ) ){
					$saved['role_map']['ADMIN'] = self::TRAINING_ADMIN;
					update_option( SSO_Settings::OPTION, $saved );
				}
			}

			$users = get_users( array(
				'meta_key'   => SSO_Users::META_ROLE_CODE,
				'meta_value' => 'ADMIN',
				'fields'     => 'ID',
			) );

			foreach( $users as $user_id ){
				$user = get_userdata( (int) $user_id );

				if( !$user || !SSO_Users::is_sso_user( $user->ID ) || $user->has_cap( 'manage_options' ) ){
					continue;
				}

				if( array( self::TRAINING_ADMIN ) === (array) $user->roles ){
					continue;
				}

				$user->set_role( self::TRAINING_ADMIN );

				if( class_exists( 'SSO_Log' ) ){
					SSO_Log::success( 'role', array(
						'user_id' => $user->ID,
						'subject' => (string) get_user_meta( $user->ID, SSO_Users::META_APP_ID, true ),
						'role'    => self::TRAINING_ADMIN,
						'message' => 'Portal ADMIN moved to ' . self::TRAINING_ADMIN,
					) );
				}
			}

			update_option( 'company_sso_training_admin_done', '1', false );
		}

	}

	/**
	* The cleanup is hooked here rather than in functions.php so it travels with the
	* class. Priority 30, after the roles and the SSO settings are available.
	*/
	add_action( 'init', array( 'SSO_Roles', 'ensure_role' ), 5 );
	add_action( 'init', array( 'SSO_Roles', 'maybe_migrate_training_admin' ), 20 );
	add_action( 'init', array( 'SSO_Roles', 'maybe_demote_portal_administrators' ), 30 );
}
