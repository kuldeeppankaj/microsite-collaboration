<?php
/**
 * Plugin Name: HeroThemes Store Proxy
 * Plugin URI: https://herothemes.com
 * Description: This plugin provides a proxy route for the HeroThemes.com store to allow for updates to be made on sites that do not have direct access to the HeroThemes.com store.
 * Version: 1.0.0
 * Author: HeroThemes
 * Author URI: https://herothemes.com
 * License: GPL2
 */

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

if ( ! defined( 'HEROTHEMES_STORE_PROXY_URL' ) ) {
	define( 'HEROTHEMES_STORE_PROXY_URL', 'https://us-central1-store-proxy-march-2024.cloudfunctions.net/function-1?nocache=true' );
}

class HeroThemes_Store_Proxy {
    public function __construct() {
        /**
         * Use a proxy for the theme and plugin updater
         */
        //add filter for theme updater
        add_filter( 'knowall_theme_updater_config', array( $this, 'herothemes_theme_updater_store_proxy' ) );
        //add filter for plugin updater
        add_filter( 'ht_kb_updater_store_url', array( $this, 'herothemes_plugin_store_url_proxy' ) );
    }


    function herothemes_theme_updater_store_proxy($config) {
        //set the proxy for theme updater
        $config['remote_api_url'] = HEROTHEMES_STORE_PROXY_URL;
        return $config;
    }

    function herothemes_plugin_store_url_proxy($url) {
        //set the proxy for plugin updater
        return HEROTHEMES_STORE_PROXY_URL;
    }
}

if( class_exists('HeroThemes_Store_Proxy') ) {
    new HeroThemes_Store_Proxy();
}
