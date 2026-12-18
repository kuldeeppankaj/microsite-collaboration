<?php
/**
* Render callback for the Release Breadcrumbs block.
*
* Trail construction lives in Release_Breadcrumbs_Trail; this file normalizes
* attributes, resolves the optional link colours, and emits the markup with
* schema.org BreadcrumbList microdata.
*
* @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-metadata/#render
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __FILE__ ) . '/includes/class-release-breadcrumbs-trail.php';
require_once dirname( dirname( __FILE__ ) ) . '/release-card/includes/class-release-card-helpers.php';

$release_bc_attributes = is_array( $attributes ) ? $attributes : array();

//normalize the attributes the trail builder consumes
$release_bc_options = array(
	'show_home_link'    => isset( $release_bc_attributes['showHomeLink'] ) ? (bool) $release_bc_attributes['showHomeLink'] : true,
	'home_text'         => isset( $release_bc_attributes['homeText'] ) ? $release_bc_attributes['homeText'] : '',
	'show_archive_link' => isset( $release_bc_attributes['showArchiveLink'] ) ? (bool) $release_bc_attributes['showArchiveLink'] : true,
	'archive_text'      => isset( $release_bc_attributes['archiveText'] ) ? $release_bc_attributes['archiveText'] : '',
	'archive_page_id'   => isset( $release_bc_attributes['archivePageId'] ) ? absint( $release_bc_attributes['archivePageId'] ) : 0,
	'show_current_item' => isset( $release_bc_attributes['showCurrentItem'] ) ? (bool) $release_bc_attributes['showCurrentItem'] : true,
	/**
	* Which section this breadcrumb describes.
	*
	* The block was originally fixed to release_category, so placing it in a Common
	* Workflows header produced nothing at all - the trail builder looked for release
	* terms on a workflow page and found none. Blocks saved before this attribute
	* existed default to release_category, which is what they were.
	*/
	'taxonomy'          => isset( $release_bc_attributes['taxonomy'] ) ? (string) $release_bc_attributes['taxonomy'] : Release_Breadcrumbs_Trail::TAXONOMY,
);

$release_bc_trail = new Release_Breadcrumbs_Trail( $release_bc_options );
$release_bc_paths = $release_bc_trail->get_paths();

//nothing to show outside release contexts - render nothing rather than an
//empty nav, so the editor placeholder can explain why
if( empty( $release_bc_paths ) ){
	return;
}

/**
* Unique id for the instance. wp_unique_id keeps it stable across renders in
* the same request order, so repeated uncached renders of a page produce
* identical HTML and stay page-cache friendly.
*/
$release_bc_id = isset( $release_bc_attributes['blockId'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $release_bc_attributes['blockId'] ) : '';
if( empty( $release_bc_id ) ){
	$release_bc_id = wp_unique_id( 'release-breadcrumb-' );
}

//font size class, matching how core serializes the preset
$release_bc_font_size  = isset( $release_bc_attributes['fontSize'] ) ? $release_bc_attributes['fontSize'] : '';
$release_bc_font_class = !empty( $release_bc_font_size ) ? 'has-' . sanitize_html_class( $release_bc_font_size ) . '-font-size' : '';

/**
* The separator is the U+203A glyph drawn by the stylesheet's ::after rule, so
* there is nothing to emit per crumb - matching the reference block.
*/

/**
* Link colours. Core does not serialize element link colours onto a dynamic
* block's wrapper, so they are applied through a scoped style element. Both
* values are validated as CSS colours first - they sit inside a stylesheet
* context where a stray ; or } would inject rules.
*/
$release_bc_link_color  = '';
$release_bc_hover_color = '';

if( !empty( $release_bc_attributes['style']['elements']['link']['color']['text'] ) ){
	$release_bc_link_color = Release_Card_Helpers::sanitize_css_color(
		Release_Card_Helpers::get_transformed_style_variable_value( $release_bc_attributes['style']['elements']['link']['color']['text'] )
	);
}

if( !empty( $release_bc_attributes['style']['elements']['link'][':hover']['color']['text'] ) ){
	$release_bc_hover_color = Release_Card_Helpers::sanitize_css_color(
		Release_Card_Helpers::get_transformed_style_variable_value( $release_bc_attributes['style']['elements']['link'][':hover']['color']['text'] )
	);
}

$release_bc_styles = '';

/**
* A chosen link colour paints the links, the separators and the current crumb
* alike, matching the reference block - the whole trail reads as one colour.
* !important is needed because the theme colours links inside content areas.
*/
if( !empty( $release_bc_link_color ) ){
	$release_bc_styles .= '#' . $release_bc_id . ' .release-breadcrumb li a,'
		. '#' . $release_bc_id . ' .release-breadcrumb li:not(:last-child)::after,'
		. '#' . $release_bc_id . ' .release-breadcrumb li:last-child span{color:' . $release_bc_link_color . ' !important;}';
}

if( !empty( $release_bc_hover_color ) ){
	$release_bc_styles .= '#' . $release_bc_id . ' .release-breadcrumb li a:hover{color:' . $release_bc_hover_color . ' !important;}';
} elseif( !empty( $release_bc_link_color ) ) {
	$release_bc_styles .= '#' . $release_bc_id . ' .release-breadcrumb li a:hover{color:' . $release_bc_link_color . ' !important;opacity:0.8;}';
}
?>
<?php if( $release_bc_styles ): ?>
	<style><?php echo wp_strip_all_tags( $release_bc_styles ); ?></style>
<?php endif; ?>

<section <?php echo get_block_wrapper_attributes( array( 'class' => 'release-breadcrumbs' ) ); ?>>
	<div id="<?php echo esc_attr( $release_bc_id ); ?>">
		<div class="release-breadcrumb-wrap <?php echo esc_attr( $release_bc_font_class ); ?>">
			<?php foreach( $release_bc_paths as $release_bc_crumbs ): ?>
				<?php if( empty( $release_bc_crumbs ) ){ continue; } ?>
				<nav aria-label="<?php esc_attr_e( 'Breadcrumb', 'knowall-child' ); ?>">
					<ol class="release-breadcrumb" itemscope itemtype="https://schema.org/BreadcrumbList">
						<?php
						$release_bc_position = 1;
						$release_bc_last     = count( $release_bc_crumbs ) - 1;
						?>
						<?php foreach( $release_bc_crumbs as $release_bc_index => $release_bc_crumb ): ?>
							<?php
							//the final crumb is the current page - not a link
							$release_bc_is_current = ( $release_bc_index === $release_bc_last );
							?>
							<li itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem">
								<?php if( $release_bc_is_current || empty( $release_bc_crumb['url'] ) ): ?>
									<span itemprop="name"<?php echo $release_bc_is_current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $release_bc_crumb['label'] ); ?></span>
									<?php if( !empty( $release_bc_crumb['url'] ) ): ?>
										<meta itemprop="item" content="<?php echo esc_url( $release_bc_crumb['url'] ); ?>" />
									<?php endif; ?>
								<?php else: ?>
									<a itemprop="item" href="<?php echo esc_url( $release_bc_crumb['url'] ); ?>">
										<span itemprop="name"><?php echo esc_html( $release_bc_crumb['label'] ); ?></span>
									</a>
								<?php endif; ?>
								<meta itemprop="position" content="<?php echo esc_attr( $release_bc_position ); ?>" />
							</li>
							<?php $release_bc_position++; ?>
						<?php endforeach; ?>
					</ol>
				</nav>
			<?php endforeach; ?>
		</div>
	</div>
</section>
