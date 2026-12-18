<?php
/**
* SSO_Gate
*
* Keeps the site closed to anyone who has not arrived through the training portal.
*
* Everything in the SSO module so far decides what a signed-in user may see. This
* covers the other side: a visitor with no session at all, typing or pasting a
* URL straight into the browser. Without it the site is simply public to anyone
* who knows an address, however carefully the roles are set up.
*
* What a signed-out visitor gets is one of two things, chosen in Settings > SSO:
*
*  page      a standalone screen with no header, footer, navigation or content - only
*            a button to the training portal. The default. It cannot loop, and it
*            still works if the portal is down.
*  redirect  straight to the portal's login URL.
*
* Nothing changes for anyone who is signed in, and nothing changes for how people
* sign in: /sso, /sso/complete and the SSO REST routes are never gated, and
* wp-login.php is not touched, so accounts created in WordPress still sign in there.
*
* Fails open on purpose. If SSO is switched off, or no application login URL is
* configured, there is nowhere to send a visitor - so the gate does nothing rather
* than lock everybody, the site's own administrators included, out of their site.
*
* Deliberately NOT covered:
*  - admin-ajax.php. The knowledge base plugin runs its background jobs through an
*    anonymous request to it; gating it would break that.
*  - files served straight from /uploads/ by the web server or a CDN. WordPress
*    never sees those requests, so they need a server or CDN rule instead.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Gate' ) ){

	class SSO_Gate {

		const MODE_PAGE     = 'page';
		const MODE_REDIRECT = 'redirect';
		const MODE_OFF      = 'off';

		//Constructor
		function __construct(){
			/**
			* Priority 0: before SSO_Blocked (1) and the content guards, so a visitor
			* with no session never reaches code that assumes one. Late enough that
			* the query is resolved and is_admin() is reliable.
			*/
			add_action( 'template_redirect', array( $this, 'maybe_gate' ), 0 );

			//the REST API is the other way to read the site's content without a page
			add_filter( 'rest_authentication_errors', array( $this, 'gate_rest' ), 99 );
		}

		/**
		* The mode in force right now.
		*
		* @return (String) page, redirect or off
		*/
		public static function get_mode(){
			//a switch for local work and emergencies: define( 'COMPANY_SSO_GATE', false );
			if( defined( 'COMPANY_SSO_GATE' ) && !COMPANY_SSO_GATE ){
				return self::MODE_OFF;
			}

			if( !class_exists( 'SSO_Settings' ) || !SSO_Settings::get( 'enabled' ) ){
				return self::MODE_OFF;
			}

			//nowhere to send anyone - fail open, see the class comment
			if( empty( SSO_Settings::get_login_urls() ) ){
				return self::MODE_OFF;
			}

			$mode = (string) SSO_Settings::get( 'gate', self::MODE_PAGE );

			return in_array( $mode, array( self::MODE_PAGE, self::MODE_REDIRECT, self::MODE_OFF ), true )
				? $mode
				: self::MODE_PAGE;
		}

		/**
		* Whether the request carries a valid WordPress session.
		*
		* is_user_logged_in() alone is not enough for REST: core deliberately treats a
		* cookie request that lacks a REST nonce as anonymous, and some front end
		* calls made by the knowledge base plugin do not send one. Those calls come
		* from a signed-in person and work today, so the cookie itself is what is
		* checked here - the gate asks "is there a session", not "is it a nonce
		* authenticated one".
		*
		* @return (Bool) True when someone is signed in
		*/
		public static function has_session(){
			if( is_user_logged_in() ){
				return true;
			}

			return ( false !== wp_validate_auth_cookie( '', 'logged_in' ) );
		}

		/**
		* Turn a signed-out front end request away.
		* @return (Void)
		*/
		function maybe_gate(){
			//only the public front end: no admin, background or API request is a page view
			if( is_admin() || wp_doing_ajax() || wp_doing_cron() || defined( 'WP_CLI' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ){
				return;
			}

			$mode = self::get_mode();

			if( self::MODE_OFF === $mode ){
				return;
			}

			//someone is signed in: SSO_Blocked, the content guards and the rest take it from here
			if( is_user_logged_in() ){
				return;
			}

			if( self::is_exempt() ){
				return;
			}

			$login_url = SSO_Settings::get_login_url();

			/**
			* A redirect to a login URL on this same host would bounce straight back
			* into the gate, so that one case is shown as the page instead.
			*/
			if( self::MODE_REDIRECT === $mode && !self::is_same_host( $login_url ) ){
				wp_redirect( $login_url );
				exit;
			}

			SSO_Blocked::output_notice( self::get_content(), $login_url );
			//output_notice exits
		}

		/**
		* Close the REST API to a request with no session.
		*
		* @param (Mixed) $result Result of earlier authentication handlers
		* @return (Mixed) The result, or a 401 error
		*/
		function gate_rest( $result ){
			//an earlier handler has already decided
			if( true === $result || is_wp_error( $result ) ){
				return $result;
			}

			if( self::MODE_OFF === self::get_mode() || self::has_session() ){
				return $result;
			}

			$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
			$route = '/' . ltrim( $route, '/' );

			/**
			* The SSO routes are how people get in, so they are always open. The app
			* calls them before there is any session to speak of.
			*/
			if( 0 === strpos( $route, '/' . SSO_Endpoint::REST_NAMESPACE . '/sso/' ) ){
				return $result;
			}

			if( apply_filters( 'company_sso_gate_rest_exempt', false, $route ) ){
				return $result;
			}

			return new WP_Error(
				'company_sso_login_required',
				__( 'You must sign in through the training portal to use this.', 'knowall-child' ),
				array( 'status' => 401 )
			);
		}

		/**
		* Requests that must stay reachable without a session.
		* @return (Bool) True when this request is exempt
		*/
		private static function is_exempt(){
			//crawlers and browsers ask for these on their own; neither exposes content
			if( is_robots() || is_favicon() ){
				return true;
			}

			//the SSO entry points are how people sign in. They normally finish before
			//reaching this hook, but the gate must never be what stops a sign-in
			if( class_exists( 'SSO_Endpoint' ) && get_query_var( SSO_Endpoint::QUERY_VAR ) ){
				return true;
			}

			$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );
			$base = (string) wp_parse_url( home_url(), PHP_URL_PATH );
			$path = trim( strtolower( substr( $path, strlen( rtrim( $base, '/' ) ) ) ), '/' );

			if( in_array( $path, array( 'sso', 'sso/complete' ), true ) ){
				return true;
			}

			/**
			* For anything a site needs to leave open, e.g. a health check URL:
			*
			*   add_filter( 'company_sso_gate_exempt', function( $exempt ){
			*       return $exempt || is_page( 'status' );
			*   } );
			*/
			return (bool) apply_filters( 'company_sso_gate_exempt', false );
		}

		/**
		* Whether a URL is on this site's own host.
		* @param (String) $url The URL
		* @return (Bool) True for the same host
		*/
		private static function is_same_host( $url ){
			$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
			$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

			return ( '' === $host || $host === $home );
		}

		/**
		* The wording of the screen a signed-out visitor sees.
		*
		* Written for someone who simply has not come through the portal, which is
		* different from the expiry notice for someone whose session ended.
		*
		* @return (Array) heading, body and button
		*/
		public static function get_content(){
			return apply_filters( 'company_sso_gate_content', array(
				'heading' => __( 'This site is private', 'knowall-child' ),
				'body'    => __( 'Access to this site is through the Collaboration Room training portal. Please open it from the portal to continue.', 'knowall-child' ),
				'button'  => __( 'Go to the Training Portal', 'knowall-child' ),
			) );
		}

	}
}
