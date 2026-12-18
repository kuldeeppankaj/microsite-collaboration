<?php
/**
* SSO_Blocked
*
* The page an SSO user sees once their token has expired.
*
* Expiry on its own only ends the WordPress session, which leaves the person
* browsing as an anonymous visitor - still able to read anything public. This
* class closes that gap: an SSO user whose token has passed its expiry is served
* a standalone notice on every front end URL instead, with no header, footer,
* navigation or content of any kind.
*
* Scope is deliberately narrow. Only users provisioned through SSO who have a
* recorded expiry that has passed are blocked. Administrators, editors, anyone who
* signed in through wp-login, and logged out visitors are all unaffected - so this
* cannot lock the site's own staff out of their site.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Blocked' ) ){

	class SSO_Blocked {

		//Constructor
		function __construct(){
			/**
			* template_redirect is late enough that the query is resolved and
			* is_admin() is reliable, but early enough that nothing has been sent to
			* the browser yet.
			*
			* Priority 1 so the notice wins over anything the theme or a plugin
			* would otherwise render on the same hook.
			*/
			add_action( 'template_redirect', array( $this, 'maybe_block' ), 1 );
		}

		/**
		* Serve the notice when the current user's access has lapsed.
		* @return (Void)
		*/
		function maybe_block(){
			if( !self::should_block() ){
				return;
			}

			$this->render();
			//render() exits
		}

		/**
		* Whether the current request should be blocked.
		*
		* @return (Bool) True when the notice should replace the page
		*/
		public static function should_block(){
			//the admin, cron, AJAX and REST all have their own consumers
			if( is_admin() || wp_doing_ajax() || wp_doing_cron() || defined( 'WP_CLI' ) ){
				return false;
			}

			if( defined( 'REST_REQUEST' ) && REST_REQUEST ){
				return false;
			}

			if( !is_user_logged_in() ){
				return false;
			}

			if( !class_exists( 'SSO_Users' ) || !class_exists( 'SSO_Settings' ) ){
				return false;
			}

			if( !SSO_Settings::get( 'enforce_expiry', 1 ) ){
				return false;
			}

			$user_id = get_current_user_id();

			/**
			* Only SSO provisioned accounts are subject to this. A user created in
			* wp-admin has no application token and no expiry, so blocking them
			* would be meaningless and would risk locking out the site's own staff.
			*/
			if( !SSO_Users::is_sso_user( $user_id ) ){
				return false;
			}

			/**
			* An administrator is never blocked, even when provisioned by SSO.
			* Being unable to reach the site to fix a misconfiguration is a worse
			* outcome than an admin seeing content slightly past their token expiry.
			*/
			if( user_can( $user_id, 'manage_options' ) ){
				return false;
			}

			$expiry = SSO_Users::get_token_expiry( $user_id );

			//no expiry recorded: nothing to enforce, see SSO_Session for the same rule
			if( $expiry <= 0 ){
				return false;
			}

			if( $expiry >= time() ){
				return false;
			}

			/**
			* The SSO endpoints must stay reachable. A user arriving with a fresh
			* token would otherwise be blocked by their old expiry before the new
			* token had a chance to replace it.
			*/
			if( self::is_sso_route() ){
				return false;
			}

			return (bool) apply_filters( 'company_sso_should_block', true, $user_id );
		}

		/**
		* Whether this request is one of the SSO entry points.
		* @return (Bool) True for /sso and /sso/complete
		*/
		private static function is_sso_route(){
			if( class_exists( 'SSO_Endpoint' ) && get_query_var( SSO_Endpoint::QUERY_VAR ) ){
				return true;
			}

			$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
			$base = (string) wp_parse_url( home_url(), PHP_URL_PATH );
			$path = trim( strtolower( substr( $path, strlen( rtrim( $base, '/' ) ) ) ), '/' );

			return in_array( $path, array( 'sso', 'sso/complete' ), true );
		}

		/**
		* The heading, body and button label, from settings with defaults.
		* @return (Array) { heading, body, button }
		*/
		public static function get_content(){
			$defaults = array(
				'heading' => __( 'Your session has expired', 'knowall-child' ),
				'body'    => __( 'Your access to this site is managed by the Collaboration application. Please sign in again from the application to continue.', 'knowall-child' ),
				'button'  => __( 'Sign in again', 'knowall-child' ),
			);

			$content = array(
				'heading' => (string) SSO_Settings::get( 'blocked_heading' ),
				'body'    => (string) SSO_Settings::get( 'blocked_body' ),
				'button'  => (string) SSO_Settings::get( 'blocked_button' ),
			);

			foreach( $content as $key => $value ){
				if( '' === trim( $value ) ){
					$content[ $key ] = $defaults[ $key ];
				}
			}

			return $content;
		}

		/**
		* Send the notice and stop.
		*
		* Everything is inline: a page that exists to say "you cannot see this site"
		* should not depend on the site's own stylesheets loading, and pulling in the
		* theme's assets would drag the header and navigation markup with them.
		*
		* @return (Void)
		*/
		private function render(){
			$content = self::get_content();

			/**
			* The application's login URL, and only that. An empty setting means no
			* button is shown at all rather than a link back to this same page -
			* get_login_url() falls back to the site home, which from here would be
			* a loop straight back into the notice.
			*/
			$login_url = '';

			if( !empty( SSO_Settings::get_login_urls() ) ) {
				$login_url = SSO_Settings::get_login_url();
			}

			self::output_notice( $content, $login_url );
			//output_notice exits
		}

		/**
		* The standalone notice page itself, shared with SSO_Gate so a visitor who
		* arrives without signing in sees the same screen as one whose session ended.
		*
		* @param (Array) $content heading, body and button text
		* @param (String) $login_url Where the button goes; empty hides the button
		* @return (Void)
		*/
		public static function output_notice( array $content, $login_url = '' ){
			//403: the request was understood, the credentials are missing or no longer valid
			status_header( 403 );
			nocache_headers();

			//no indexing - this is a private interstitial, not site content
			header( 'X-Robots-Tag: noindex, nofollow', true );

			if( !headers_sent() ){
				header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
			}

			?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex, nofollow" />
	<title><?php echo esc_html( $content['heading'] ); ?></title>
	<style>
		*, *::before, *::after { box-sizing: border-box; }

		body {
			margin: 0;
			min-height: 100vh;
			display: flex;
			align-items: center;
			justify-content: center;
			padding: 24px;
			background: #f5f6f8;
			color: #1d2327;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
			line-height: 1.6;
			-webkit-font-smoothing: antialiased;
		}

		.sso-blocked {
			width: 100%;
			max-width: 460px;
			background: #fff;
			border: 1px solid #e2e4e7;
			border-radius: 8px;
			padding: 40px 32px;
			text-align: center;
			box-shadow: 0 1px 3px rgba( 0, 0, 0, .06 );
		}

		.sso-blocked__icon {
			width: 48px;
			height: 48px;
			margin: 0 auto 20px;
			color: #b32d2e;
		}

		.sso-blocked__icon svg { width: 100%; height: 100%; display: block; }

		.sso-blocked__heading {
			margin: 0 0 12px;
			font-size: 22px;
			line-height: 1.3;
			font-weight: 600;
		}

		.sso-blocked__body {
			margin: 0;
			font-size: 15px;
			color: #50575e;
		}

		.sso-blocked__action { margin-top: 28px; }

		.sso-blocked__button {
			display: inline-block;
			padding: 12px 28px;
			border-radius: 4px;
			background: #2271b1;
			color: #fff;
			font-size: 15px;
			font-weight: 500;
			text-decoration: none;
			transition: background .15s ease;
		}

		.sso-blocked__button:hover,
		.sso-blocked__button:focus { background: #135e96; color: #fff; }

		.sso-blocked__button:focus-visible { outline: 2px solid #2271b1; outline-offset: 2px; }

		/* narrow phones: let the card use the full width */
		@media ( max-width: 480px ) {
			body { padding: 16px; }
			.sso-blocked { padding: 32px 20px; }
			.sso-blocked__heading { font-size: 20px; }
			.sso-blocked__button { display: block; }
		}

		@media ( prefers-color-scheme: dark ) {
			body { background: #1d2327; color: #f0f0f1; }
			.sso-blocked { background: #2c3338; border-color: #3c434a; }
			.sso-blocked__body { color: #c3c4c7; }
		}
	</style>
</head>
<body>
	<main class="sso-blocked" role="main">
		<div class="sso-blocked__icon" aria-hidden="true">
			<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round">
				<circle cx="12" cy="12" r="9" />
				<path d="M12 7v5l3 2" />
			</svg>
		</div>

		<h1 class="sso-blocked__heading"><?php echo esc_html( $content['heading'] ); ?></h1>

		<p class="sso-blocked__body"><?php echo esc_html( $content['body'] ); ?></p>

		<?php if( '' !== $login_url ): ?>
			<div class="sso-blocked__action">
				<a class="sso-blocked__button" href="<?php echo esc_url( $login_url ); ?>"><?php echo esc_html( $content['button'] ); ?></a>
			</div>
		<?php endif; ?>
	</main>
</body>
</html>
			<?php

			exit;
		}

	}
}
