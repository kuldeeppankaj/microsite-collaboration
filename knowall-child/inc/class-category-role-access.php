<?php
/**
* Role based visibility for the knowledge base category taxonomies.
*
* Adds an "Agent / Supervisor / Manager / Director / Admin" checkbox list to the
* add and edit screens of Article Categories (ht_kb_category), Workflow
* Categories (workflow_category) and Release Categories (release_category), directly under the existing Category Access
* dropdown, and enforces it on the front end.
*
* Rules:
*
*  - A ticked role may see the category. An unticked role may not: the category
*    disappears from every listing, its archive URL 404s, and the articles filed
*    in it are hidden too - an empty-looking category is not the goal, a hidden
*    one is, so the articles must not leak through search or the article lists.
*  - The roles are a hierarchy: Admin > Director > Manager > Supervisor > Agent.
*    Unticking a role hides the category from that role AND every role below it;
*    roles above it still see it. So unticking Admin hides it from everyone,
*    unticking Director hides it from Director, Manager, Supervisor and Agent
*    (Admin still sees it), unticking Manager hides it from Manager, Supervisor
*    and Agent (Director and Admin still see it), and so on. See apply_hierarchy().
*  - All five ticked is the default and means "no role restriction". Nothing is
*    stored in that case, so every category that existed before this feature
*    keeps behaving exactly as it did, and a role added to the list later cannot
*    silently lock anyone out of an old category.
*  - A hidden category hides its sub-categories as well. A child cannot be more
*    visible than the parent it lives under.
*  - This is in addition to the Public / Logged In dropdown, not a replacement:
*    both rules must pass.
*  - Enforcement uses the same "effective roles" as the rest of the site, so the
*    "Viewing as" switcher previews it correctly.
*  - wp-admin is never filtered, so an administrator can always open and edit a
*    category they have hidden from themselves on the website.
*
* Registered from the child theme, so no plugin file is touched and a plugin
* update cannot undo it.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'Category_Role_Access' ) ){

	class Category_Role_Access {

		//term meta holding the roles allowed to see a category (array of role slugs)
		const META_KEY = 'category_visible_roles';

		//form field names and nonce
		const FIELD         = 'category_visible_roles';
		const FIELD_PRESENT = 'category_role_access_present';
		const NONCE_ACTION  = 'category_role_access_save';
		const NONCE_NAME    = 'category_role_access_nonce';

		//set while this class needs to read terms without its own filter applied
		private static $bypass = false;

		//restricted term IDs for this request, keyed by the visitor's roles
		private static $restricted_cache = array();

		/**
		* The taxonomies that carry the role setting.
		*
		* Article Categories, Workflow Categories and Release Categories. All three
		* sit on the same ht_kb article post type, so one rule covers them.
		*
		* @return (Array) Taxonomy names
		*/
		public static function taxonomies(){
			$taxonomies = apply_filters( 'category_role_access_taxonomies', array( 'ht_kb_category', 'workflow_category', 'release_category' ) );

			return array_values( array_unique( array_filter( (array) $taxonomies ) ) );
		}

		/**
		* The roles offered as checkboxes, in display order.
		*
		* Slugs come from the SSO role map, so the checkboxes match the roles users
		* actually receive on sign in; the defaults apply when the map is unavailable.
		*
		* @return (Array) role slug => label
		*/
		public static function get_roles(){
			$labels = array(
				'AGENT'      => __( 'Agent', 'knowall-child' ),
				'SUPERVISOR' => __( 'Supervisor', 'knowall-child' ),
				'MANAGER'    => __( 'Manager', 'knowall-child' ),
				'DIRECTOR'   => __( 'Director', 'knowall-child' ),
				'ADMIN'      => __( 'Admin', 'knowall-child' ),
			);

			$map = array(
				'AGENT'      => 'agent',
				'SUPERVISOR' => 'supervisor',
				'MANAGER'    => 'manager',
				'DIRECTOR'   => 'director',
				'ADMIN'      => 'training_admin',
			);

			if( class_exists( 'SSO_Settings' ) ){
				$settings = SSO_Settings::all();

				if( isset( $settings['role_map'] ) && is_array( $settings['role_map'] ) ){
					$map = array_merge( $map, $settings['role_map'] );
				}
			}

			/**
			* The Admin box is the portal's ADMIN: the Training Admin front end role,
			* labelled "Admin". Resolved through SSO_Roles so a stale stored value
			* such as "administrator" cannot collapse it into the Director box.
			*/
			if( class_exists( 'SSO_Roles' ) ){
				$map['ADMIN'] = SSO_Roles::map( 'ADMIN' );
			} else {
				$map['ADMIN'] = 'training_admin';
			}

			$roles = array();

			foreach( $labels as $code => $label ){
				$slug = sanitize_key( isset( $map[ $code ] ) ? $map[ $code ] : '' );

				//two codes mapped to one role would otherwise render two boxes for it
				if( '' === $slug || isset( $roles[ $slug ] ) ){
					continue;
				}

				$roles[ $slug ] = $label;
			}

			return apply_filters( 'category_role_access_roles', $roles );
		}

		/**
		* Apply the role hierarchy to a set of ticked roles.
		*
		* Walking from the most privileged role downwards, the first unticked role
		* cuts off itself and everything beneath it. A role therefore sees the
		* category only when it, and every role above it, is ticked.
		*
		* Relies on get_roles() listing the roles lowest first (Agent ... Admin).
		*
		* @param (Array) $ticked Role slugs that were ticked
		* @return (Array) Role slugs that can actually see the category, lowest first
		*/
		public static function apply_hierarchy( array $ticked ){
			$allowed = array();

			//categories saved before Training Admin existed ticked "administrator" for the top role
			if( in_array( 'administrator', $ticked, true ) ){
				$ticked[] = 'training_admin';
			}

			foreach( array_reverse( array_keys( self::get_roles() ) ) as $slug ){
				if( !in_array( $slug, $ticked, true ) ){
					break;
				}

				$allowed[] = $slug;
			}

			return array_reverse( $allowed );
		}

		//Constructor
		function __construct(){
			foreach( self::taxonomies() as $taxonomy ){
				/**
				* Priority 20, after the Category Access dropdown that both the
				* plugin and the child theme render at the default 10 - so the
				* checkboxes land directly beneath it.
				*/
				add_action( $taxonomy . '_add_form_fields', array( $this, 'render_add_field' ), 20 );
				add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_edit_field' ), 20 );

				add_action( 'created_' . $taxonomy, array( $this, 'save' ), 20 );
				add_action( 'edited_' . $taxonomy, array( $this, 'save' ), 20 );
			}

			//enforcement
			add_filter( 'get_terms_args', array( $this, 'exclude_restricted_terms' ), 10, 2 );
			add_action( 'pre_get_posts', array( $this, 'exclude_restricted_articles' ), 20 );
			add_action( 'template_redirect', array( $this, 'guard_restricted_views' ), 9 );
		}

		/* ------------------------------------------------------------------
		* Admin: fields
		* ------------------------------------------------------------------ */

		/**
		* The checkbox list.
		* @param (Array) $selected Role slugs to tick
		* @param (String) $id_prefix Prefix for the input ids
		* @return (Void)
		*/
		private function render_checkboxes( array $selected, $id_prefix ){
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME, false );
			?>
			<input type="hidden" name="<?php echo esc_attr( self::FIELD_PRESENT ); ?>" value="1" />
			<fieldset class="category-role-access">
				<legend class="screen-reader-text"><?php esc_html_e( 'Roles that can view this category', 'knowall-child' ); ?></legend>
				<?php foreach( self::get_roles() as $slug => $label ): ?>
					<label for="<?php echo esc_attr( $id_prefix . $slug ); ?>" style="display:block; margin:0 0 4px;">
						<input
							type="checkbox"
							name="<?php echo esc_attr( self::FIELD ); ?>[]"
							id="<?php echo esc_attr( $id_prefix . $slug ); ?>"
							value="<?php echo esc_attr( $slug ); ?>"
							<?php checked( in_array( $slug, $selected, true ) ); ?>
						/>
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<?php
			$this->render_hierarchy_script();
		}

		/**
		* Keeps the ticks in step with the hierarchy while editing: unticking a
		* role unticks every role below it, ticking a role ticks every role above
		* it. The boxes are rendered lowest role first, so "below" is "earlier".
		* Printed once per page; the handler is delegated so it also covers the
		* Add screen's AJAX-reset form.
		*/
		private function render_hierarchy_script(){
			static $printed = false;

			if( $printed ){
				return;
			}

			$printed = true;
			?>
			<script>
			document.addEventListener( 'change', function( event ){
				var box = event.target;

				if( !box.matches || !box.matches( '.category-role-access input[type="checkbox"]' ) ){
					return;
				}

				var boxes = Array.prototype.slice.call( box.closest( '.category-role-access' ).querySelectorAll( 'input[type="checkbox"]' ) );
				var index = boxes.indexOf( box );
				var i;

				if( box.checked ){
					for( i = index + 1; i < boxes.length; i++ ){ boxes[ i ].checked = true; }
				} else {
					for( i = 0; i < index; i++ ){ boxes[ i ].checked = false; }
				}
			} );
			</script>
			<?php
		}

		/**
		* Add screen - every role ticked by default.
		*/
		function render_add_field(){
			?>
			<div class="form-field">
				<label><?php esc_html_e( 'Visible to Roles', 'knowall-child' ); ?></label>
				<?php $this->render_checkboxes( array_keys( self::get_roles() ), 'category-role-' ); ?>
				<p><?php esc_html_e( 'Untick a role to hide this category, its sub-categories and the articles in it from that role and every role below it (Admin > Director > Manager > Supervisor > Agent).', 'knowall-child' ); ?></p>
			</div>
			<?php
		}

		/**
		* Edit screen.
		* @param (Object) $term The term being edited
		*/
		function render_edit_field( $term ){
			$stored   = self::get_term_roles( $term->term_id );
			$selected = ( null === $stored ) ? array_keys( self::get_roles() ) : $stored;
			?>
			<tr class="form-field">
				<th scope="row" valign="top"><?php esc_html_e( 'Visible to Roles', 'knowall-child' ); ?></th>
				<td>
					<?php $this->render_checkboxes( $selected, 'category-role-' ); ?>
					<p class="description"><?php esc_html_e( 'Untick a role to hide this category, its sub-categories and the articles in it from that role and every role below it (Admin > Director > Manager > Supervisor > Agent).', 'knowall-child' ); ?></p>
				</td>
			</tr>
			<?php
		}

		/**
		* Save the selection.
		*
		* The nonce and the marker field must both be present: their absence means
		* the term was saved some other way - quick edit, REST, an import - and
		* those must not wipe a setting they never rendered.
		*
		* @param (Int) $term_id The term ID
		*/
		function save( $term_id ){
			if( !isset( $_POST[ self::NONCE_NAME ] ) || !wp_verify_nonce( sanitize_key( $_POST[ self::NONCE_NAME ] ), self::NONCE_ACTION ) ){
				return;
			}

			if( empty( $_POST[ self::FIELD_PRESENT ] ) ){
				return;
			}

			$term = get_term( $term_id );

			if( !$term || is_wp_error( $term ) || !in_array( $term->taxonomy, self::taxonomies(), true ) ){
				return;
			}

			$taxonomy = get_taxonomy( $term->taxonomy );

			if( !$taxonomy || !current_user_can( $taxonomy->cap->edit_terms ) ){
				return;
			}

			$submitted = isset( $_POST[ self::FIELD ] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST[ self::FIELD ] ) ) : array();

			$all   = array_keys( self::get_roles() );
			$clean = self::apply_hierarchy( $submitted );

			if( count( $clean ) === count( $all ) ){
				//every role ticked is the unrestricted default - store nothing
				delete_term_meta( $term_id, self::META_KEY );
			} else {
				//an empty array is stored deliberately: no role may see it
				update_term_meta( $term_id, self::META_KEY, $clean );
			}

			self::$restricted_cache = array();
		}

		/* ------------------------------------------------------------------
		* Data
		* ------------------------------------------------------------------ */

		/**
		* The roles stored for a category.
		* @param (Int) $term_id The term ID
		* @return (Array|Null) Role slugs, or null when the category has no role setting
		*/
		public static function get_term_roles( $term_id ){
			$stored = get_term_meta( absint( $term_id ), self::META_KEY, true );

			if( !is_array( $stored ) ){
				return null;
			}

			//normalised on read too, so anything saved before the hierarchy rule follows it
			return self::apply_hierarchy( array_values( array_filter( array_map( 'sanitize_key', $stored ) ) ) );
		}

		/**
		* The roles that decide what the current visitor may see.
		*
		* Goes through the same function as the rest of the site's content access,
		* so previewing another role with the "Viewing as" switcher applies here too.
		*
		* @return (Array) Role slugs; empty for a logged out visitor
		*/
		public static function get_effective_roles(){
			if( class_exists( 'SSO_Content_Access' ) ){
				return array_map( 'sanitize_key', (array) SSO_Content_Access::get_effective_roles() );
			}

			if( !is_user_logged_in() ){
				return array();
			}

			return array_map( 'sanitize_key', (array) wp_get_current_user()->roles );
		}

		/**
		* The term IDs the current visitor may not see, sub-categories included.
		*
		* One query over the term meta table rather than a get_terms() call: this
		* runs from inside get_terms_args, where calling get_terms() would recurse.
		* The result is held for the request, keyed by the visitor's roles.
		*
		* @return (Array) Term IDs
		*/
		public static function get_restricted_term_ids(){
			$taxonomies = self::taxonomies();

			if( empty( $taxonomies ) ){
				return array();
			}

			$roles = self::get_effective_roles();

			//a WordPress administrator counts as the top front end role, so they keep seeing everything
			if( in_array( 'administrator', $roles, true ) && !in_array( 'training_admin', $roles, true ) ){
				$roles[] = 'training_admin';
			}

			sort( $roles );
			$key = implode( '|', $roles );

			if( isset( self::$restricted_cache[ $key ] ) ){
				return self::$restricted_cache[ $key ];
			}

			global $wpdb;

			$placeholders = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT tm.term_id, tm.meta_value, tt.taxonomy
				FROM {$wpdb->termmeta} tm
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
				WHERE tm.meta_key = %s AND tt.taxonomy IN ( {$placeholders} )",
				array_merge( array( self::META_KEY ), $taxonomies )
			) );

			$restricted = array();

			foreach( (array) $rows as $row ){
				$allowed = maybe_unserialize( $row->meta_value );

				if( !is_array( $allowed ) ){
					continue;
				}

				$allowed = self::apply_hierarchy( array_map( 'sanitize_key', $allowed ) );

				//visible when the visitor holds at least one of the ticked roles
				if( array_intersect( $roles, $allowed ) ){
					continue;
				}

				$restricted[] = (int) $row->term_id;

				$children = get_term_children( (int) $row->term_id, $row->taxonomy );

				if( !is_wp_error( $children ) ){
					$restricted = array_merge( $restricted, array_map( 'intval', $children ) );
				}
			}

			$restricted = array_values( array_unique( $restricted ) );

			self::$restricted_cache[ $key ] = $restricted;

			return $restricted;
		}

		/**
		* Whether this request is one where the role rule applies.
		*
		* The rule is about what visitors see on the website. wp-admin and the
		* block editor's own REST calls are left alone, otherwise an administrator
		* who ticked off their own role could no longer find, edit or assign the
		* category.
		*
		* @return (Bool) True when the rule applies
		*/
		private static function should_enforce(){
			if( self::$bypass ){
				return false;
			}

			if( defined( 'WP_CLI' ) && WP_CLI ){
				return false;
			}

			if( wp_doing_cron() ){
				return false;
			}

			if( is_admin() ){
				//a plain admin screen is never filtered
				if( !wp_doing_ajax() ){
					return false;
				}

				//admin-ajax is also used by the front end, so tell them apart by where it was called from
				$referer = wp_get_raw_referer();

				if( $referer && 0 === strpos( $referer, admin_url() ) ){
					return false;
				}
			}

			//the editor reading terms and posts over REST
			if( defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' ) ){
				$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

				if( false !== strpos( $uri, '/wp/v2/' ) ){
					return false;
				}
			}

			return true;
		}

		/* ------------------------------------------------------------------
		* Front end enforcement
		* ------------------------------------------------------------------ */

		/**
		* Remove hidden categories from every term query.
		*
		* get_terms_args is the one place every listing passes through - the
		* plugin's category grid, the theme blocks, widgets, the site search term
		* results - so one filter covers them all without patching each template.
		*
		* @param (Array) $args The get_terms arguments
		* @param (Array) $taxonomies The taxonomies being queried
		* @return (Array) The arguments, with hidden terms excluded
		*/
		function exclude_restricted_terms( $args, $taxonomies ){
			if( !self::should_enforce() ){
				return $args;
			}

			if( !array_intersect( (array) $taxonomies, self::taxonomies() ) ){
				return $args;
			}

			$restricted = self::get_restricted_term_ids();

			if( empty( $restricted ) ){
				return $args;
			}

			//WordPress ignores exclude when include is set, so trim include instead
			if( !empty( $args['include'] ) ){
				$include = array_values( array_diff( wp_parse_id_list( $args['include'] ), $restricted ) );

				//an empty include would mean "everything", so use an ID that matches nothing
				$args['include'] = !empty( $include ) ? $include : array( 0 );

				return $args;
			}

			$exclude = !empty( $args['exclude'] ) ? wp_parse_id_list( $args['exclude'] ) : array();

			$args['exclude'] = array_values( array_unique( array_merge( $exclude, $restricted ) ) );

			return $args;
		}

		/**
		* Remove articles filed in a hidden category from front end queries.
		*
		* Covers the main query (archives, search) and the secondary queries the
		* blocks and widgets run themselves.
		*
		* @param (Object) $query The WP_Query instance
		*/
		function exclude_restricted_articles( $query ){
			if( !self::should_enforce() ){
				return;
			}

			$taxonomies = self::taxonomies();

			$post_types = (array) $query->get( 'post_type' );

			$touches_articles = in_array( 'ht_kb', $post_types, true )
				|| in_array( 'any', $post_types, true )
				|| $query->is_tax( $taxonomies )
				|| ( $query->is_main_query() && ( $query->is_search() || $query->is_post_type_archive( 'ht_kb' ) || $query->is_feed() ) );

			if( !$touches_articles ){
				return;
			}

			$restricted = self::get_restricted_term_ids();

			if( empty( $restricted ) ){
				return;
			}

			$clause = array(
				'taxonomy'         => $taxonomies,
				'field'            => 'term_id',
				'terms'            => $restricted,
				'operator'         => 'NOT IN',
				//sub-categories are already in the list
				'include_children' => false,
			);

			$existing = $query->get( 'tax_query' );

			/**
			* Wrapped in an AND group rather than appended: an existing query
			* with relation OR would otherwise have the exclusion OR-ed in and
			* stop excluding anything.
			*/
			if( !empty( $existing ) && is_array( $existing ) ){
				$query->set( 'tax_query', array( 'relation' => 'AND', $existing, $clause ) );
			} else {
				$query->set( 'tax_query', array( $clause ) );
			}
		}

		/**
		* 404 a hidden category's archive and any article filed in one.
		*
		* The listing and query filters hide the links, but a URL typed or shared
		* directly bypasses them, so the views are checked on their own. A 404
		* rather than a redirect, so the page does not confirm that the category
		* exists.
		*/
		function guard_restricted_views(){
			if( !self::should_enforce() ){
				return;
			}

			$restricted = self::get_restricted_term_ids();

			if( empty( $restricted ) ){
				return;
			}

			$taxonomies = self::taxonomies();
			$blocked    = false;

			if( is_tax( $taxonomies ) ){
				$term = get_queried_object();

				if( $term && isset( $term->term_id ) && in_array( (int) $term->term_id, $restricted, true ) ){
					$blocked = true;
				}
			} elseif( is_singular( 'ht_kb' ) ){
				//read the article's own terms without this class hiding them from itself
				self::$bypass = true;
				$assigned     = wp_get_object_terms( get_queried_object_id(), $taxonomies, array( 'fields' => 'ids' ) );
				self::$bypass = false;

				if( !is_wp_error( $assigned ) && array_intersect( array_map( 'intval', $assigned ), $restricted ) ){
					$blocked = true;
				}
			}

			if( !$blocked ){
				return;
			}

			global $wp_query;

			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}

	} //end class
} //end class exists
