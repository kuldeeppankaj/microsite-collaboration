<?php
/**
* Render callback for the Release Category Card block - thin entry point.
*
* All logic lives in Release_Card_Renderer: attribute normalization in the
* constructor, data resolution in get_card_data(), markup assembly in
* render()/render_card()/render_release_list().
*
* @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-metadata/#render
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __FILE__ ) . '/includes/class-release-card-helpers.php';
require_once dirname( __FILE__ ) . '/includes/class-release-card-renderer.php';

$release_card_renderer = new Release_Card_Renderer( is_array( $attributes ) ? $attributes : array() );
echo $release_card_renderer->render();

/**
* Clear the taxonomy the renderer set.
*
* It is held statically for the duration of one render, so leaving it in place
* would let a Releases block earlier on the page decide what a Common Workflows
* block further down lists.
*/
Release_Card_Helpers::set_taxonomy( '' );
