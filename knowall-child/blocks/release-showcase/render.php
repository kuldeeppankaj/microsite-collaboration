<?php
/**
* Render callback for the Releases Showcase block.
*
* Structured after the Heroic KB Articles Showcase block
* (plugins/ht-knowledge-base/blocks/v2/build/kb-articles-showcase/render.php),
* with the query switched to the release post type and its taxonomy.
*
* @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-metadata/#render
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( dirname( __FILE__ ) ) . '/release-card/includes/class-release-card-helpers.php';

$release_sc_attributes = is_array( $attributes ) ? $attributes : array();

/**
* Prefer block context - correct inside a Query Loop - and fall back to the
* global for classic single views and the block-renderer preview endpoint.
*/
$release_sc_post_id = isset( $block->context['postId'] ) ? (int) $block->context['postId'] : get_the_ID();

/**
* Clamp the count server side: a hand-edited attribute must not produce an
* unbounded query.
*/
$release_sc_count = isset( $release_sc_attributes['postsToShow'] ) ? absint( $release_sc_attributes['postsToShow'] ) : 5;
$release_sc_count = min( $release_sc_count, 20 );
if( $release_sc_count < 1 ){
	$release_sc_count = 5;
}

//whitelist the type - it drives the query below
$release_sc_allowed = array( 'related', 'date', 'title' );
$release_sc_type    = isset( $release_sc_attributes['releaseType'] ) && in_array( $release_sc_attributes['releaseType'], $release_sc_allowed, true )
	? $release_sc_attributes['releaseType']
	: 'related';

$release_sc_show_icon = isset( $release_sc_attributes['showReleaseIcon'] ) ? (bool) $release_sc_attributes['showReleaseIcon'] : true;

$release_sc_args = array(
	//an article in a release_category, not a separate post type
	'post_type'           => 'ht_kb',
	'post_status'         => 'publish',
	'posts_per_page'      => $release_sc_count,
	'ignore_sticky_posts' => 1,
	'no_found_rows'       => true,
	'post__not_in'        => array( $release_sc_post_id ),
);

if( 'related' === $release_sc_type ){
	/**
	* Related releases need the current release's categories - outside a release,
	* or with none assigned, there is nothing to relate to.
	*/
	$release_sc_terms = get_the_terms( $release_sc_post_id, 'release_category' );

	if( empty( $release_sc_terms ) || is_wp_error( $release_sc_terms ) ){
		return;
	}

	$release_sc_term_ids = array();
	foreach( $release_sc_terms as $release_sc_term ){
		//a restricted category must not leak its releases into a related list
		if( Release_Card_Helpers::is_category_visible_to_current_user( array( 'term_id' => $release_sc_term->term_id ) ) ){
			$release_sc_term_ids[] = (int) $release_sc_term->term_id;
		}
	}

	if( empty( $release_sc_term_ids ) ){
		return;
	}

	/**
	* Filterable, mirroring the reference block's
	* ht_kb_related_articles_category_ids hook, so a site can narrow which
	* categories count as related.
	*/
	$release_sc_term_ids = apply_filters( 'release_related_category_ids', $release_sc_term_ids, $release_sc_post_id );

	$release_sc_args['orderby']   = 'date';
	$release_sc_args['order']     = 'DESC';
	$release_sc_args['tax_query'] = array(
		array(
			'taxonomy' => 'release_category',
			'field'    => 'term_id',
			'terms'    => $release_sc_term_ids,
		),
	);
} elseif( 'title' === $release_sc_type ) {
	$release_sc_args['orderby'] = 'title';
	$release_sc_args['order']   = 'ASC';
} else {
	$release_sc_args['orderby'] = 'date';
	$release_sc_args['order']   = 'DESC';
}

$release_sc_query = new WP_Query( $release_sc_args );

//no matching releases: render nothing rather than an empty wrapper
if( !$release_sc_query->have_posts() ){
	return;
}

$release_sc_wrapper = get_block_wrapper_attributes();

/**
* Link colours. Presets arrive as var:preset|color|slug; theme level link
* colours are covered by the --wp--style--color--link fallback in the emitted
* custom properties below.
*/
$release_sc_link_color  = '';
$release_sc_hover_color = '';

if( !empty( $release_sc_attributes['style']['elements']['link']['color']['text'] ) ){
	$release_sc_link_color = Release_Card_Helpers::sanitize_css_color(
		Release_Card_Helpers::get_transformed_style_variable_value( $release_sc_attributes['style']['elements']['link']['color']['text'] )
	);
}

if( !empty( $release_sc_attributes['style']['elements']['link'][':hover']['color']['text'] ) ){
	$release_sc_hover_color = Release_Card_Helpers::sanitize_css_color(
		Release_Card_Helpers::get_transformed_style_variable_value( $release_sc_attributes['style']['elements']['link'][':hover']['color']['text'] )
	);
}

//core adds has-link-color to the wrapper when a link colour is set
preg_match( '/class="([^"]*)"/', $release_sc_wrapper, $release_sc_class_match );
$release_sc_has_link_color = !empty( $release_sc_class_match[1] ) && false !== strpos( $release_sc_class_match[1], 'has-link-color' );

$release_sc_classes = array();
if( !empty( $release_sc_link_color ) ){
	$release_sc_classes[] = 'has-custom-link-color';
}
if( $release_sc_has_link_color ){
	$release_sc_classes[] = 'has-link-color';
}
if( !empty( $release_sc_hover_color ) ){
	$release_sc_classes[] = 'has-hover-color';
}

//the colours travel as custom properties, so the stylesheet owns the rules
$release_sc_link_var  = !empty( $release_sc_link_color ) ? $release_sc_link_color : 'var(--wp--style--color--link, inherit)';
$release_sc_hover_var = !empty( $release_sc_hover_color )
	? $release_sc_hover_color
	: ( !empty( $release_sc_link_color ) ? $release_sc_link_color : 'var(--wp--style--color--link, inherit)' );

$release_sc_style = '--release-link-color: ' . $release_sc_link_var . '; --release-hover-color: ' . $release_sc_hover_var . ';';
?>
<div <?php echo $release_sc_wrapper; ?>>
	<div class="release-showcase <?php echo esc_attr( implode( ' ', $release_sc_classes ) ); ?>" style="<?php echo esc_attr( $release_sc_style ); ?>">
		<ul class="release-showcase-list">
			<?php while( $release_sc_query->have_posts() ): $release_sc_query->the_post(); ?>
				<?php
				/**
				* Carry the current release forward, so the breadcrumb on the article
				* the reader clicks through to keeps showing the release trail rather
				* than reverting to the features section. Only meaningful while the
				* reader is already in a release context - see
				* Release_Breadcrumb_Context.
				*/
				$release_sc_item_link = get_permalink();

				if( !empty( $_GET['release'] ) ){
					$release_sc_item_link = add_query_arg(
						'release',
						sanitize_title( wp_unslash( (string) $_GET['release'] ) ),
						$release_sc_item_link
					);
				}
				?>
				<li class="release-showcase-list__item">
					<a href="<?php echo esc_url( $release_sc_item_link ); ?>" class="release-showcase-link">
						<?php if( $release_sc_show_icon ): ?>
							<span class="release-showcase-list__entry-icon">
								<?php // the reference block's document glyph, so the two lists match ?>
								<svg
									xmlns="http://www.w3.org/2000/svg"
									viewBox="0 0 384 512"
									class="release-showcase-icon"
									aria-hidden="true"
									focusable="false"
								>
									<path d="M288 248v28c0 6.6-5.4 12-12 12H108c-6.6 0-12-5.4-12-12v-28c0-6.6 5.4-12 12-12h168c6.6 0 12 5.4 12 12zm-12 72H108c-6.6 0-12 5.4-12 12v28c0 6.6 5.4 12 12 12h168c6.6 0 12-5.4 12-12v-28c0-6.6-5.4-12-12-12zm108-188.1V464c0 26.5-21.5 48-48 48H48c-26.5 0-48-21.5-48-48V48C0 21.5 21.5 0 48 0h204.1C264.8 0 277 5.1 286 14.1L369.9 98c9 8.9 14.1 21.2 14.1 33.9zm-128-80V128h76.1L256 51.9zM336 464V176H232c-13.3 0-24-10.7-24-24V48H48v416h288z" />
								</svg>
							</span>
						<?php endif; ?>
						<span class="release-showcase-list__entry-title"><?php the_title(); ?></span>
					</a>
				</li>
			<?php endwhile; ?>
			<?php wp_reset_postdata(); ?>
		</ul>
	</div>
</div>
