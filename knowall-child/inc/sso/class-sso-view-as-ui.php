<?php
/**
* SSO_View_As_UI
*
* Renders the "VIEWING AS" switcher and wires the selected role into content
* visibility.
*
* Exposed three ways so it can go wherever the theme needs it:
*   - a block, for the Site Editor header template part
*   - a [company_view_as] shortcode
*   - company_view_as_switcher() for direct use in a PHP template
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_View_As_UI' ) ){

	class SSO_View_As_UI {

		/**
		* Constructor.
		*
		* The block itself is registered from blocks/view-as/block.json by
		* Release_Blocks, which is what puts it in the inserter - a PHP only
		* register_block_type() has no editor script, so WordPress renders it
		* when placed but never lists it. The stylesheet comes from the same
		* block.json, so no manual enqueue is needed either.
		*/
		function __construct(){
			add_shortcode( 'company_view_as', array( $this, 'shortcode' ) );

			//the shortcode and template function need the style outside a block context
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );

			/**
			* The preview only means anything if content visibility respects it.
			* SSO_Content_Access asks the current user for their roles; this
			* filter substitutes the previewed role instead.
			*/
			add_filter( 'company_view_as_effective_roles', array( $this, 'filter_effective_roles' ) );
		}

		/**
		* Shortcode handler.
		* @return (String) Markup
		*/
		function shortcode(){
			return $this->render();
		}

		/**
		* Render the switcher.
		*
		* Returns an empty string when there is nothing to offer: a logged out
		* visitor, or a user at the bottom of the hierarchy who has no lower role
		* to preview. An Agent therefore sees no control at all.
		*
		* @return (String) Markup, or empty string
		*/
		function render(){
			if( !is_user_logged_in() ){
				return '';
			}

			$allowed = SSO_View_As::get_allowed_roles();

			/**
			* No hierarchy position at all - the user holds none of the mapped
			* roles, so there is no status to show.
			*/
			if( empty( $allowed ) ){
				return '';
			}

			/**
			* A user at the bottom of the hierarchy - an Agent - has nothing below
			* them to preview, but the control still renders as a status display
			* so they can see which role they are viewing under. Their own role is
			* shown as the active pill and there is nothing else to click.
			*/
			$is_status_only = ( count( $allowed ) < 2 );

			$current = SSO_View_As::get_current_role();
			$own     = SSO_View_As::get_effective_role();
			$labels  = SSO_View_As::get_labels();
			$names   = wp_roles()->get_names();

			//the front end calls Training Admin simply "Admin"; "Training Admin" is its back end name
			$names[ SSO_Roles::TRAINING_ADMIN ] = __( 'Admin', 'knowall-child' );

			ob_start();
			?>
			<?php
			/**
			* A <details> element, so mobile gets a real dropdown with no
			* JavaScript: the browser handles the open state, Enter and Space,
			* and announces it as a disclosure to screen readers.
			*
			* On desktop the CSS neutralises the disclosure entirely - the summary
			* becomes the "Viewing as" label and the panel sits inline, so the
			* control reads as one flat row exactly as before.
			*/
			?>
			<?php
			/**
			* Rendered OPEN.
			*
			* A closed <details> renders only its <summary> - the browser hides
			* every other child at the slot level, which no CSS on those children
			* can override. So desktop, where the pills must always show, needs
			* the open attribute present in the markup.
			*
			* view.js then closes it on small screens, turning it into a real
			* dropdown. With JavaScript unavailable it simply stays open, which
			* degrades to the full pill row rather than to an unusable control.
			*/
			?>
			<details class="company-view-as<?php echo SSO_View_As::is_previewing() ? ' company-view-as--active' : ''; ?><?php echo $is_status_only ? ' company-view-as--status-only' : ''; ?>" open>
				<summary class="company-view-as__summary">
					<span class="company-view-as__label"><?php esc_html_e( 'Viewing as', 'knowall-child' ); ?></span>

					<?php
					/**
					* The current role, shown on the closed dropdown so the status
					* is readable without opening it. Hidden on desktop, where the
					* pill row already shows it.
					*/
					$current_label = isset( $labels[ $current ] )
						? $labels[ $current ]
						: ( isset( $names[ $current ] ) ? $names[ $current ] : $current );
					?>
					<span class="company-view-as__current"><?php echo esc_html( $current_label ); ?></span>

					<span class="company-view-as__chevron" aria-hidden="true">
						<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" focusable="false">
							<path d="M7.4 8.6 12 13.2l4.6-4.6L18 10l-6 6-6-6z"/>
						</svg>
					</span>
				</summary>

				<div class="company-view-as__panel">
				<div class="company-view-as__options"<?php echo $is_status_only ? '' : ' role="group" aria-label="' . esc_attr__( 'Preview the site as a role', 'knowall-child' ) . '"'; ?>>
					<?php
					/**
					* Rendered lowest privilege first, matching the design, so the
					* buttons read Agent to Admin left to right.
					*/
					foreach( array_reverse( $allowed ) as $role ):
						$is_current = ( $role === $current );
						$label      = isset( $labels[ $role ] ) ? $labels[ $role ] : ( isset( $names[ $role ] ) ? $names[ $role ] : $role );
						$full       = isset( $names[ $role ] ) ? $names[ $role ] : $role;
						?>
						<?php if( $is_status_only ): ?>
							<?php
							/**
							* Nothing to switch to, so this is a label rather than a
							* control - a span, not a dead link that goes nowhere.
							*/
							?>
							<span
								class="company-view-as__option is-current"
								title="<?php echo esc_attr( sprintf( __( 'Your role: %s', 'knowall-child' ), $full ) ); ?>"
							><?php echo esc_html( $label ); ?></span>
						<?php else: ?>
							<a
								class="company-view-as__option<?php echo $is_current ? ' is-current' : ''; ?>"
								href="<?php echo esc_url( SSO_View_As::get_switch_url( $role ) ); ?>"
								<?php echo $is_current ? ' aria-current="true"' : ''; ?>
								title="<?php
									echo esc_attr( ( $role === $own )
										? sprintf( __( 'Your own role: %s', 'knowall-child' ), $full )
										: sprintf( __( 'Preview as %s', 'knowall-child' ), $full ) );
								?>"
							><?php echo esc_html( $label ); ?></a>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>

					<?php if( SSO_View_As::is_previewing() ): ?>
						<a class="company-view-as__reset" href="<?php echo esc_url( SSO_View_As::get_switch_url( 'reset' ) ); ?>">
							<?php esc_html_e( 'Exit preview', 'knowall-child' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</details>
			<?php
			return trim( ob_get_clean() );
		}

		/**
		* Substitute the previewed role for the user's real roles.
		*
		* Only the visibility layer consults this. Capability checks still see
		* the real role, so previewing cannot grant or remove any permission.
		*
		* @param (Array) $roles The user's real roles
		* @return (Array) The roles content visibility should use
		*/
		function filter_effective_roles( $roles ){
			if( !is_user_logged_in() ){
				return $roles;
			}

			if( !SSO_View_As::is_previewing() ){
				return $roles;
			}

			$previewed = SSO_View_As::get_current_role();

			return ( '' !== $previewed ) ? array( $previewed ) : $roles;
		}

		/**
		* Enqueue the switcher styles for the shortcode and template function.
		*
		* The block loads its own stylesheet through block.json. This covers the
		* other two entry points, which WordPress knows nothing about - and
		* skips the work when the block's handle is already queued, so the file
		* is never requested twice.
		*/
		function enqueue(){
			if( !is_user_logged_in() ){
				return;
			}

			//the block's own style handle, registered from block.json
			if( wp_style_is( 'knowall-child-view-as-style', 'enqueued' ) ){
				return;
			}

			$path = '/blocks/view-as/style.css';
			$file = get_stylesheet_directory() . $path;

			if( !file_exists( $file ) ){
				return;
			}

			wp_enqueue_style(
				'company-view-as',
				get_stylesheet_directory_uri() . $path,
				array(),
				filemtime( $file )
			);
		}

	}
}

if( !function_exists( 'company_view_as_switcher' ) ){
	/**
	* Echo the switcher, for direct use in a PHP template.
	*/
	function company_view_as_switcher(){
		if( !class_exists( 'SSO_View_As_UI' ) ){
			return;
		}

		$ui = new SSO_View_As_UI();

		echo $ui->render();
	}
}
