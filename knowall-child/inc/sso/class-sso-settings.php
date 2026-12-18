<?php
/**
* SSO_Settings
*
* Admin Configuration Module.
*
* Single source of truth for SSO configuration, plus the Settings page that
* edits it. Everything the other modules need - keys, issuer, audience, role
* map, logout URL - is read through here rather than from get_option directly,
* so defaults and sanitizing live in one place.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Settings' ) ){

	class SSO_Settings {

		const OPTION = 'company_sso_settings';
		const GROUP  = 'company_sso_settings_group';

		/**
		* Bounds for the session length.
		*
		* The floor stops a typo like 0 or 1 locking everyone out a moment after they
		* arrive; the ceiling is 24 hours, past which a "session" is really a
		* permanent login and the token has stopped meaning anything.
		*/
		const SESSION_MIN = 5;
		const SESSION_MAX = 1440;

		//Constructor
		function __construct(){
			add_action( 'admin_menu', array( $this, 'add_menu' ) );
			add_action( 'admin_init', array( $this, 'register_settings' ) );
		}

		/**
		* The configuration, with defaults applied.
		* @return (Array) Settings
		*/
		/**
		* Settings that may be pinned in wp-config.php instead of the database.
		*
		* A constant always wins over the saved value. Two reasons:
		*
		*   - the shared secret is a credential, and belongs in a file that is not
		*     in the database and therefore not in a database backup or an export
		*   - issuer and audience are environment specific, so pinning them stops a
		*     database copied from live to staging from carrying the wrong values
		*
		* @var (Array) Setting key => constant name
		*/
		const CONSTANTS = array(
			'shared_secret'    => 'COMPANY_SSO_SHARED_SECRET',
			'public_key'       => 'COMPANY_SSO_PUBLIC_KEY',
			'issuer'           => 'COMPANY_SSO_ISSUER',
			'audience'         => 'COMPANY_SSO_AUDIENCE',
			'profile_endpoint' => 'COMPANY_SSO_PROFILE_ENDPOINT',
		);

		public static function all(){
			$saved = get_option( self::OPTION, array() );
			$saved = is_array( $saved ) ? $saved : array();

			$defaults = array(
				'enabled'        => 0,
				'algorithm'      => 'RS256',
				'public_key'     => '',
				'shared_secret'  => '',
				'issuer'           => '',
				/**
				* Deliberately empty rather than home_url(). The audience is a
				* fixed identifier agreed with the application, so defaulting it to
				* the site URL would silently break every login the moment the site
				* moved to a new domain.
				*/
				'audience'         => '',
				'login_url'        => '',
				'redirect_to'      => home_url( '/' ),
				'profile_endpoint' => '',
				'require_jti'      => 1,
				/**
				* Domain used to synthesize an address when the application sends a
				* user with no email. Empty means "use the site's own host".
				*/
				'email_domain'     => '',
				/**
				* Origins allowed to call the SSO endpoint from a browser, one per
				* line. Empty means same origin only, which is the safe default -
				* cross origin credentialed requests are opt in.
				*/
				'allowed_origins'  => '',
				//wording for the expired-session notice; empty uses the built-in text
				'blocked_heading'  => '',
				'blocked_body'     => '',
				'blocked_button'   => '',
				'role_map'       => self::default_role_map(),
				'default_role'   => 'agent',
				'enforce_expiry' => 1,
				/**
				* What a visitor with no session sees: page (a lock screen with a button
				* to the portal), redirect (straight to the portal) or off. See SSO_Gate.
				*/
				'gate'           => 'page',
				/**
				* How long a signed-in session lasts, in minutes.
				*
				* Deliberately independent of the token's own exp claim. The token is a
				* one-time key that only has to survive the redirect from the
				* application - two minutes is ample and keeps the replay window small.
				* How long someone may then browse is this site's decision, not the
				* application's, so the two are configured separately.
				*/
				'session_minutes' => 60,
				'logging'        => 1,
				/**
				* Off by default and deliberately so: with this on, the log holds
				* raw tokens, which are credentials. Meant to be switched on for a
				* debugging session and switched back off.
				*/
				'debug_tokens'   => 0,
			);

			$all = wp_parse_args( $saved, $defaults );

			//constants override the database
			foreach( self::CONSTANTS as $key => $constant ){
				if( defined( $constant ) && '' !== (string) constant( $constant ) ){
					$all[ $key ] = (string) constant( $constant );
				}
			}

			/**
			* Landing page: rewritten onto this site's own host when the stored
			* value belongs to a different one.
			*
			* This setting holds a full URL, so unlike everything else it does not
			* follow home_url() automatically. A database copied between
			* environments - local to staging, staging to live - would otherwise
			* redirect users to the environment it came from, and a successful
			* sign-in would look like a failure because the browser lands on a host
			* that does not resolve.
			*
			* Only the host is replaced; any path is kept, so a landing page of
			* /dashboard stays /dashboard on the new domain.
			*/
			if( !empty( $all['redirect_to'] ) ){
				$all['redirect_to'] = self::localize_url( $all['redirect_to'] );
			}

			return $all;
		}

		/**
		* Move a URL onto this site's own host, keeping its path.
		*
		* Returns the site home when the value cannot be parsed, so a corrupt
		* setting can never send a user off site.
		*
		* @param (String) $url The stored URL
		* @return (String) A URL on this site
		*/
		private static function localize_url( $url ){
			$url  = (string) $url;
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

			/**
			* A stored value with a host but no scheme - "://example.com/" - is
			* rebuilt rather than trusted. wp_parse_url reads a host from it, so it
			* would otherwise pass the checks below and be returned as a redirect
			* target that no browser can follow.
			*/
			if( '' !== $host && '' === (string) wp_parse_url( $url, PHP_URL_SCHEME ) ){
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );

				return home_url( '' === $path ? '/' : $path );
			}

			//already ours, or a relative path - nothing to do
			if( '' === $host || $host === $home ){
				return $url;
			}

			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$path = ( '' === $path ) ? '/' : $path;

			return home_url( $path );
		}

		/**
		* Whether a setting is pinned by a constant, so the admin screen can show
		* it as read only rather than letting an edit be silently discarded.
		*
		* @param (String) $key Setting key
		* @return (Bool) True when a constant supplies the value
		*/
		/**
		* The domain to use when building a fallback email address.
		*
		* Falls back to the site's own host, which is always a real domain and so
		* always passes is_email(). Any leading scheme, @ or path a user might type
		* into the setting is stripped.
		*
		* @return (String) A bare domain, e.g. example.com
		*/
		/**
		* The origins permitted to call the SSO endpoint from a browser.
		*
		* Stored as free text so the field is easy to edit, normalized here to
		* scheme://host[:port] with no trailing slash - which is exactly the format
		* a browser sends in the Origin header, so comparison is a plain string
		* match rather than a fuzzy one.
		*
		* @return (Array) Normalized origins
		*/
		public static function get_allowed_origins(){
			$raw = (string) self::get( 'allowed_origins' );

			if( '' === trim( $raw ) ){
				return array();
			}

			$origins = array();

			foreach( preg_split( '/[\r\n,]+/', $raw ) as $line ){
				$line = trim( $line );

				if( '' === $line ){
					continue;
				}

				$parts = wp_parse_url( $line );

				//a bare host is assumed https, since that is what a real origin is
				if( empty( $parts['host'] ) ){
					$parts = wp_parse_url( 'https://' . ltrim( $line, '/' ) );
				}

				if( empty( $parts['host'] ) ){
					continue;
				}

				$scheme = isset( $parts['scheme'] ) && '' !== $parts['scheme'] ? strtolower( $parts['scheme'] ) : 'https';
				$origin = $scheme . '://' . strtolower( $parts['host'] );

				//the port is part of the origin: localhost:3000 is not localhost
				if( !empty( $parts['port'] ) ){
					$origin .= ':' . (int) $parts['port'];
				}

				$origins[ $origin ] = $origin;
			}

			return array_values( $origins );
		}

		/**
		* When a session that starts now should end.
		*
		* Fixed window: the expiry is stamped once at sign-in and never extended, so
		* someone who signs in at 09:00 with a 60 minute session is signed out at
		* 10:00 whether they were reading the whole time or not.
		*
		* @return (Int) A Unix timestamp
		*/
		public static function get_session_expiry(){
			return time() + ( self::get_session_minutes() * MINUTE_IN_SECONDS );
		}

		/**
		* The configured session length in minutes, clamped to something sensible.
		*
		* @return (Int) Minutes
		*/
		public static function get_session_minutes(){
			$minutes = (int) self::get( 'session_minutes', 60 );

			if( $minutes < self::SESSION_MIN ){
				$minutes = self::SESSION_MIN;
			}

			if( $minutes > self::SESSION_MAX ){
				$minutes = self::SESSION_MAX;
			}

			return (int) apply_filters( 'company_sso_session_minutes', $minutes );
		}

		public static function get_email_domain(){
			$domain = trim( (string) self::get( 'email_domain' ) );

			if( '' === $domain ){
				$domain = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			}

			//tolerate https://example.com/, @example.com and example.com alike
			$domain = preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $domain );
			$domain = ltrim( $domain, '@' );
			$domain = preg_replace( '#[/?].*$#', '', $domain );
			$domain = trim( $domain, '.' );

			return strtolower( $domain );
		}

		public static function is_pinned( $key ){
			return isset( self::CONSTANTS[ $key ] )
				&& defined( self::CONSTANTS[ $key ] )
				&& '' !== (string) constant( self::CONSTANTS[ $key ] );
		}

		/**
		* The "set in wp-config.php" note for a pinned field, or an empty string.
		*
		* @param (String) $key Setting key
		* @return (String) Escaped HTML
		*/
		private static function pinned_note( $key ){
			if( !self::is_pinned( $key ) ){
				return '';
			}

			/**
			* The format string is escaped, the substituted constant name is
			* escaped, and the code tags are added afterwards - so the markup
			* survives while both variable parts stay escaped.
			*/
			return '<br /><strong>' . sprintf(
				/* translators: %s: PHP constant name, wrapped in code tags */
				esc_html__( 'Set in wp-config.php as %s, so this field cannot be edited here.', 'knowall-child' ),
				'</strong><code>' . esc_html( self::CONSTANTS[ $key ] ) . '</code><strong>'
			) . '</strong>';
		}

		/**
		* One setting.
		* @param (String) $key Setting key
		* @param (Mixed) $fallback Returned when unset
		* @return (Mixed) The value
		*/
		public static function get( $key, $fallback = '' ){
			$all = self::all();

			return isset( $all[ $key ] ) ? $all[ $key ] : $fallback;
		}

		/**
		* The verification key for the configured algorithm - the public key for
		* RS*, the shared secret for HS*.
		* @return (String) The key
		*/
		public static function get_verification_key(){
			$all = self::all();

			return ( 0 === strpos( strtoupper( $all['algorithm'] ), 'HS' ) )
				? $all['shared_secret']
				: $all['public_key'];
		}

		/**
		* The config array SSO_JWT::decode() expects.
		* @return (Array) Verification config
		*/
		public static function get_jwt_config(){
			$all = self::all();

			return array(
				'algorithm' => $all['algorithm'],
				'key'       => self::get_verification_key(),
				'issuer'    => $all['issuer'],
				'audience'  => $all['audience'],
			);
		}

		/**
		* The application role code to WordPress role slug map from the spec.
		* @return (Array) Application code => WP role slug
		*/
		public static function default_role_map(){
			return array(
				//the portal's top role lands on Training Admin - administrator is never assigned, see SSO_Roles::ceiling()
				'ADMIN'      => 'training_admin',
				'DIRECTOR'   => 'director',
				'MANAGER'    => 'manager',
				'SUPERVISOR' => 'supervisor',
				'AGENT'      => 'agent',
			);
		}

		//user meta holding the origin of the application a user signed in from
		const META_APP_ORIGIN = 'company_sso_app_origin';

		/**
		* Every configured application login URL.
		*
		* The setting is one URL per line, so several applications can send users
		* here. A site that stored a single URL before this became multi-line has
		* exactly one line, so nothing needs migrating.
		*
		* @return (Array) Valid http(s) URLs, in the order they were entered
		*/
		public static function get_login_urls(){
			$raw = (string) self::get( 'login_url' );

			if( '' === trim( $raw ) ){
				return array();
			}

			$urls = array();

			foreach( preg_split( '/[\r\n,\s]+/', $raw ) as $line ){
				$url = esc_url_raw( trim( $line ), array( 'http', 'https' ) );

				if( '' !== $url ){
					$urls[ $url ] = $url;
				}
			}

			return array_values( $urls );
		}

		/**
		* The scheme://host[:port] of a URL, in the form a browser sends as Origin.
		*
		* @param (String) $url Any URL
		* @return (String) The origin, or an empty string when it has no host
		*/
		public static function origin_of( $url ){
			$parts = wp_parse_url( trim( (string) $url ) );

			if( empty( $parts['host'] ) ){
				return '';
			}

			$scheme = isset( $parts['scheme'] ) && '' !== $parts['scheme'] ? strtolower( $parts['scheme'] ) : 'https';
			$origin = $scheme . '://' . strtolower( $parts['host'] );

			if( !empty( $parts['port'] ) ){
				$origin .= ':' . (int) $parts['port'];
			}

			return $origin;
		}

		/**
		* The configured login URL that belongs to an origin.
		*
		* Only ever returns a URL from the saved list, so a value taken from a
		* request can select between configured destinations but can never become
		* one - which is what keeps this from being an open redirect.
		*
		* @param (String) $origin An origin, or any URL on it
		* @return (String) The matching login URL, or an empty string
		*/
		public static function login_url_for_origin( $origin ){
			$origin = self::origin_of( $origin );

			if( '' === $origin ){
				return '';
			}

			foreach( self::get_login_urls() as $url ){
				if( self::origin_of( $url ) === $origin ){
					return $url;
				}
			}

			return '';
		}

		/**
		* Work out which configured application the current request came from.
		*
		* Read in order of how deliberate the signal is: an explicit app value
		* (query or body), then the Origin header of a browser call, then the
		* Referer of a browser redirect. The result is only ever an origin that
		* has a login URL configured; anything else is ignored.
		*
		* @param (String) $hint An explicit app value already read by the caller, e.g.
		*                       from a JSON body, which $_REQUEST does not contain
		* @return (String) A configured application origin, or an empty string
		*/
		public static function detect_app_origin( $hint = '' ){
			$candidates = array();

			if( is_string( $hint ) && '' !== trim( $hint ) ){
				$candidates[] = trim( $hint );
			}

			foreach( array( 'app', 'app_origin' ) as $key ){
				if( isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ){
					$candidates[] = trim( wp_unslash( $_REQUEST[ $key ] ) );
				}
			}

			if( !empty( $_SERVER['HTTP_ORIGIN'] ) ){
				$candidates[] = (string) wp_unslash( $_SERVER['HTTP_ORIGIN'] );
			}

			if( !empty( $_SERVER['HTTP_REFERER'] ) ){
				$candidates[] = (string) wp_unslash( $_SERVER['HTTP_REFERER'] );
			}

			foreach( $candidates as $candidate ){
				$url = self::login_url_for_origin( $candidate );

				if( '' !== $url ){
					return self::origin_of( $url );
				}
			}

			return '';
		}

		/**
		* Remember which application a user signed in from, when it can be told.
		*
		* Left untouched when the request carries no recognisable signal, so a
		* server-to-server call does not wipe what an earlier sign-in recorded.
		*
		* @param (Int) $user_id The WordPress user ID
		* @param (String) $hint An explicit app value, if the caller has one
		* @return (String) The origin that was stored, or an empty string
		*/
		public static function remember_app_origin( $user_id, $hint = '' ){
			$user_id = absint( $user_id );
			$origin  = self::detect_app_origin( $hint );

			if( !$user_id || '' === $origin ){
				return '';
			}

			update_user_meta( $user_id, self::META_APP_ORIGIN, $origin );

			return $origin;
		}

		/**
		* Where to send a user whose token has expired or whose sign-in failed.
		*
		* With several applications configured the right destination is the one the
		* user came from, so, in order:
		*
		*  1. the application recorded on the user at sign-in
		*  2. the application the current request came from (a failed sign-in has
		*     no user yet, so this is what picks the destination there)
		*  3. the first configured URL
		*  4. the site home, so a missing setting never produces an empty redirect
		*
		* @param (Int|null) $user_id The user, defaults to the current one
		* @return (String) URL
		*/
		public static function get_login_url( $user_id = null ){
			$urls = self::get_login_urls();

			if( empty( $urls ) ){
				return home_url( '/' );
			}

			$user_id = ( null === $user_id ) ? get_current_user_id() : absint( $user_id );

			if( $user_id ){
				$stored = (string) get_user_meta( $user_id, self::META_APP_ORIGIN, true );
				$url    = ( '' !== $stored ) ? self::login_url_for_origin( $stored ) : '';

				if( '' !== $url ){
					return $url;
				}
			}

			$detected = self::detect_app_origin();
			$url      = ( '' !== $detected ) ? self::login_url_for_origin( $detected ) : '';

			return ( '' !== $url ) ? $url : $urls[0];
		}

		/**
		* Add the settings page under Settings.
		*/
		function add_menu(){
			add_options_page(
				__( 'SSO Settings', 'knowall-child' ),
				__( 'SSO', 'knowall-child' ),
				'manage_options',
				'company-sso',
				array( $this, 'render_page' )
			);
		}

		/**
		* Register the option with its sanitizer.
		*/
		function register_settings(){
			register_setting( self::GROUP, self::OPTION, array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			) );
		}

		/**
		* Sanitize the submitted settings.
		* @param (Mixed) $input Raw input
		* @return (Array) Clean settings
		*/
		function sanitize( $input ){
			$input = is_array( $input ) ? $input : array();
			$clean = array();

			$clean['enabled']        = empty( $input['enabled'] ) ? 0 : 1;
			$clean['enforce_expiry'] = empty( $input['enforce_expiry'] ) ? 0 : 1;

			$gate_mode     = isset( $input['gate'] ) ? sanitize_key( $input['gate'] ) : 'page';
			$clean['gate'] = in_array( $gate_mode, array( 'page', 'redirect', 'off' ), true ) ? $gate_mode : 'page';

			//clamped rather than rejected, so a stray value cannot lock users out
			$clean['session_minutes'] = isset( $input['session_minutes'] ) ? absint( $input['session_minutes'] ) : 60;

			if( $clean['session_minutes'] < self::SESSION_MIN || $clean['session_minutes'] > self::SESSION_MAX ){
				$requested = $clean['session_minutes'];

				$clean['session_minutes'] = min( self::SESSION_MAX, max( self::SESSION_MIN, $clean['session_minutes'] ) );

				add_settings_error(
					self::OPTION,
					'sso_session_clamped',
					sprintf(
						/* translators: 1: requested minutes, 2: applied minutes, 3: minimum, 4: maximum */
						__( 'A session length of %1$d minutes is outside the allowed range, so %2$d was saved instead. It must be between %3$d minutes and %4$d minutes.', 'knowall-child' ),
						$requested,
						$clean['session_minutes'],
						self::SESSION_MIN,
						self::SESSION_MAX
					),
					'warning'
				);
			}
			$clean['logging']        = empty( $input['logging'] ) ? 0 : 1;
			$clean['debug_tokens']   = empty( $input['debug_tokens'] ) ? 0 : 1;

			/**
			* Token logging stores credentials, so leaving it on is a standing
			* risk rather than a one off. Warn every time it is saved on.
			*/
			if( !empty( $clean['debug_tokens'] ) ){
				add_settings_error(
					self::OPTION,
					'sso_debug_tokens_on',
					__( 'Token logging is ON. Raw sign-in tokens are being written to the SSO log, where any administrator can read them and where they will be included in database backups. Switch this off as soon as you have finished debugging.', 'knowall-child' ),
					'warning'
				);
			}

			$algorithm = isset( $input['algorithm'] ) ? strtoupper( sanitize_text_field( $input['algorithm'] ) ) : 'RS256';
			$clean['algorithm'] = in_array( $algorithm, SSO_JWT::SUPPORTED, true ) ? $algorithm : 'RS256';

			/**
			* The key is stored as submitted apart from trimming: a PEM block is
			* multi-line and sanitize_textarea_field would mangle it. It is only
			* ever passed to openssl_pkey_get_public(), never echoed unescaped.
			*/
			$clean['public_key']    = isset( $input['public_key'] ) ? trim( (string) $input['public_key'] ) : '';
			$clean['shared_secret'] = isset( $input['shared_secret'] ) ? trim( (string) $input['shared_secret'] ) : '';

			/**
			* iss and aud are opaque identifiers, not URLs. RFC 7519 calls them
			* StringOrURI, and a provider is free to send a bare name such as
			* "collab-auth-service". esc_url_raw would rewrite anything without a
			* scheme, so it is the wrong tool here - sanitize_text_field preserves
			* both a bare name and a full URL unchanged.
			*/
			$clean['issuer']           = isset( $input['issuer'] ) ? sanitize_text_field( trim( $input['issuer'] ) ) : '';
			$clean['audience']         = isset( $input['audience'] ) ? sanitize_text_field( trim( $input['audience'] ) ) : '';
			//one login URL per line - validated individually, blanks and repeats dropped
			$login_urls = array();

			if( isset( $input['login_url'] ) ){
				foreach( preg_split( '/[\r\n,\s]+/', (string) $input['login_url'] ) as $line ){
					$url = esc_url_raw( trim( $line ), array( 'http', 'https' ) );

					if( '' !== $url ){
						$login_urls[ $url ] = $url;
					}
				}
			}

			$clean['login_url']        = implode( "\n", $login_urls );
			$clean['redirect_to']      = isset( $input['redirect_to'] ) ? esc_url_raw( trim( $input['redirect_to'] ) ) : home_url( '/' );
			$clean['profile_endpoint'] = isset( $input['profile_endpoint'] ) ? esc_url_raw( trim( $input['profile_endpoint'] ) ) : '';
			$clean['require_jti']      = empty( $input['require_jti'] ) ? 0 : 1;
			$clean['email_domain']     = isset( $input['email_domain'] ) ? sanitize_text_field( trim( $input['email_domain'] ) ) : '';

			/**
			* Origins are multi-line, so sanitize_textarea_field rather than
			* sanitize_text_field - the latter collapses newlines and would merge
			* every origin into one unusable line.
			*/
			$clean['allowed_origins']  = isset( $input['allowed_origins'] ) ? sanitize_textarea_field( trim( $input['allowed_origins'] ) ) : '';

			//notice wording - plain text, it is escaped again when rendered
			$clean['blocked_heading'] = isset( $input['blocked_heading'] ) ? sanitize_text_field( trim( $input['blocked_heading'] ) ) : '';
			$clean['blocked_body']    = isset( $input['blocked_body'] ) ? sanitize_textarea_field( trim( $input['blocked_body'] ) ) : '';
			$clean['blocked_button']  = isset( $input['blocked_button'] ) ? sanitize_text_field( trim( $input['blocked_button'] ) ) : '';

			/**
			* A wildcard cannot be used here and saving one would create a false
			* sense that it works: the endpoint sends credentials, and browsers
			* refuse Access-Control-Allow-Origin: * on a credentialed request.
			*/
			if( false !== strpos( $clean['allowed_origins'], '*' ) ){
				$clean['allowed_origins'] = str_replace( '*', '', $clean['allowed_origins'] );

				add_settings_error(
					self::OPTION,
					'sso_origin_wildcard',
					__( 'Wildcards were removed from the allowed origins. This endpoint sends a session cookie, and browsers reject a wildcard origin on a request that carries credentials - each origin has to be listed in full.', 'knowall-child' ),
					'warning'
				);
			}

			/**
			* The profile endpoint must be HTTPS. It carries a bearer token and
			* returns personal data, so allowing plain HTTP would undo the reason
			* for fetching it server side in the first place. Localhost is
			* exempt so the integration can be developed locally.
			*/
			if( '' !== $clean['profile_endpoint'] ){
				$host   = strtolower( (string) wp_parse_url( $clean['profile_endpoint'], PHP_URL_HOST ) );
				$scheme = strtolower( (string) wp_parse_url( $clean['profile_endpoint'], PHP_URL_SCHEME ) );
				$local  = in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || preg_match( '/\.(test|local)$/', $host );

				if( 'https' !== $scheme && !$local ){
					add_settings_error(
						self::OPTION,
						'sso_insecure_endpoint',
						__( 'The profile endpoint must use HTTPS. It carries a bearer token and returns personal data.', 'knowall-child' ),
						'error'
					);

					$clean['profile_endpoint'] = '';
				}
			}

			//default role must be a front end role that exists - never administrator
			$default_role = isset( $input['default_role'] ) ? sanitize_key( $input['default_role'] ) : 'agent';
			$clean['default_role'] = SSO_Roles::is_assignable( $default_role ) ? $default_role : 'agent';

			if( !SSO_Roles::is_assignable( $clean['default_role'] ) ){
				$clean['default_role'] = 'subscriber';
			}

			/**
			* Role map. Application codes are uppercased for a stable lookup, and
			* each target must be a role that actually exists - otherwise a typo
			* would silently leave users with no role at all.
			*/
			$map = array();

			if( isset( $input['role_map'] ) && is_array( $input['role_map'] ) ){
				foreach( $input['role_map'] as $code => $role ){
					$code = strtoupper( sanitize_text_field( $code ) );
					$role = sanitize_key( $role );

					if( '' === $code || '' === $role ){
						continue;
					}

					if( !get_role( $role ) ){
						continue;
					}

					/**
					* Administrator, or any role able to manage the site, cannot be
					* mapped to. The code is kept but lands on the front end ceiling,
					* and the person saving is told, rather than the value being
					* silently dropped.
					*/
					if( !SSO_Roles::is_assignable( $role ) ){
						add_settings_error(
							self::OPTION,
							'sso_role_ceiling_' . sanitize_key( $code ),
							sprintf(
								/* translators: 1: application role code, 2: WordPress role name */
								__( '%1$s cannot be mapped to a role that can open the WordPress dashboard. It was set to %2$s instead.', 'knowall-child' ),
								$code,
								translate_user_role( wp_roles()->get_names()[ SSO_Roles::ceiling() ] )
							),
							'warning'
						);

						$role = SSO_Roles::ceiling();
					}

					$map[ $code ] = $role;
				}
			}

			$clean['role_map'] = !empty( $map ) ? $map : self::default_role_map();

			/**
			* An empty issuer or audience means SSO_JWT skips that check. That is
			* intentional - it allows a provider that omits the claim - but it is
			* also a real weakening: with no audience check, a token minted for a
			* different service and signed with the same secret would be accepted
			* here. Warn rather than block, since only the operator knows what the
			* provider actually sends.
			*/
			if( !empty( $clean['enabled'] ) ){
				foreach( array(
					'issuer'   => __( 'issuer', 'knowall-child' ),
					'audience' => __( 'audience', 'knowall-child' ),
				) as $field => $label ){
					if( '' === trim( (string) $clean[ $field ] ) ){
						add_settings_error(
							self::OPTION,
							'sso_no_' . $field,
							sprintf(
								/* translators: %s: the claim name, issuer or audience */
								__( 'SSO is enabled but no expected %s is set, so that claim is not checked. Set it to the value the application sends.', 'knowall-child' ),
								$label
							),
							'warning'
						);
					}
				}
			}

			/**
			* An algorithm with no matching key cannot verify anything, so every
			* login would fail with sso_bad_signature and no indication why. Caught
			* here, where the cause is still obvious.
			*/
			if( !empty( $clean['enabled'] ) ){
				$is_hs = ( 0 === strpos( $clean['algorithm'], 'HS' ) );

				if( $is_hs && '' === trim( (string) $clean['shared_secret'] ) ){
					add_settings_error(
						self::OPTION,
						'sso_no_secret',
						sprintf(
							/* translators: %s: the selected algorithm, e.g. HS256 */
							__( '%s verifies tokens with the shared secret, but no secret is set. Every login will be rejected until one is entered.', 'knowall-child' ),
							esc_html( $clean['algorithm'] )
						),
						'error'
					);
				}

				if( !$is_hs && '' === trim( (string) $clean['public_key'] ) ){
					add_settings_error(
						self::OPTION,
						'sso_no_public_key',
						sprintf(
							/* translators: %s: the selected algorithm, e.g. RS256 */
							__( '%s verifies tokens with a public key, but no key is set. Every login will be rejected until one is entered.', 'knowall-child' ),
							esc_html( $clean['algorithm'] )
						),
						'error'
					);
				}
			}

			//a public key that openssl cannot read is a configuration error worth surfacing
			if( 0 === strpos( $clean['algorithm'], 'RS' ) && '' !== $clean['public_key'] ){
				if( false === openssl_pkey_get_public( $clean['public_key'] ) ){
					add_settings_error(
						self::OPTION,
						'sso_bad_key',
						__( 'The public key could not be parsed. Paste the full PEM block, including the BEGIN and END lines.', 'knowall-child' ),
						'error'
					);
				}
			}

			/**
			* A pinned setting keeps whatever is already in the database, rather
			* than taking the submitted value.
			*
			* The form renders these fields disabled, so the browser submits nothing
			* for them. Unsetting the key is not enough - this option is replaced
			* wholesale, so an absent key is a deletion. The previously saved value
			* is carried forward instead, so removing the constant later reveals the
			* old value rather than an empty field.
			*/
			$previous = get_option( self::OPTION, array() );
			$previous = is_array( $previous ) ? $previous : array();

			foreach( array_keys( self::CONSTANTS ) as $key ){
				if( self::is_pinned( $key ) ){
					$clean[ $key ] = isset( $previous[ $key ] ) ? $previous[ $key ] : '';
				}
			}

			return $clean;
		}

		/**
		* Render the settings page.
		*/
		function render_page(){
			if( !current_user_can( 'manage_options' ) ){
				return;
			}

			$s     = self::all();

			//only front end roles are offered: administrator can never be mapped to
			$roles = array();

			foreach( wp_roles()->get_names() as $role_slug => $role_name ){
				if( SSO_Roles::is_assignable( $role_slug ) ){
					$roles[ $role_slug ] = $role_name;
				}
			}
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'SSO Settings', 'knowall-child' ); ?></h1>

				<p class="description">
					<?php esc_html_e( 'The main application signs the user in by sending a token to one of these:', 'knowall-child' ); ?>
				</p>
				<p class="description">
					<code>POST <?php echo esc_html( rest_url( 'company/v1/sso/login' ) ); ?></code><br />
					<?php esc_html_e( 'with a JSON body of {"token":"JWT"} - preferred, since the token stays out of the URL', 'knowall-child' ); ?>
				</p>
				<p class="description">
					<code>GET <?php echo esc_html( home_url( '/sso?token=JWT' ) ); ?></code><br />
					<?php esc_html_e( 'simpler, but the token is recorded in browser history and server logs', 'knowall-child' ); ?>
				</p>
				<p class="description">
					<strong><?php esc_html_e( 'Either way the request must come from the user\'s browser.', 'knowall-child' ); ?></strong>
					<?php esc_html_e( 'A server-to-server call cannot sign anyone in - the session cookie would be set on the calling server instead of in the user\'s browser.', 'knowall-child' ); ?>
				</p>

				<form method="post" action="options.php">
					<?php settings_fields( self::GROUP ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Enable SSO', 'knowall-child' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="1" <?php checked( $s['enabled'], 1 ); ?> />
									<?php esc_html_e( 'Accept single sign-on logins', 'knowall-child' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'While disabled, the SSO endpoints reject every request.', 'knowall-child' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-algorithm"><?php esc_html_e( 'Signing algorithm', 'knowall-child' ); ?></label></th>
							<td>
								<select id="sso-algorithm" name="<?php echo esc_attr( self::OPTION ); ?>[algorithm]">
									<?php foreach( SSO_JWT::SUPPORTED as $algorithm ): ?>
										<option value="<?php echo esc_attr( $algorithm ); ?>" <?php selected( $s['algorithm'], $algorithm ); ?>><?php echo esc_html( $algorithm ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'RS256 is recommended: this site then holds only the public key and cannot mint tokens.', 'knowall-child' ); ?></p>
							</td>
						</tr>

						<?php
						/**
						* The two key fields are mutually exclusive: HS* verifies with
						* the shared secret, RS* with the public key. Only the relevant
						* one is shown.
						*
						* Hidden server side on load and toggled by the dropdown below,
						* so the right field appears immediately rather than after a
						* save. Both rows stay in the DOM and keep their name
						* attributes - a hidden row still submits, so switching
						* algorithm does not silently blank the other key.
						*/
						$sso_is_hs = ( 0 === strpos( strtoupper( (string) $s['algorithm'] ), 'HS' ) );
						?>

						<tr class="sso-key-row" data-sso-key="RS"<?php echo $sso_is_hs ? ' style="display:none"' : ''; ?>>
							<th scope="row"><label for="sso-public-key"><?php esc_html_e( 'Public key', 'knowall-child' ); ?></label></th>
							<td>
								<textarea id="sso-public-key" name="<?php echo esc_attr( self::OPTION ); ?>[public_key]" rows="8" class="large-text code" placeholder="-----BEGIN PUBLIC KEY-----" <?php disabled( self::is_pinned( 'public_key' ) ); ?>><?php echo esc_textarea( $s['public_key'] ); ?></textarea>
								<p class="description">
									<?php esc_html_e( 'Paste the full PEM block from the main application, including the BEGIN and END lines. This site then holds only the public half and cannot mint tokens.', 'knowall-child' ); ?>
									<?php echo self::pinned_note( 'public_key' ); ?>
								</p>
							</td>
						</tr>

						<tr class="sso-key-row" data-sso-key="HS"<?php echo $sso_is_hs ? '' : ' style="display:none"'; ?>>
							<th scope="row"><label for="sso-secret"><?php esc_html_e( 'Shared secret', 'knowall-child' ); ?></label></th>
							<td>
								<input type="password" id="sso-secret" name="<?php echo esc_attr( self::OPTION ); ?>[shared_secret]" value="<?php echo esc_attr( $s['shared_secret'] ); ?>" class="regular-text" autocomplete="new-password" <?php disabled( self::is_pinned( 'shared_secret' ) ); ?> />
								<p class="description">
									<?php esc_html_e( 'The application holds the same value and signs tokens with it. Anyone holding this value can mint a valid token for any user, so treat it as a credential.', 'knowall-child' ); ?>
									<?php echo self::pinned_note( 'shared_secret' ); ?>
								</p>
								<?php if( !self::is_pinned( 'shared_secret' ) && '' !== $s['shared_secret'] ): ?>
									<p class="description">
										<strong><?php esc_html_e( 'Recommended:', 'knowall-child' ); ?></strong>
										<?php
										printf(
											/* translators: %s: PHP constant name */
											esc_html__( 'move this credential out of the database by defining %s in wp-config.php.', 'knowall-child' ),
											'<code>COMPANY_SSO_SHARED_SECRET</code>'
										);
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-issuer"><?php esc_html_e( 'Expected issuer', 'knowall-child' ); ?></label></th>
							<td>
								<input type="text" id="sso-issuer" name="<?php echo esc_attr( self::OPTION ); ?>[issuer]" value="<?php echo esc_attr( $s['issuer'] ); ?>" class="regular-text" placeholder="collab-auth-service" <?php disabled( self::is_pinned( 'issuer' ) ); ?> />
								<p class="description">
									<?php esc_html_e( 'Must match the iss claim exactly. May be a bare name or a URL, whichever the application sends. Leave blank to skip the check (not recommended).', 'knowall-child' ); ?>
									<?php echo self::pinned_note( 'issuer' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-audience"><?php esc_html_e( 'Expected audience', 'knowall-child' ); ?></label></th>
							<td>
								<input type="text" id="sso-audience" name="<?php echo esc_attr( self::OPTION ); ?>[audience]" value="<?php echo esc_attr( $s['audience'] ); ?>" class="regular-text" placeholder="training-app" <?php disabled( self::is_pinned( 'audience' ) ); ?> />
								<p class="description">
									<?php esc_html_e( 'Must match the aud claim. A fixed identifier agreed with the application - not the site URL, so it does not change when the site moves to staging or live. This stops a token minted for another service being replayed here.', 'knowall-child' ); ?>
									<?php echo self::pinned_note( 'audience' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-profile-endpoint"><?php esc_html_e( 'Profile endpoint', 'knowall-child' ); ?></label></th>
							<td>
								<input type="text" id="sso-profile-endpoint" name="<?php echo esc_attr( self::OPTION ); ?>[profile_endpoint]" value="<?php echo esc_attr( $s['profile_endpoint'] ); ?>" class="regular-text" placeholder="https://app.company.com/api/v1/users/me" />
								<p class="description">
									<?php esc_html_e( 'Called server to server with the token as a bearer credential, to fetch the username, email and role. This keeps personal data out of the redirect URL.', 'knowall-child' ); ?>
									<br />
									<?php esc_html_e( 'Not needed if the token itself contains a user object. Must be HTTPS.', 'knowall-child' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-email-domain"><?php esc_html_e( 'Fallback email domain', 'knowall-child' ); ?></label></th>
							<td>
								<input type="text" id="sso-email-domain" name="<?php echo esc_attr( self::OPTION ); ?>[email_domain]" value="<?php echo esc_attr( $s['email_domain'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( self::get_email_domain() ); ?>" />
								<p class="description">
									<?php
									printf(
										/* translators: %s: an example email address */
										esc_html__( 'Used when the application sends a user with no email address. The address becomes %s so the account can be created.', 'knowall-child' ),
										'<code>username@' . esc_html( self::get_email_domain() ) . '</code>'
									);
									?>
								</p>
								<p class="description">
									<?php esc_html_e( 'Leave empty to use this site\'s own domain. These addresses are not expected to receive mail - sign-in happens in the application, so nothing here emails the user to let them in.', 'knowall-child' ); ?>
								</p>
							</td>
						</tr>

						<?php
						/**
						* Wording for the notice an expired user sees. Kept as settings
						* rather than hard coded so it can be changed without a
						* deployment - the people who need to reword it are not the
						* people editing the theme.
						*/
						$sso_blocked = class_exists( 'SSO_Blocked' ) ? SSO_Blocked::get_content() : array( 'heading' => '', 'body' => '', 'button' => '' );
						?>
						<tr>
							<th scope="row"><label for="sso-blocked-heading"><?php esc_html_e( 'Expired session notice', 'knowall-child' ); ?></label></th>
							<td>
								<input type="text" id="sso-blocked-heading" name="<?php echo esc_attr( self::OPTION ); ?>[blocked_heading]" value="<?php echo esc_attr( $s['blocked_heading'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $sso_blocked['heading'] ); ?>" />
								<p class="description"><?php esc_html_e( 'Heading. Leave empty to use the default shown.', 'knowall-child' ); ?></p>

								<p style="margin-top:12px;">
									<textarea name="<?php echo esc_attr( self::OPTION ); ?>[blocked_body]" rows="3" class="large-text" placeholder="<?php echo esc_attr( $sso_blocked['body'] ); ?>"><?php echo esc_textarea( $s['blocked_body'] ); ?></textarea>
								</p>
								<p class="description"><?php esc_html_e( 'Message body.', 'knowall-child' ); ?></p>

								<p style="margin-top:12px;">
									<input type="text" name="<?php echo esc_attr( self::OPTION ); ?>[blocked_button]" value="<?php echo esc_attr( $s['blocked_button'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( $sso_blocked['button'] ); ?>" />
								</p>
								<p class="description">
									<?php esc_html_e( 'Button label. The button is only shown when an application login URL is set above - without one it would link back to this same notice.', 'knowall-child' ); ?>
									<?php if( '' === trim( (string) $s['login_url'] ) ): ?>
										<br /><strong><?php esc_html_e( 'No login URL is set, so the button is currently hidden.', 'knowall-child' ); ?></strong>
									<?php endif; ?>
								</p>
								<p class="description">
									<?php esc_html_e( 'Shown to a signed-in SSO user whose token has expired, on every page of the site, with no header, footer or navigation. Administrators and users who signed in through wp-login are never shown it.', 'knowall-child' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-allowed-origins"><?php esc_html_e( 'Allowed browser origins', 'knowall-child' ); ?></label></th>
							<td>
								<textarea id="sso-allowed-origins" name="<?php echo esc_attr( self::OPTION ); ?>[allowed_origins]" rows="3" class="large-text code" placeholder="https://app.company.com&#10;http://localhost:3000"><?php echo esc_textarea( $s['allowed_origins'] ); ?></textarea>
								<p class="description">
									<?php esc_html_e( 'One origin per line. Only needed when the application calls the SSO endpoint from a browser rather than from its own server - a single page app, for example. Leave empty otherwise.', 'knowall-child' ); ?>
								</p>
								<p class="description">
									<?php esc_html_e( 'Include the scheme and the port: http://localhost:3000 is a different origin from http://localhost. Wildcards are not accepted, because this endpoint returns a session cookie and browsers reject a wildcard on a credentialed request.', 'knowall-child' ); ?>
								</p>
								<?php $sso_origins = self::get_allowed_origins(); ?>
								<?php if( !empty( $sso_origins ) ): ?>
									<p class="description">
										<strong><?php esc_html_e( 'Currently allowed:', 'knowall-child' ); ?></strong>
										<?php
										//each origin escaped individually, then joined with markup
										echo implode( ', ', array_map( function( $origin ){
											return '<code>' . esc_html( $origin ) . '</code>';
										}, $sso_origins ) );
										?>
									</p>
								<?php endif; ?>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php esc_html_e( 'Replay protection', 'knowall-child' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[require_jti]" value="1" <?php checked( $s['require_jti'], 1 ); ?> />
									<?php esc_html_e( 'Require a jti claim and accept each token only once', 'knowall-child' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'A signed token stays valid until it expires, so one found in a log or browser history could otherwise be replayed. With this on, a token is spent the moment it is used.', 'knowall-child' ); ?>
									<?php if( class_exists( 'SSO_Nonce_Store' ) ): ?>
										<br />
										<?php
										printf(
											/* translators: %d: number of recorded tokens */
											esc_html__( 'Currently tracking %d recent tokens.', 'knowall-child' ),
											(int) SSO_Nonce_Store::count()
										);
										?>
									<?php endif; ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-login-url"><?php esc_html_e( 'Application login URL', 'knowall-child' ); ?></label></th>
							<td>
								<textarea id="sso-login-url" name="<?php echo esc_attr( self::OPTION ); ?>[login_url]" rows="3" class="large-text code" placeholder="https://app.company.com/login&#10;https://other-app.company.com/login"><?php echo esc_textarea( $s['login_url'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Where expired or rejected users are sent. One URL per line, for each application that sends users here.', 'knowall-child' ); ?></p>
								<p class="description"><?php esc_html_e( 'A user is sent back to the application they signed in from, recognised by the Origin or Referer of the sign-in request or an optional app parameter (for example ?app=https://other-app.company.com). The first URL is used when the application cannot be told.', 'knowall-child' ); ?></p>
								<?php $sso_login_urls = self::get_login_urls(); ?>
								<?php if( count( $sso_login_urls ) > 1 ): ?>
									<p class="description">
										<strong><?php esc_html_e( 'Default (first):', 'knowall-child' ); ?></strong>
										<code><?php echo esc_html( $sso_login_urls[0] ); ?></code>
									</p>
								<?php endif; ?>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-gate"><?php esc_html_e( 'Direct access', 'knowall-child' ); ?></label></th>
							<td>
								<select id="sso-gate" name="<?php echo esc_attr( self::OPTION ); ?>[gate]">
									<option value="page" <?php selected( $s['gate'], 'page' ); ?>><?php esc_html_e( 'Show a private screen with a button to the portal', 'knowall-child' ); ?></option>
									<option value="redirect" <?php selected( $s['gate'], 'redirect' ); ?>><?php esc_html_e( 'Redirect to the application login URL', 'knowall-child' ); ?></option>
									<option value="off" <?php selected( $s['gate'], 'off' ); ?>><?php esc_html_e( 'Off - the site is open to anyone with the address', 'knowall-child' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'What someone sees when they open the site, or paste a page address, without being signed in. Nothing changes for signed-in users, and WordPress administrators still sign in at wp-login.php.', 'knowall-child' ); ?></p>
								<p class="description"><?php esc_html_e( 'The screen shows no site content or layout - only the button. The REST API is closed to signed-out visitors too, apart from the SSO routes.', 'knowall-child' ); ?></p>
								<?php if( '' === trim( (string) $s['login_url'] ) || empty( $s['enabled'] ) ): ?>
									<p class="description"><strong><?php esc_html_e( 'Not active yet:', 'knowall-child' ); ?></strong> <?php esc_html_e( 'this needs SSO enabled and an Application login URL set. Until then the site is left open rather than locking everyone out.', 'knowall-child' ); ?></p>
								<?php endif; ?>
							</td>
						</tr>

						<tr>
							<th scope="row"><label for="sso-redirect"><?php esc_html_e( 'Redirect after login', 'knowall-child' ); ?></label></th>
							<td>
								<input type="text" id="sso-redirect" name="<?php echo esc_attr( self::OPTION ); ?>[redirect_to]" value="<?php echo esc_attr( $s['redirect_to'] ); ?>" class="regular-text" />
								<p class="description"><?php esc_html_e( 'The page a user lands on after a successful SSO login.', 'knowall-child' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php esc_html_e( 'Session', 'knowall-child' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enforce_expiry]" value="1" <?php checked( $s['enforce_expiry'], 1 ); ?> />
									<?php esc_html_e( 'End the session when it expires', 'knowall-child' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Checked on every page load. Users who signed in through wp-login are never affected.', 'knowall-child' ); ?></p>

								<p style="margin-top:14px;">
									<label>
										<?php esc_html_e( 'Session length', 'knowall-child' ); ?>
										<input type="number" name="<?php echo esc_attr( self::OPTION ); ?>[session_minutes]" value="<?php echo esc_attr( $s['session_minutes'] ); ?>" min="<?php echo esc_attr( self::SESSION_MIN ); ?>" max="<?php echo esc_attr( self::SESSION_MAX ); ?>" step="5" class="small-text" />
										<?php esc_html_e( 'minutes', 'knowall-child' ); ?>
									</label>
								</p>
								<p class="description">
									<?php
									printf(
										/* translators: 1: session length in minutes, 2: the same as hours */
										esc_html__( 'How long a user may browse after signing in. Currently %1$d minutes (%2$s).', 'knowall-child' ),
										self::get_session_minutes(),
										esc_html( number_format_i18n( self::get_session_minutes() / 60, 2 ) . 'h' )
									);
									?>
								</p>
								<p class="description">
									<?php esc_html_e( 'This is measured from the moment of sign-in and is not extended by activity, so a user is signed out once the time is up whether they are reading or idle.', 'knowall-child' ); ?>
								</p>
								<p class="description">
									<strong><?php esc_html_e( 'Independent of the token.', 'knowall-child' ); ?></strong>
									<?php esc_html_e( 'The application\'s token only has to survive the redirect to this site - a short expiry there is good practice. How long the session then lasts is set here.', 'knowall-child' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php esc_html_e( 'Logging', 'knowall-child' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[logging]" value="1" <?php checked( $s['logging'], 1 ); ?> />
									<?php esc_html_e( 'Record SSO logins and failures', 'knowall-child' ); ?>
								</label>

								<br /><br />

								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[debug_tokens]" value="1" <?php checked( $s['debug_tokens'], 1 ); ?> />
									<?php esc_html_e( 'Debug mode: also record arrivals and the raw token', 'knowall-child' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'Adds an "arrived" row for every request that reaches the SSO endpoint, before any validation, so you can tell a user who never arrived from one whose token was rejected. The full token is written to the log.', 'knowall-child' ); ?>
								</p>
								<p class="description">
									<strong><?php esc_html_e( 'A token is a credential.', 'knowall-child' ); ?></strong>
									<?php esc_html_e( 'While this is on, anyone who can read the log or a database backup can read sign-in tokens. Turn it on to diagnose a problem, then turn it off. Logged tokens older than an hour are removed automatically.', 'knowall-child' ); ?>
								</p>
								<?php if( !empty( $s['debug_tokens'] ) ): ?>
									<p class="description" style="color:#b32d2e">
										<strong><?php esc_html_e( 'Token logging is currently ON.', 'knowall-child' ); ?></strong>
									</p>
								<?php endif; ?>
								<?php if( class_exists( 'SSO_Log' ) ): ?>
									<p class="description">
										<a href="<?php echo esc_url( admin_url( 'options-general.php?page=company-sso&tab=log' ) ); ?>"><?php esc_html_e( 'View the SSO log', 'knowall-child' ); ?></a>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					</table>

					<h2><?php esc_html_e( 'Role mapping', 'knowall-child' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Maps the role code in the token to a WordPress role.', 'knowall-child' ); ?></p>
					<p class="description"><?php esc_html_e( 'Users from the training portal only ever receive a front end role. Administrator is not offered and can never be assigned - the portal\'s highest role, ADMIN, is set to Training Admin (shown as Admin on the site). The WordPress dashboard is for accounts created in WordPress.', 'knowall-child' ); ?></p>

					<table class="form-table" role="presentation">
						<?php foreach( self::default_role_map() as $code => $default ): ?>
							<?php
							$current = isset( $s['role_map'][ $code ] ) ? $s['role_map'][ $code ] : $default;

							//a value saved before the ceiling existed (administrator) is shown as what it now resolves to
							if( !SSO_Roles::is_assignable( $current ) ){
								$current = SSO_Roles::ceiling();
							}
							?>
							<tr>
								<th scope="row"><label for="sso-role-<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $code ); ?></label></th>
								<td>
									<select id="sso-role-<?php echo esc_attr( $code ); ?>" name="<?php echo esc_attr( self::OPTION ); ?>[role_map][<?php echo esc_attr( $code ); ?>]">
										<?php foreach( $roles as $slug => $name ): ?>
											<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $current, $slug ); ?>><?php echo esc_html( $name ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>

						<tr>
							<th scope="row"><label for="sso-default-role"><?php esc_html_e( 'Unmapped roles', 'knowall-child' ); ?></label></th>
							<td>
								<select id="sso-default-role" name="<?php echo esc_attr( self::OPTION ); ?>[default_role]">
									<?php foreach( $roles as $slug => $name ): ?>
										<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $s['default_role'], $slug ); ?>><?php echo esc_html( $name ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Used when the token carries a role code that is not in the map.', 'knowall-child' ); ?></p>
							</td>
						</tr>
					</table>

					<?php submit_button(); ?>
				</form>

				<script>
				/**
				* Show only the key field the selected algorithm actually uses.
				*
				* The rows are already correct when the page loads - this only keeps
				* them correct while the dropdown is being changed, so the right
				* field appears without needing a save first.
				*/
				( function() {
					var select = document.getElementById( 'sso-algorithm' );
					var rows   = document.querySelectorAll( '.sso-key-row' );

					if ( ! select || ! rows.length ) {
						return;
					}

					function sync() {
						var family = select.value.slice( 0, 2 ).toUpperCase();

						Array.prototype.forEach.call( rows, function( row ) {
							row.style.display = ( row.getAttribute( 'data-sso-key' ) === family ) ? '' : 'none';
						} );
					}

					select.addEventListener( 'change', sync );
					sync();
				} )();
				</script>

				<?php if( class_exists( 'SSO_Log' ) && isset( $_GET['tab'] ) && 'log' === $_GET['tab'] ): ?>
					<?php SSO_Log::render_table(); ?>
				<?php endif; ?>
			</div>
			<?php
		}

	}
}
