<?php

/**
* Recognise HTTPS that was terminated by a proxy or load balancer.
*
* Most managed hosting - staging environments especially - terminates TLS at a
* proxy and forwards a plain HTTP request to PHP. is_ssl() then reports false
* even though the visitor is on HTTPS, which breaks anything that decides
* cookie or redirect behaviour from it: WordPress sets a non-secure auth cookie
* on an HTTPS site, the browser and WordPress disagree about it, and the user is
* treated as logged out.
*
* Only trusted when the site itself is configured as HTTPS, so a spoofed header
* cannot flip an HTTP site into believing it is secure.
*
* Runs at the top of functions.php because is_ssl() is consulted early, before
* any hook this file could register.
*/
if( !is_ssl() && 0 === strpos( strtolower( (string) get_option( 'home' ) ), 'https://' ) ){
	$sso_forwarded_proto = '';

	if( !empty( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ){
		//may be a comma separated list when several proxies are chained
		$sso_forwarded_proto = strtolower( trim( explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] )[0] ) );
	} elseif( !empty( $_SERVER['HTTP_X_FORWARDED_SSL'] ) ) {
		$sso_forwarded_proto = ( 'on' === strtolower( (string) $_SERVER['HTTP_X_FORWARDED_SSL'] ) ) ? 'https' : '';
	} elseif( !empty( $_SERVER['HTTP_CF_VISITOR'] ) ) {
		//Cloudflare sends a small JSON object
		$sso_cf = json_decode( (string) $_SERVER['HTTP_CF_VISITOR'], true );
		$sso_forwarded_proto = ( is_array( $sso_cf ) && isset( $sso_cf['scheme'] ) ) ? strtolower( (string) $sso_cf['scheme'] ) : '';
	}

	if( 'https' === $sso_forwarded_proto ){
		$_SERVER['HTTPS'] = 'on';
	}

	unset( $sso_forwarded_proto );
}

/* Load theme stylesheets */
function ht_theme_style() {
	// Load parent style
	wp_enqueue_style( 'ht-theme-style', get_template_directory_uri() . '/css/style.css' );
	// Load child style
	wp_enqueue_style( 'ht-childtheme-style', get_stylesheet_uri(), array('ht-theme-style') );
}
add_action( 'wp_enqueue_scripts', 'ht_theme_style' );


/* Insert custom functions here */

/**
* Releases custom post type, its category and tag taxonomies, the category
* meta fields and the category access enforcement.
*/
require_once get_stylesheet_directory() . '/inc/releases/class-release-category-meta.php';
require_once get_stylesheet_directory() . '/inc/releases/class-releases-cpt.php';
require_once get_stylesheet_directory() . '/inc/releases/class-workflow-taxonomy.php';
require_once get_stylesheet_directory() . '/inc/releases/class-release-access.php';
require_once get_stylesheet_directory() . '/inc/releases/class-release-blocks.php';
require_once get_stylesheet_directory() . '/inc/releases/class-release-breadcrumb-context.php';

if( class_exists( 'Releases_CPT' ) ){
	new Releases_CPT();
}

if( class_exists( 'Release_Blocks' ) ){
	new Release_Blocks();
}

if( class_exists( 'Workflow_Taxonomy' ) ){
	new Workflow_Taxonomy();
}

/**
* The same custom fields - custom link, icon, colour, access level - are attached to
* both section taxonomies. One class, one instance per taxonomy, so the form and its
* sanitising exist in a single place.
*/
if( class_exists( 'Release_Category_Meta' ) ){
	new Release_Category_Meta( 'release_category' );
	new Release_Category_Meta( 'workflow_category' );
}

if( class_exists( 'Release_Access' ) ){
	new Release_Access();
}

/**
* Role checkboxes (Agent / Supervisor / Manager / Director / Admin) on Article
* Categories and Workflow Categories, and the front end rule that hides a category
* from any role left unticked. Roles are read lazily from the SSO classes loaded below.
*/
require_once get_stylesheet_directory() . '/inc/class-category-role-access.php';

if( class_exists( 'Category_Role_Access' ) ){
	new Category_Role_Access();
}

if( class_exists( 'Release_Breadcrumb_Context' ) ){
	new Release_Breadcrumb_Context();
}


/**
* Single sign-on with the main application.
*
* The application authenticates; this site only consumes a signed token,
* provisions the user and opens a session. Users never sign in here directly.
*
* Load order matters: SSO_JWT and SSO_Settings are dependencies of everything
* below them, and SSO_Settings::sanitize() references SSO_JWT::SUPPORTED.
*/
require_once get_stylesheet_directory() . '/inc/sso/class-sso-jwt.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-settings.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-nonce-store.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-handoff.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-log.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-profile-client.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-roles.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-users.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-endpoint.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-session.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-blocked.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-admin-block.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-gate.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-content-access.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-view-as.php';
require_once get_stylesheet_directory() . '/inc/sso/class-sso-view-as-ui.php';

if( class_exists( 'SSO_Settings' ) ){
	new SSO_Settings();
}

if( class_exists( 'SSO_Nonce_Store' ) ){
	new SSO_Nonce_Store();
}

if( class_exists( 'SSO_Handoff' ) ){
	new SSO_Handoff();
}

if( class_exists( 'SSO_Log' ) ){
	new SSO_Log();
}

if( class_exists( 'SSO_Endpoint' ) ){
	new SSO_Endpoint();
}

if( class_exists( 'SSO_Session' ) ){
	new SSO_Session();
}

if( class_exists( 'SSO_Blocked' ) ){
	new SSO_Blocked();
}

if( class_exists( 'SSO_Admin_Block' ) ){
	new SSO_Admin_Block();
}

//closes the site to anyone who has not come through the portal
if( class_exists( 'SSO_Gate' ) ){
	new SSO_Gate();
}

if( class_exists( 'SSO_Content_Access' ) ){
	new SSO_Content_Access();
}

if( class_exists( 'SSO_View_As' ) ){
	new SSO_View_As();
}

if( class_exists( 'SSO_View_As_UI' ) ){
	new SSO_View_As_UI();
}

/**
* The /sso rewrite is registered on init, so the rules need flushing once after
* the module is first loaded.
*
* The stamp includes the site host and a rule version, not just a boolean. A
* database copied between environments - local to staging, staging to live -
* would otherwise arrive with the flag already set, so the new environment would
* never flush and /sso would 404 there while working perfectly on the machine the
* database came from. Keying on the host makes each environment flush once for
* itself.
*/
add_action( 'init', function(){
	//bump the version suffix when the rewrite rules themselves change
	$stamp = 'v3:' . strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

	if( get_option( 'company_sso_rewrite_flushed' ) === $stamp ){
		return;
	}

	flush_rewrite_rules();
	update_option( 'company_sso_rewrite_flushed', $stamp );
}, 99 );

add_filter('show_admin_bar', '__return_false');