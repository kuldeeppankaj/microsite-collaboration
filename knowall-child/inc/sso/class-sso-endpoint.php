<?php
/**
* SSO_Endpoint
*
* SSO Authentication Module - Phases 3, 4, 5, 6, 8 and 9.
*
* Two entry points onto the same pipeline:
*
*   GET  /sso?token=JWT                          the browser redirect target
*   POST /wp-json/company/v1/sso/login            server to server, returns JSON
*   POST /wp-json/company/v1/sso/logout           ends the session
*
* The pipeline is: verify the token, consume its jti, resolve the profile, check
* the status, provision the user, map the role, open a WordPress session.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Endpoint' ) ){

	class SSO_Endpoint {

		const REST_NAMESPACE = 'company/v1';

		//the query var the pretty /sso route resolves to
		const QUERY_VAR = 'company_sso';

		//app value read from a JSON body, which $_REQUEST does not carry
		private $app_hint = '';

		//Constructor
		function __construct(){
			add_action( 'init', array( $this, 'add_rewrite' ) );
			add_filter( 'query_vars', array( $this, 'add_query_var' ) );
			add_action( 'template_redirect', array( $this, 'handle_redirect' ) );
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );

			/**
			* Cross origin support for the SSO route.
			*
			* Needed when the application calls the endpoint from a browser - a
			* single page app on its own domain, for instance. Without the response
			* headers below the browser blocks the call before the JSON is ever
			* read, so the request appears to fail even though WordPress handled it.
			*
			* Priority 15 runs after WordPress has sent its own REST CORS headers,
			* so the origin specific values here replace them rather than being
			* appended alongside.
			*/
			add_filter( 'rest_pre_serve_request', array( $this, 'send_cors_headers' ), 15 );

			//answers the browser's OPTIONS probe before the route is dispatched
			add_action( 'rest_api_init', array( $this, 'handle_preflight' ), 5 );

			/**
			* Restrict which origins WordPress itself treats as allowed.
			*
			* Core's rest_send_cors_headers echoes back any Origin it is given and
			* sends Access-Control-Allow-Credentials: true alongside it, which means
			* by default any website can call the REST API with a visitor's cookies
			* and read the response. That is core behaviour, not something this
			* module introduced, but leaving it in place would undo the point of
			* having an allow list at all.
			*
			* allowed_http_origins is the supported way to narrow it: an origin that
			* is not returned here is not echoed by core.
			*/
			add_filter( 'allowed_http_origins', array( $this, 'filter_allowed_origins' ) );

			/**
			* Safety net for /sso, independent of the rewrite rules.
			*
			* The pretty route depends on flushed rewrite rules, which is the one
			* part of this module that does not travel with the code: a fresh
			* deployment, a copied database or a plugin that rebuilds permalinks can
			* all leave /sso returning a 404 while everything else works.
			*
			* Matching the path directly on parse_request removes that dependency -
			* the endpoint answers even when the rewrite is missing entirely.
			*/
			add_action( 'parse_request', array( $this, 'catch_sso_path' ) );
		}

		/**
		* Recognise /sso from the request path when the rewrite has not been
		* flushed on this environment.
		*
		* @param (Object) $wp The WP request object
		* @return (Void)
		*/
		function catch_sso_path( $wp ){
			//already resolved by the rewrite - still handled here, see below
			$var = isset( $wp->query_vars[ self::QUERY_VAR ] ) ? (string) $wp->query_vars[ self::QUERY_VAR ] : '';

			if( '' === $var ){
				$path = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH );

				/**
				* Compared against the site's own path so this works in a
				* subdirectory install, where REQUEST_URI is /subdir/sso rather
				* than /sso.
				*/
				$base = (string) wp_parse_url( home_url(), PHP_URL_PATH );
				$path = '/' . ltrim( substr( $path, strlen( rtrim( (string) $base, '/' ) ) ), '/' );
				$path = trim( strtolower( $path ), '/' );

				if( 'sso' === $path ){
					$var = '1';
				} elseif( 'sso/complete' === $path ) {
					$var = 'complete';
				} else {
					return;
				}

				$wp->query_vars[ self::QUERY_VAR ] = $var;
			}

			/**
			* The redemption route is handled before the main query runs, for the
			* same reason as /sso: neither has a post behind it, so letting the
			* request continue would have WordPress prepare a 404.
			*/
			if( 'complete' === $var ){
				$this->complete_handoff();
				//complete_handoff exits
			}

			/**
			* Handle it here rather than waiting for template_redirect.
			*
			* /sso has no post behind it, so letting the request continue means the
			* main query finds nothing and WordPress prepares a 404 - which is what
			* the user would see if the sign-in failed. Acting now, before the query
			* runs, means the response is always a redirect and the 404 machinery is
			* never reached.
			*/
			$this->handle_redirect( true );
		}

		/**
		* Register the /sso rewrite.
		*/
		function add_rewrite(){
			add_rewrite_rule( '^sso/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top' );

			//the handoff redemption route - see complete_handoff()
			add_rewrite_rule( '^sso/complete/?$', 'index.php?' . self::QUERY_VAR . '=complete', 'top' );
		}

		/**
		* Handle GET /sso/complete?code=...
		*
		* The second half of the server-to-server flow. The application's server has
		* already posted the token and received a one-time code; this is the browser
		* arriving with that code, which is what makes it possible to give the
		* browser a cookie.
		*
		* No token is involved here. The code is a random lookup key that was issued
		* only after the token was fully verified, so nothing is being trusted a
		* second time.
		*/
		private function complete_handoff(){
			if( !class_exists( 'SSO_Handoff' ) ){
				return;
			}

			$code = isset( $_GET['code'] ) ? trim( (string) wp_unslash( $_GET['code'] ) ) : '';

			$claim = SSO_Handoff::redeem( $code );

			if( is_wp_error( $claim ) ){
				SSO_Log::failure( 'handoff', array(
					'message' => $claim->get_error_code() . ': ' . $claim->get_error_message(),
				) );

				self::log_response( $this->status_for_error( $claim ), array(
					'success' => false,
					'code'    => $claim->get_error_code(),
					'message' => $claim->get_error_message(),
					'via'     => 'GET /sso/complete',
				) );

				$this->redirect_on_failure( $claim );
				//redirect_on_failure exits
			}

			/**
			* The session window opens when the browser arrives, not when the token
			* was minted.
			*
			* This is the point at which the user actually starts browsing - the token
			* was posted server to server some moments earlier - so the configured
			* session length is measured from here. The token's own exp governed
			* whether the code could be issued at all, and has no further say.
			*/
			if( class_exists( 'SSO_Users' ) ){
				update_user_meta( $claim['user_id'], SSO_Users::META_EXPIRY, SSO_Settings::get_session_expiry() );
			}

			$this->start_session( $claim['user_id'] );

			//the browser arrives from the application, so its Referer can identify it
			SSO_Settings::remember_app_origin( $claim['user_id'] );

			SSO_Log::success( 'handoff', array(
				'user_id' => $claim['user_id'],
				'message' => 'session opened from login code',
			) );

			self::log_response( 200, array(
				'success' => true,
				'user_id' => $claim['user_id'],
				'via'     => 'GET /sso/complete',
			) );

			wp_safe_redirect( $this->resolve_destination( isset( $_GET['redirect_to'] ) ? wp_unslash( $_GET['redirect_to'] ) : '' ) );
			exit;
		}


		/**
		* Expose the query var so WordPress keeps it.
		* @param (Array) $vars Existing query vars
		* @return (Array) Query vars
		*/
		function add_query_var( $vars ){
			$vars[] = self::QUERY_VAR;

			return $vars;
		}

		/**
		* Handle GET /sso?token=JWT
		*
		* This is what the main application redirects the browser to. On success
		* the auth cookie is set and the user is sent to the configured landing
		* page; on failure they go to the application login.
		*/
		function handle_redirect( $force = false ){
			/**
			* $force is passed when called from parse_request, where the global
			* query vars are not populated yet - the caller has already established
			* that this is an /sso request.
			*/
			$var = (string) get_query_var( self::QUERY_VAR );

			if( !$force && '' === $var ){
				return;
			}

			//the redemption route is a different handler, see complete_handoff()
			if( 'complete' === $var ){
				return;
			}

			/**
			* Accept the common parameter names, not just "token".
			*
			* The application decides what to call it, and a name mismatch is
			* indistinguishable from a missing token: both produce sso_no_token with
			* nothing to explain why. Reading the usual aliases removes a whole
			* class of integration failure that is otherwise invisible.
			*/
			$token = '';

			foreach( array( 'token', 'jwt', 'sso_token', 'access_token', 'id_token' ) as $key ){
				if( isset( $_GET[ $key ] ) && '' !== trim( (string) $_GET[ $key ] ) ){
					$token = trim( (string) wp_unslash( $_GET[ $key ] ) );
					break;
				}
			}

			$result = $this->authenticate( $token, 'redirect' );

			if( is_wp_error( $result ) ){
				/**
				* Logged here as well as inside authenticate(), so the log shows the
				* outcome of a browser sign-in the same way it does for the REST
				* route. Without this the GET path records the failure but never what
				* the user was actually sent, which reads as though the endpoint was
				* never reached at all.
				*/
				self::log_response( $this->status_for_error( $result ), array(
					'success' => false,
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'via'     => 'GET /sso',
				) );

				$this->redirect_on_failure( $result );
				//redirect_on_failure exits
			}

			self::log_response( 200, array(
				'success' => true,
				'user_id' => $result['user_id'],
				'created' => $result['created'],
				'role'    => $result['role'],
				'via'     => 'GET /sso',
			) );

			/**
			* The token is single use, but it is still sitting in the browser's
			* address bar and will end up in history and any referrer. Redirect
			* immediately so the landing page URL is clean.
			*/
			$destination = SSO_Settings::get( 'redirect_to' );
			$destination = $destination ? $destination : home_url( '/' );

			/**
			* An explicit ?redirect_to on the SSO URL is honoured, but only for a
			* URL on this site - wp_safe_redirect would fall back to the admin
			* otherwise, and an open redirect here would let the application's
			* login flow be used to bounce users anywhere.
			*/
			if( !empty( $_GET['redirect_to'] ) ){
				$requested = wp_unslash( (string) $_GET['redirect_to'] );
				$validated = wp_validate_redirect( $requested, '' );

				if( $validated ){
					$destination = $validated;
				}
			}

			wp_safe_redirect( $destination );
			exit;
		}

		/**
		* Add the configured origins to the list WordPress will echo.
		*
		* Additive rather than replacing: the defaults are the site's own scheme and
		* host variants, and removing those would break same origin admin requests.
		*
		* @param (Array) $origins Origins core already allows
		* @return (Array) Origins
		*/
		function filter_allowed_origins( $origins ){
			$origins = is_array( $origins ) ? $origins : array();

			return array_values( array_unique( array_merge( $origins, SSO_Settings::get_allowed_origins() ) ) );
		}

		/**
		* Send cross origin headers for the SSO routes.
		*
		* Scoped to this namespace deliberately: opening the whole REST API to a
		* third party origin would expose every other route as well, including ones
		* that act on behalf of the logged in user.
		*
		* @param (Bool) $served Whether the request has already been served
		* @return (Bool) $served, untouched
		*/
		function send_cors_headers( $served ){
			$origin = get_http_origin();

			if( !$origin ){
				return $served;
			}

			//only this module's routes
			$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

			if( false === strpos( $route, '/sso/' ) ){
				return $served;
			}

			$allowed = SSO_Settings::get_allowed_origins();

			/**
			* The origin is echoed back verbatim, never a wildcard. A credentialed
			* request - which this is, because the response sets a session cookie -
			* is rejected by browsers when the allowed origin is "*", and echoing an
			* unvalidated origin would let any site call this endpoint with the
			* user's cookies.
			*/
			if( !in_array( $origin, $allowed, true ) ){
				/**
				* Core has already sent Access-Control-Allow-Origin for this origin,
				* echoing whatever was asked for, together with
				* Allow-Credentials: true. On this route that is an open door: any
				* site could post here and read the response. The headers are
				* removed so a browser refuses the cross origin call.
				*/
				header_remove( 'Access-Control-Allow-Origin' );
				header_remove( 'Access-Control-Allow-Credentials' );
				header_remove( 'Access-Control-Expose-Headers' );
				header_remove( 'Access-Control-Allow-Headers' );
				header_remove( 'Access-Control-Allow-Methods' );

				return $served;
			}

			header( 'Access-Control-Allow-Origin: ' . $origin );

			//without this the browser discards the Set-Cookie on a cross origin call
			header( 'Access-Control-Allow-Credentials: true' );

			//caches must not serve one origin's response to another
			header( 'Vary: Origin', false );

			return $served;
		}

		/**
		* Answer the preflight OPTIONS request.
		*
		* A cross origin POST carrying Content-Type: application/json is not a
		* "simple" request, so the browser sends OPTIONS first and only proceeds if
		* the method and headers it intends to use are approved. WordPress does not
		* answer that for a custom route, so the actual POST is never attempted.
		*
		* Hooked early on rest_api_init, before the route is matched, because a
		* preflight carries no body and must not run the login pipeline.
		*/
		function handle_preflight(){
			if( !isset( $_SERVER['REQUEST_METHOD'] ) || 'OPTIONS' !== $_SERVER['REQUEST_METHOD'] ){
				return;
			}

			$origin = get_http_origin();

			if( !$origin ){
				return;
			}

			$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

			if( false === strpos( $route, '/sso/' ) ){
				return;
			}

			if( !in_array( $origin, SSO_Settings::get_allowed_origins(), true ) ){
				/**
				* Refused, and core's permissive headers are stripped rather than
				* left in place - see send_cors_headers() for why echoing an
				* arbitrary origin on this route would be an open door.
				*
				* 403 with no CORS headers is what a browser needs to see: the
				* preflight fails, so the real request is never sent.
				*/
				header_remove( 'Access-Control-Allow-Origin' );
				header_remove( 'Access-Control-Allow-Credentials' );
				header_remove( 'Access-Control-Expose-Headers' );
				header_remove( 'Access-Control-Allow-Headers' );
				header_remove( 'Access-Control-Allow-Methods' );

				status_header( 403 );
				exit;
			}

			header( 'Access-Control-Allow-Origin: ' . $origin );
			header( 'Access-Control-Allow-Credentials: true' );
			header( 'Access-Control-Allow-Methods: POST, OPTIONS' );
			header( 'Access-Control-Allow-Headers: Content-Type, X-WP-Nonce' );
			//how long the browser may reuse this approval
			header( 'Access-Control-Max-Age: 600' );
			header( 'Vary: Origin', false );

			//204: approval granted, no body to send
			status_header( 204 );
			exit;
		}

		/**
		* Register the REST routes.
		*/
		function register_routes(){
			register_rest_route( self::REST_NAMESPACE, '/sso/login', array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( $this, 'rest_login' ),
				/**
				* Public by design: the JWT signature IS the credential. A
				* permission callback requiring an existing WordPress session
				* would make single sign-on impossible.
				*/
				'permission_callback' => '__return_true',
				/**
				* token is not declared required: the callback also accepts jwt,
				* sso_token, access_token and id_token, and a required arg would
				* reject those with a generic REST error before the callback runs -
				* losing the specific reason the log would otherwise record.
				*/
				'args'                => array(
					'token' => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			) );

			register_rest_route( self::REST_NAMESPACE, '/sso/logout', array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_logout' ),
				'permission_callback' => '__return_true',
			) );
		}

		/**
		* POST /wp-json/company/v1/sso/login
		* @param (Object) $request The REST request
		* @return (Object) REST response
		*/
		function rest_login( $request ){
			//same aliases the browser route accepts, for the same reason
			$token = '';

			foreach( array( 'token', 'jwt', 'sso_token', 'access_token', 'id_token' ) as $key ){
				$value = $request->get_param( $key );

				if( is_string( $value ) && '' !== trim( $value ) ){
					$token = trim( $value );
					break;
				}
			}

			/**
			* Whether this request came from a browser navigation rather than a
			* script.
			*
			* It matters because a WordPress session is a cookie: it is delivered in
			* the response to whoever made the request. A browser that navigated
			* here can receive and keep that cookie, so the right answer is a
			* redirect - the user ends up on the site, logged in. A script gets
			* JSON, because a redirect would be meaningless to it.
			*
			* Detected from the Accept header preferring HTML, which fetch() and
			* server side HTTP clients do not send.
			*/
			foreach( array( 'app', 'app_origin' ) as $key ){
				$value = $request->get_param( $key );

				if( is_string( $value ) && '' !== trim( $value ) ){
					$this->app_hint = trim( $value );
					break;
				}
			}

			$accept       = (string) $request->get_header( 'accept' );
			$is_browser   = ( false !== stripos( $accept, 'text/html' ) );

			$result = $this->authenticate( $token, 'rest' );

			if( is_wp_error( $result ) ){
				$status = $this->status_for_error( $result );

				$body = array(
					'success' => false,
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				);

				self::log_response( $status, $body );

				//a browser gets sent somewhere it can read, not a JSON error blob
				if( $is_browser ){
					$this->redirect_on_failure( $result );
					//redirect_on_failure exits
				}

				return new WP_REST_Response( $body, $status );
			}

			$body = array(
				'success'      => true,
				'user_id'      => $result['user_id'],
				'created'      => $result['created'],
				'role'         => $result['role'],
				'redirect_to'  => SSO_Settings::get( 'redirect_to' ),
				'token_expiry'    => $result['token_expiry'],
				//when this person will actually be signed out of this site
				'session_expires' => isset( $result['session_expires'] ) ? $result['session_expires'] : $result['token_expiry'],
				'session_minutes' => isset( $result['session_minutes'] ) ? $result['session_minutes'] : 0,
			);

			/**
			* A one-time login URL, for a caller that is not the user's browser.
			*
			* The session cookie set by authenticate() has been delivered to whoever
			* made this request. When that is the application's own server, the
			* cookie is useless - the server cannot pass it to the user's browser,
			* so the user would arrive provisioned but logged out.
			*
			* login_url solves that without the application having to change how it
			* calls this endpoint: it redirects the browser to this URL instead of to
			* the site root, and the browser's own request is what receives the
			* cookie. Single use, and valid for one minute.
			*
			* Not included for a browser request, which is redirected below and has
			* the cookie already.
			*/
			if( !$is_browser && class_exists( 'SSO_Handoff' ) ){
				$code = SSO_Handoff::issue( $result['user_id'], $result['token_expiry'] );

				if( !is_wp_error( $code ) ){
					$body['login_url'] = SSO_Handoff::url( $code );
				} else {
					/**
					* Reported rather than hidden: without a login_url the
					* application has nothing to redirect to, and the sign-in would
					* fail silently at the last step.
					*/
					SSO_Log::failure( 'handoff', array(
						'user_id' => $result['user_id'],
						'message' => $code->get_error_code() . ': ' . $code->get_error_message(),
					) );
				}
			}

			self::log_response( 200, $body );

			/**
			* A browser submitted this, so the auth cookie is already in the
			* response headers. Redirecting sends the user onto the site with that
			* cookie, which is what actually completes the sign-in - returning JSON
			* here would leave them looking at raw output, logged in but stranded.
			*/
			if( $is_browser ){
				$destination = $this->resolve_destination( $request->get_param( 'redirect_to' ) );

				wp_safe_redirect( $destination );
				exit;
			}

			return new WP_REST_Response( $body, 200 );
		}

		/**
		* Where to send a user after a successful sign-in.
		*
		* An explicit redirect_to is honoured, but only when it points at this site.
		* wp_validate_redirect returning empty means the URL was off site, and
		* allowing that would turn the sign-in flow into an open redirect - a
		* phishing link that genuinely authenticates before bouncing the user
		* somewhere else.
		*
		* @param (String) $requested The requested redirect_to, if any
		* @return (String) A safe URL on this site
		*/
		private function resolve_destination( $requested ){
			$destination = SSO_Settings::get( 'redirect_to' );
			$destination = $destination ? $destination : home_url( '/' );

			if( !empty( $requested ) ){
				$validated = wp_validate_redirect( (string) $requested, '' );

				if( $validated ){
					$destination = $validated;
				}
			}

			return $destination;
		}

		/**
		* Debug only: log that a request arrived, with the raw token.
		*
		* Runs before any validation, so it fires even for a token that turns out
		* to be expired, replayed or forged. Silent unless debug_tokens is on,
		* because the token it writes is a usable credential.
		*
		* @param (String) $token The raw JWT as received
		* @param (String) $context redirect or rest
		* @return (Void)
		*/
		private static function log_arrival( $token, $context ){
			if( !class_exists( 'SSO_Log' ) || !SSO_Settings::get( 'logging' ) ){
				return;
			}

			if( !SSO_Settings::get( 'debug_tokens' ) ){
				return;
			}

			$token = (string) $token;

			/**
			* The subject is peeked from the UNVERIFIED payload purely to make the
			* row identifiable. Nothing is decided from it - validation has not run
			* yet, and this value may well be attacker supplied.
			*/
			$peeked  = ( '' !== $token && method_exists( 'SSO_JWT', 'peek' ) ) ? SSO_JWT::peek( $token ) : array();
			$subject = ( is_array( $peeked ) && isset( $peeked['sub'] ) ) ? (string) $peeked['sub'] : '';

			$message  = 'via ' . ( 'rest' === $context ? 'POST /sso/login' : 'GET /sso' );
			$message .= ' | token: ' . ( '' === $token ? '(none supplied)' : $token );

			SSO_Log::record( 'arrived', 'info', array(
				'subject' => $subject,
				'message' => $message,
			) );
		}

		/**
		* Write the HTTP status and response body to the SSO log.
		*
		* The log records the outcome of each attempt but not what was actually
		* sent back. Storing the exact body makes an integration problem
		* answerable from the log alone, instead of asking the application team to
		* re-run the request and quote what they saw.
		*
		* @param (Int) $status The HTTP status code
		* @param (Array) $body The response body
		* @return (Void)
		*/
		private static function log_response( $status, array $body ){
			if( !class_exists( 'SSO_Log' ) || !SSO_Settings::get( 'logging' ) ){
				return;
			}

			/**
			* The body carries no token and no secret - only ids, a role, a
			* redirect and an expiry - so it is safe to store verbatim. Encoded
			* rather than summarized so it can be compared byte for byte against
			* what the caller received.
			*/
			$encoded = wp_json_encode( $body );

			SSO_Log::record(
				'response',
				!empty( $body['success'] ) ? 'success' : 'failure',
				array(
					'user_id' => isset( $body['user_id'] ) ? (int) $body['user_id'] : 0,
					'role'    => isset( $body['role'] ) ? (string) $body['role'] : '',
					'message' => 'HTTP ' . (int) $status . ' ' . ( false === $encoded ? '(unencodable body)' : $encoded ),
				)
			);
		}

		/**
		* POST /wp-json/company/v1/sso/logout
		* @param (Object) $request The REST request
		* @return (Object) REST response
		*/
		function rest_logout( $request ){
			$user_id = get_current_user_id();

			//resolved before wp_logout() clears the user it depends on
			$login_url = SSO_Settings::get_login_url( $user_id );

			if( $user_id ){
				SSO_Log::success( 'logout', array(
					'user_id' => $user_id,
					'subject' => (string) get_user_meta( $user_id, SSO_Users::META_APP_ID, true ),
				) );
			}

			wp_logout();

			return new WP_REST_Response( array(
				'success'   => true,
				'login_url' => $login_url,
			), 200 );
		}

		/**
		* The authentication pipeline, shared by both entry points.
		*
		* @param (String) $token The raw JWT
		* @param (String) $context redirect or rest, for the audit trail
		* @return (Array|WP_Error) { user_id, created, role, token_expiry }
		*/
		private function authenticate( $token, $context = 'redirect' ){
			/**
			* Debug only: record that a request reached the endpoint at all, before
			* anything is validated.
			*
			* This is the row that answers "did the user actually land?" - without
			* it, a user who never arrived and a user whose token was rejected look
			* identical, because both end with no session.
			*/
			self::log_arrival( $token, $context );

			//Phase 4 - the module must be switched on
			if( !SSO_Settings::get( 'enabled' ) ){
				SSO_Log::failure( 'login', array( 'message' => 'SSO is disabled' ) );

				return new WP_Error( 'sso_disabled', __( 'Single sign-on is not enabled on this site.', 'knowall-child' ) );
			}

			if( '' === trim( (string) $token ) ){
				SSO_Log::failure( 'login', array( 'message' => 'No token supplied' ) );

				return new WP_Error( 'sso_no_token', __( 'No token was supplied.', 'knowall-child' ) );
			}

			//Phase 4 - signature, issuer, audience, expiry
			$payload = SSO_JWT::decode( $token, SSO_Settings::get_jwt_config() );

			if( is_wp_error( $payload ) ){
				/**
				* The subject is read from the UNVERIFIED payload purely so the
				* log entry is useful. It is never used for a decision - the
				* request is already being rejected.
				*/
				$peeked = SSO_JWT::peek( $token );

				SSO_Log::failure( 'login', array(
					'subject' => isset( $peeked['sub'] ) ? (string) $peeked['sub'] : '',
					'message' => $payload->get_error_code() . ': ' . $payload->get_error_message(),
				) );

				return $payload;
			}

			$subject = isset( $payload['sub'] ) ? (string) $payload['sub'] : '';

			//replay protection - the token is spent once used
			$replay = $this->consume_token( $payload, $subject );

			if( is_wp_error( $replay ) ){
				return $replay;
			}

			//Phase 5 - resolve the profile, from the token or the application
			$profile = SSO_Profile_Client::get_profile( $payload, $token );

			if( is_wp_error( $profile ) ){
				SSO_Log::failure( 'profile', array(
					'subject' => $subject,
					'message' => $profile->get_error_code() . ': ' . $profile->get_error_message(),
				) );

				return $profile;
			}

			//Phase 4 - the user must be active in the application
			if( 'ACTIVE' !== strtoupper( (string) $profile['status'] ) ){
				SSO_Log::failure( 'login', array(
					'subject' => $subject,
					'message' => 'Account status is ' . $profile['status'],
				) );

				return new WP_Error( 'sso_inactive', __( 'This account is not active.', 'knowall-child' ) );
			}

			//Phases 6, 7 and 8 - create or update, store meta, map role
			$provisioned = SSO_Users::provision( $profile );

			if( is_wp_error( $provisioned ) ){
				SSO_Log::failure( 'provision', array(
					'subject' => $subject,
					'message' => $provisioned->get_error_code() . ': ' . $provisioned->get_error_message(),
				) );

				return $provisioned;
			}

			//Phase 9 - open the WordPress session
			$this->start_session( $provisioned['user_id'] );

			//remember which application sent this user, so expiry sends them back there
			SSO_Settings::remember_app_origin( $provisioned['user_id'], $this->app_hint );

			SSO_Log::success( 'login', array(
				'subject' => $subject,
				'user_id' => $provisioned['user_id'],
				'role'    => $provisioned['role'],
				'message' => ( $provisioned['created'] ? 'created' : 'updated' ) . ' via ' . $context,
			) );

			/**
			* session_expires is what the caller actually wants to know - when this
			* person will be signed out of this site. token_expiry is kept alongside
			* it for the application's own reference, and because removing a field
			* from a published response would break anything already reading it.
			*/
			return array(
				'user_id'        => $provisioned['user_id'],
				'created'        => $provisioned['created'],
				'role'           => $provisioned['role'],
				'token_expiry'   => SSO_Users::get_token_expiry( $provisioned['user_id'] ),
				'session_expires' => SSO_Users::get_token_expiry( $provisioned['user_id'] ),
				'session_minutes' => SSO_Settings::get_session_minutes(),
			);
		}

		/**
		* Consume the token's jti so it cannot be replayed.
		*
		* @param (Array) $payload The verified payload
		* @param (String) $subject The subject, for the log
		* @return (Bool|WP_Error) True when this is the token's first use
		*/
		private function consume_token( array $payload, $subject ){
			if( !SSO_Settings::get( 'require_jti', 1 ) ){
				return true;
			}

			$jti = isset( $payload['jti'] ) ? trim( (string) $payload['jti'] ) : '';

			if( '' === $jti ){
				SSO_Log::failure( 'login', array(
					'subject' => $subject,
					'message' => 'Token has no jti claim and replay protection is required',
				) );

				return new WP_Error( 'sso_no_jti', __( 'The token cannot be accepted because it carries no unique id.', 'knowall-child' ) );
			}

			$claimed = SSO_Nonce_Store::claim(
				$jti,
				$subject,
				isset( $payload['exp'] ) ? absint( $payload['exp'] ) : 0
			);

			if( !$claimed ){
				SSO_Log::failure( 'replay', array(
					'subject' => $subject,
					'message' => 'Token has already been used',
				) );

				return new WP_Error( 'sso_token_replayed', __( 'This sign-in link has already been used. Please sign in again from the application.', 'knowall-child' ) );
			}

			return true;
		}

		/**
		* Open a WordPress session for a user - Phase 9.
		* @param (Int) $user_id The user ID
		*/
		private function start_session( $user_id ){
			$user_id = absint( $user_id );

			//clear anything from a previous session before issuing the new cookie
			wp_destroy_current_session();
			wp_clear_auth_cookie();

			wp_set_current_user( $user_id );

			/**
			* Not "remembered": the session should not outlive the application's
			* own, and the token is only valid for an hour. The second argument
			* being false gives the shorter cookie lifetime.
			*
			* The secure flag is taken from the SITE URL rather than from is_ssl().
			*
			* Behind a load balancer or reverse proxy - which is how most staging and
			* production hosting terminates TLS - PHP sees a plain HTTP connection
			* from the proxy, so is_ssl() returns false even though the browser is on
			* HTTPS. Passing that false sets a non-secure cookie on an HTTPS site.
			* WordPress then looks for a secure logged_in cookie, does not find one,
			* and treats the visitor as anonymous: the sign-in appears to succeed,
			* the redirect happens, and the user lands logged out.
			*
			* home_url() is what the site actually is, and it is what WordPress
			* itself compares against when deciding cookie scope, so it is the
			* correct source for this decision.
			*/
			$secure = ( 'https' === strtolower( (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) ) ) || is_ssl();

			wp_set_auth_cookie( $user_id, false, $secure );

			do_action( 'wp_login', get_userdata( $user_id )->user_login, get_userdata( $user_id ) );
		}

		/**
		* Send a rejected browser request onwards.
		* @param (Object) $error The failure
		*/
		private function redirect_on_failure( $error ){
			$login_url = SSO_Settings::get_login_url();

			/**
			* The error code travels as a query parameter so the application can
			* show a meaningful message. The human readable text is not passed,
			* to avoid reflecting arbitrary strings into another site's page.
			*/
			$login_url = add_query_arg( 'sso_error', rawurlencode( $error->get_error_code() ), $login_url );

			/**
			* wp_redirect rather than wp_safe_redirect: the destination is the
			* main application on a different host, which the safe variant would
			* reject. The URL comes from our own settings, not from the request.
			*/
			wp_redirect( $login_url );
			exit;
		}

		/**
		* The HTTP status that fits a failure.
		* @param (Object) $error The failure
		* @return (Int) HTTP status code
		*/
		private function status_for_error( $error ){
			$code = $error->get_error_code();

			$map = array(
				'sso_disabled'       => 503,
				'sso_no_token'       => 400,
				'sso_malformed'      => 400,
				'sso_bad_header'     => 400,
				'sso_bad_payload'    => 400,
				'sso_inactive'       => 403,
				'sso_token_replayed' => 409,
				'sso_no_jti'         => 400,
				//handoff redemption - a spent or stale code is not an auth failure
				'sso_handoff_bad_code'   => 400,
				'sso_handoff_used'       => 409,
				'sso_handoff_expired'    => 410,
				'sso_handoff_no_user'    => 410,
				'sso_handoff_not_stored' => 500,
				'sso_handoff_no_entropy' => 500,
			);

			if( isset( $map[ $code ] ) ){
				return $map[ $code ];
			}

			//signature, issuer, audience and expiry failures are all 401
			return 401;
		}

	}
}
