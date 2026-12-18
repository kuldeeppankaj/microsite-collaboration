<?php
/**
* SSO_Content_Access
*
* Content Authorization Module - Phase 10.
*
* Adds a "Visible to" checkbox list to every public post type, and enforces it:
* a post with roles selected is readable only by a user holding one of them.
*
* Design notes:
*
*  - an empty selection means public. That is the safe default for a knowledge
*    base: existing content stays visible after the module is switched on, and
*    an editor cannot accidentally hide a post by leaving the box untouched.
*  - enforcement is applied in three places, because hiding a post from a list
*    is not the same as preventing access to it: the query (lists), the single
*    view (direct URLs), and the REST API (which bypasses both).
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Content_Access' ) ){

	class SSO_Content_Access {

		const META_KEY = '_company_visible_roles';
		const NONCE    = 'company_content_access_nonce';

		//Constructor
		function __construct(){
			add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
			add_action( 'save_post', array( $this, 'save' ), 10, 2 );

			//enforcement
			add_action( 'pre_get_posts', array( $this, 'filter_queries' ) );
			add_action( 'template_redirect', array( $this, 'guard_single' ) );
			add_filter( 'rest_prepare_post', array( $this, 'filter_rest' ), 10, 3 );

			//and for every custom post type's REST response
			add_action( 'init', array( $this, 'hook_rest_filters' ), 30 );
		}

		/**
		* The roles that can be granted content access - the mapped roles from
		* the SSO settings, so the list matches what users actually receive.
		* @return (Array) role slug => label
		*/
		public static function get_selectable_roles(){
			$all      = wp_roles()->get_names();
			$selected = array();

			foreach( SSO_Roles::get_mapped_roles() as $slug ){
				if( isset( $all[ $slug ] ) ){
					$selected[ $slug ] = $all[ $slug ];
				}
			}

			//the top front end role is always listed, even when not in the map. It
			//replaces the WordPress administrator here: portal admins are no longer
			//administrators, and the list stays at the five front end roles
			if( isset( $all[ SSO_Roles::TRAINING_ADMIN ] ) ){
				$selected = array( SSO_Roles::TRAINING_ADMIN => $all[ SSO_Roles::TRAINING_ADMIN ] ) + $selected;
			}

			return apply_filters( 'company_content_access_roles', $selected );
		}

		/**
		* The post types the control appears on.
		* @return (Array) Post type names
		*/
		public static function get_post_types(){
			$types = get_post_types( array( 'public' => true ), 'names' );

			unset( $types['attachment'] );

			return apply_filters( 'company_content_access_post_types', array_values( $types ) );
		}

		/**
		* Register the meta box.
		*/
		function add_meta_box(){
			add_meta_box(
				'company-content-access',
				__( 'Visible to', 'knowall-child' ),
				array( $this, 'render_meta_box' ),
				self::get_post_types(),
				'side',
				'default'
			);
		}

		/**
		* Render the checkbox list.
		* @param (Object) $post The post being edited
		*/
		function render_meta_box( $post ){
			$selected = self::get_post_roles( $post->ID );
			$roles    = self::get_selectable_roles();

			wp_nonce_field( self::NONCE, self::NONCE );
			?>
			<p class="description" style="margin-top:0;">
				<?php esc_html_e( 'Leave all unchecked to make this visible to everyone.', 'knowall-child' ); ?>
			</p>

			<?php if( empty( $roles ) ): ?>
				<p><?php esc_html_e( 'No roles are configured for SSO yet.', 'knowall-child' ); ?></p>
			<?php else: ?>
				<ul style="margin:0;">
					<?php foreach( $roles as $slug => $label ): ?>
						<li style="margin:0 0 4px;">
							<label>
								<input
									type="checkbox"
									name="company_visible_roles[]"
									value="<?php echo esc_attr( $slug ); ?>"
									<?php checked( in_array( $slug, $selected, true ) ); ?>
								/>
								<?php echo esc_html( $label ); ?>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>

				<?php if( !empty( $selected ) ): ?>
					<p class="description">
						<strong><?php esc_html_e( 'Restricted.', 'knowall-child' ); ?></strong>
						<?php esc_html_e( 'Only the ticked roles can see this.', 'knowall-child' ); ?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
			<?php
		}

		/**
		* Save the selection.
		* @param (Int) $post_id The post ID
		* @param (Object) $post The post
		*/
		function save( $post_id, $post ){
			//autosave and revisions carry no meta box data
			if( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ){
				return;
			}

			if( wp_is_post_revision( $post_id ) ){
				return;
			}

			//the meta box only renders on its own post types
			if( !in_array( $post->post_type, self::get_post_types(), true ) ){
				return;
			}

			/**
			* The nonce must be present. Its absence means the request did not
			* come from the editor - a quick edit, a REST write, or an
			* programmatic update - and those must not clear the setting.
			*/
			if( !isset( $_POST[ self::NONCE ] ) || !wp_verify_nonce( sanitize_key( $_POST[ self::NONCE ] ), self::NONCE ) ){
				return;
			}

			if( !current_user_can( 'edit_post', $post_id ) ){
				return;
			}

			$submitted = isset( $_POST['company_visible_roles'] ) ? (array) wp_unslash( $_POST['company_visible_roles'] ) : array();

			$clean = array();

			foreach( $submitted as $slug ){
				$slug = sanitize_key( $slug );

				//only roles that exist, so a tampered form cannot store junk
				if( '' !== $slug && get_role( $slug ) ){
					$clean[] = $slug;
				}
			}

			$clean = array_values( array_unique( $clean ) );

			if( empty( $clean ) ){
				delete_post_meta( $post_id, self::META_KEY );
			} else {
				update_post_meta( $post_id, self::META_KEY, $clean );
			}
		}

		/**
		* The roles allowed to view a post.
		* @param (Int) $post_id The post ID
		* @return (Array) Role slugs; empty means public
		*/
		public static function get_post_roles( $post_id ){
			$roles = get_post_meta( absint( $post_id ), self::META_KEY, true );

			$roles = is_array( $roles ) ? array_values( array_filter( $roles ) ) : array();

			//posts saved before Training Admin existed ticked "administrator" for the top role
			if( in_array( 'administrator', $roles, true ) && !in_array( SSO_Roles::TRAINING_ADMIN, $roles, true ) ){
				$roles[] = SSO_Roles::TRAINING_ADMIN;
			}

			return $roles;
		}

		/**
		* Whether the current user sees every restricted post - the top front end
		* role, which until now was the WordPress administrator (and so bypassed
		* these lists). Follows "View as", so previewing a lower role narrows it.
		* @return (Bool) True for Training Admin
		*/
		public static function sees_everything(){
			return in_array( SSO_Roles::TRAINING_ADMIN, self::get_effective_roles(), true );
		}

		/**
		* The roles content visibility should use for the current user.
		*
		* Normally the user's real roles. While previewing another role through
		* the "Viewing as" switcher, the previewed role is substituted instead -
		* which is what makes the preview mean anything.
		*
		* Capability checks deliberately do NOT go through here: previewing
		* changes what is visible, never what the user is allowed to do.
		*
		* @return (Array) Role slugs
		*/
		public static function get_effective_roles(){
			if( !is_user_logged_in() ){
				return array();
			}

			$roles = (array) wp_get_current_user()->roles;

			return (array) apply_filters( 'company_view_as_effective_roles', $roles );
		}

		/**
		* Whether the current user may view a post.
		* @param (Int) $post_id The post ID
		* @return (Bool) True when viewable
		*/
		public static function user_can_view( $post_id ){
			$required = self::get_post_roles( $post_id );

			//no restriction
			if( empty( $required ) ){
				return true;
			}

			/**
			* Editors normally see everything - but not while previewing, or the
			* preview would show them content the previewed role cannot reach,
			* which defeats the point of checking.
			*/
			$previewing = class_exists( 'SSO_View_As' ) && SSO_View_As::is_previewing();

			if( !$previewing && current_user_can( 'edit_post', $post_id ) ){
				return true;
			}

			if( !is_user_logged_in() ){
				return false;
			}

			if( self::sees_everything() ){
				return true;
			}

			foreach( self::get_effective_roles() as $role ){
				if( in_array( $role, $required, true ) ){
					return true;
				}
			}

			return apply_filters( 'company_content_access_user_can_view', false, $post_id, $required );
		}

		/**
		* Hide restricted posts from front end lists.
		*
		* A meta query is used rather than filtering results in PHP, so
		* pagination counts stay correct - excluding posts after the query has
		* run produces short pages and a wrong total.
		*
		* @param (Object) $query The WP_Query instance
		*/
		function filter_queries( $query ){
			if( is_admin() || !$query->is_main_query() ){
				return;
			}

			/**
			* Editors see everything, so their lists are not filtered - unless
			* they are previewing a lower role, where an unfiltered list would
			* show content that role cannot open.
			*/
			$previewing = class_exists( 'SSO_View_As' ) && SSO_View_As::is_previewing();

			if( !$previewing && current_user_can( 'edit_others_posts' ) ){
				return;
			}

			if( self::sees_everything() ){
				return;
			}

			$roles = self::get_effective_roles();

			/**
			* Posts are included when they have no restriction meta at all, or
			* when the meta contains one of the current user's roles.
			*
			* The stored value is a serialized array, so LIKE is the only
			* available match. The needle is wrapped in quotes to avoid
			* 'manager' matching a hypothetical 'submanager'.
			*/
			$meta_query = array(
				'relation' => 'OR',
				array(
					'key'     => self::META_KEY,
					'compare' => 'NOT EXISTS',
				),
			);

			foreach( $roles as $role ){
				$meta_query[] = array(
					'key'     => self::META_KEY,
					'value'   => '"' . $role . '"',
					'compare' => 'LIKE',
				);
			}

			$existing = $query->get( 'meta_query' );

			if( !empty( $existing ) && is_array( $existing ) ){
				$query->set( 'meta_query', array(
					'relation' => 'AND',
					$existing,
					$meta_query,
				) );
			} else {
				$query->set( 'meta_query', $meta_query );
			}
		}

		/**
		* Block direct access to a restricted single post.
		*
		* The query filter hides posts from lists, but a URL typed or shared
		* directly bypasses it, so the single view is checked separately.
		*/
		function guard_single(){
			if( !is_singular() ){
				return;
			}

			$post_id = get_queried_object_id();

			if( !$post_id || self::user_can_view( $post_id ) ){
				return;
			}

			//logged out visitors get a chance to sign in
			if( !is_user_logged_in() ){
				$login_url = SSO_Settings::get_login_url();

				wp_redirect( add_query_arg( 'sso_error', 'not_authorised', $login_url ) );
				exit;
			}

			//signed in but not permitted - a 403 is the honest answer
			wp_die(
				esc_html__( 'You do not have permission to view this content.', 'knowall-child' ),
				esc_html__( 'Access denied', 'knowall-child' ),
				array( 'response' => 403 )
			);
		}

		/**
		* Attach the REST filter for every relevant post type.
		*
		* rest_prepare_post only covers the built in post type; each other type
		* has its own rest_prepare_{type} hook.
		*/
		function hook_rest_filters(){
			foreach( self::get_post_types() as $type ){
				add_filter( 'rest_prepare_' . $type, array( $this, 'filter_rest' ), 10, 3 );
			}
		}

		/**
		* Strip the content of a restricted post from a REST response.
		*
		* The REST API does not run template_redirect or the main query filter,
		* so without this a restricted post is readable through
		* /wp-json/wp/v2/... by anyone.
		*
		* @param (Object) $response The REST response
		* @param (Object) $post The post
		* @param (Object) $request The request
		* @return (Object) The response
		*/
		function filter_rest( $response, $post, $request ){
			if( !$post || empty( $post->ID ) ){
				return $response;
			}

			if( self::user_can_view( $post->ID ) ){
				return $response;
			}

			$data = $response->get_data();

			foreach( array( 'content', 'excerpt' ) as $field ){
				if( isset( $data[ $field ] ) && is_array( $data[ $field ] ) ){
					$data[ $field ]['rendered'] = '';

					if( isset( $data[ $field ]['raw'] ) ){
						$data[ $field ]['raw'] = '';
					}
				}
			}

			$data['company_access_restricted'] = true;

			$response->set_data( $data );

			return $response;
		}

	}
}
