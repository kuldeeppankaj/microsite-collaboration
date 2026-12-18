<?php
/**
* Render callback for the Site Search block.
*
* Emits the input, the optional type filter, and an empty results panel that
* view.js fills from the REST endpoint. The panel is deliberately empty at
* render time: results depend on who is asking, so baking any into the page
* would make it uncacheable and could serve one user's results to another.
*
* @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-metadata/#render
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

/**
* The microsite's content is for signed in staff, so a logged out visitor gets
* no search box at all. The REST endpoint refuses them too, so this is a second
* layer rather than the only one.
*/
if( !is_user_logged_in() ){
	return;
}

require_once dirname( __FILE__ ) . '/includes/class-site-search-engine.php';
require_once dirname( dirname( __FILE__ ) ) . '/release-card/includes/class-release-card-helpers.php';

$ss_attributes = is_array( $attributes ) ? $attributes : array();

//id scopes the results panel to this instance
$ss_id = isset( $ss_attributes['blockId'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $ss_attributes['blockId'] ) : '';
if( empty( $ss_id ) ){
	$ss_id = wp_unique_id( 'site-search-' );
}

/**
* block.json defaults never pass through i18n, so the stock English strings are
* swapped for their translations here - otherwise a block the user never edited
* would always render in English.
*/
$ss_placeholder = isset( $ss_attributes['inputplaceholder'] ) ? (string) $ss_attributes['inputplaceholder'] : 'Search everything...';
if( 'Search everything...' === $ss_placeholder ){
	$ss_placeholder = __( 'Search everything...', 'knowall-child' );
}

$ss_type_placeholder = isset( $ss_attributes['typeplaceholder'] ) ? (string) $ss_attributes['typeplaceholder'] : 'All types';
if( 'All types' === $ss_type_placeholder ){
	$ss_type_placeholder = __( 'All types', 'knowall-child' );
}

$ss_show_icon    = isset( $ss_attributes['displaysearchicon'] ) ? (bool) $ss_attributes['displaysearchicon'] : true;
$ss_show_filter  = isset( $ss_attributes['displaytypefilter'] ) ? (bool) $ss_attributes['displaytypefilter'] : true;
$ss_show_excerpt = isset( $ss_attributes['displayexcerpt'] ) ? (bool) $ss_attributes['displayexcerpt'] : true;
$ss_show_groups  = isset( $ss_attributes['displaygroupheadings'] ) ? (bool) $ss_attributes['displaygroupheadings'] : true;
$ss_include_terms = isset( $ss_attributes['includeterms'] ) ? (bool) $ss_attributes['includeterms'] : true;

$ss_per_group = isset( $ss_attributes['resultsPerGroup'] ) ? absint( $ss_attributes['resultsPerGroup'] ) : 5;
$ss_per_group = max( 1, min( 20, $ss_per_group ) );

$ss_trigger = isset( $ss_attributes['searchTriggerLength'] ) ? absint( $ss_attributes['searchTriggerLength'] ) : 2;
$ss_trigger = max( 1, min( 6, $ss_trigger ) );

//icon colours land in inline styles, so they are validated first
$ss_icon_color = Release_Card_Helpers::sanitize_css_color(
	isset( $ss_attributes['searchiconcolor'] ) ? $ss_attributes['searchiconcolor'] : ''
);
$ss_icon_color = ( '' !== $ss_icon_color ) ? $ss_icon_color : '#353535';

$ss_icon_bg = Release_Card_Helpers::sanitize_css_color(
	isset( $ss_attributes['searchiconbgcolor'] ) ? $ss_attributes['searchiconbgcolor'] : ''
);
$ss_icon_bg = ( '' !== $ss_icon_bg ) ? $ss_icon_bg : 'transparent';

//font size class, matching how core serializes the preset
$ss_font_size  = isset( $ss_attributes['fontSize'] ) ? $ss_attributes['fontSize'] : '';
$ss_font_class = !empty( $ss_font_size ) ? 'has-' . sanitize_html_class( $ss_font_size ) . '-font-size' : '';

$ss_wrapper = get_block_wrapper_attributes( array( 'class' => 'site-search' ) );

/**
* The pill's border, radius and background go on the INNER wrapper, matching
* how the KB block builds its .heroickb-sb-inputwrapper style. Putting them on
* the block wrapper instead would box the results panel too, since that is a
* sibling inside the same element.
*
* Every value is run through safecss_filter_attr, because these come from block
* attributes and land in an inline style.
*/
$ss_style = '';

$ss_bg = Release_Card_Helpers::sanitize_css_color(
	isset( $ss_attributes['style']['color']['background'] ) ? $ss_attributes['style']['color']['background'] : ''
);

if( '' !== $ss_bg ){
	$ss_style .= 'background-color: ' . $ss_bg . ';';
}

$ss_radius = isset( $ss_attributes['style']['border']['radius'] ) ? $ss_attributes['style']['border']['radius'] : '30px';
$ss_radius = Release_Card_Helpers::sanitize_css_length( is_array( $ss_radius ) ? '' : $ss_radius );

if( '' !== $ss_radius ){
	$ss_style .= 'border-radius: ' . $ss_radius . ';';
}

/**
* Core serializes a border onto the block wrapper when one is set through the
* editor, so adding it here as well would double it.
*/
$ss_has_core_border = ( false !== strpos( $ss_wrapper, 'has-border-color' ) || false !== strpos( $ss_wrapper, 'border-width' ) );

if( !$ss_has_core_border ){
	$ss_border_width = isset( $ss_attributes['style']['border']['width'] ) ? $ss_attributes['style']['border']['width'] : '1px';
	$ss_border_width = Release_Card_Helpers::sanitize_css_length( $ss_border_width );
	$ss_border_width = ( '' !== $ss_border_width ) ? $ss_border_width : '1px';

	$ss_border_style = isset( $ss_attributes['style']['border']['style'] ) ? $ss_attributes['style']['border']['style'] : 'solid';
	$ss_border_style = preg_match( '/^[a-z]+$/i', (string) $ss_border_style ) ? $ss_border_style : 'solid';

	$ss_border_color = Release_Card_Helpers::sanitize_css_color(
		isset( $ss_attributes['style']['border']['color'] ) ? $ss_attributes['style']['border']['color'] : ''
	);
	$ss_border_color = ( '' !== $ss_border_color ) ? $ss_border_color : '#000000';

	$ss_style .= sprintf( 'border: %s %s %s;', $ss_border_width, $ss_border_style, $ss_border_color );
}

//padding from the block's spacing controls, defaulting to the KB block's 1rem
$ss_pad = isset( $ss_attributes['style']['spacing']['padding'] ) ? $ss_attributes['style']['spacing']['padding'] : array();

foreach( array( 'top', 'right', 'bottom', 'left' ) as $ss_side ){
	$ss_value = isset( $ss_pad[ $ss_side ] ) ? Release_Card_Helpers::sanitize_css_length( $ss_pad[ $ss_side ] ) : '';

	if( '' !== $ss_value ){
		$ss_style .= 'padding-' . $ss_side . ': ' . $ss_value . ';';
	}
}

/**
* The plugin closes its own wrapper style with these two declarations. They are
* not in the stylesheet, so without them the pill does not fill its container.
*/
$ss_style .= 'width: 100%; box-sizing: border-box;';

/**
* The button and input carry inline styles in the plugin too, and the stylesheet
* alone does not lay them out - the button's flex centring and 35px width, and
* the input's padding and flex:1, exist only as inline style. Reproduced here as
* static literals, not from user input, so they need no sanitizing.
*/
$ss_button_style = sprintf(
	'background-color: %s; display: flex; align-items: center; justify-content: center; border: none; cursor: pointer; padding: 0; width: 35px;',
	$ss_icon_bg
);

$ss_input_style = 'padding: 6px 10px; flex: 1; border: none; background-color: transparent;';

/**
* The results panel background.
*
* The stylesheet sets background-color: rgba(0,0,0,0) on the panel and the
* plugin supplies the real colour inline - so without this the dropdown is
* transparent and results read over the page behind them.
*
* It takes the block's own background when one is set, and white otherwise, so
* the panel is always an opaque card. A gradient is deliberately not carried
* across: it would sit behind body text and hurt legibility.
*/
$ss_panel_style = 'background-color: ' . ( ( '' !== $ss_bg ) ? $ss_bg : '#ffffff' ) . ';';

/**
* Everything the script needs travels in one data attribute rather than a
* wp_localize_script global, so several instances on a page each keep their own
* settings.
*/
$ss_config = array(
	'endpoint' => rest_url( 'knowall-child/v1/search' ),
	'nonce'    => wp_create_nonce( 'wp_rest' ),
	'trigger'  => $ss_trigger,
	'perGroup' => $ss_per_group,
	'terms'    => $ss_include_terms,
	'excerpt'  => $ss_show_excerpt,
	'headings' => $ss_show_groups,
	'i18n'     => array(
		'noResults'   => __( 'No results found.', 'knowall-child' ),
		'searching'   => __( 'Searching…', 'knowall-child' ),
		'viewAll'     => __( 'View all results', 'knowall-child' ),
		'failed'      => __( 'Search is unavailable right now.', 'knowall-child' ),
		'categories'  => __( 'Categories & tags', 'knowall-child' ),
		'resultCount' => __( '%d results', 'knowall-child' ),
	),
);
?>
<div <?php echo $ss_wrapper; ?> id="<?php echo esc_attr( $ss_id ); ?>" data-site-search="<?php echo esc_attr( wp_json_encode( $ss_config ) ); ?>">

	<?php
	/**
	* The markup uses the KB Search block's OWN class names, so style.css can be
	* a byte for byte copy of the plugin's stylesheet with only the block wrapper
	* class renamed. Reproducing the design under different class names would mean
	* re-typing every value and drifting from it over time.
	*
	* Structure, matching the plugin exactly:
	*   .heroickb-sb                      positioning context
	*     .heroickb-sb-inputwrapper       the pill: border, radius, background
	*       .heroickb-sb-inputwrapper__btn        35px icon button, first
	*       .select-container > __select          optional filter
	*       .heroickb-sb-inputwrapper__input[_wo_cat]  the field
	*     .heroickb-searchresults[__wo-cat]  the dropdown panel
	*
	* The _wo_cat / __wo-cat variants are what the plugin uses when the filter is
	* hidden - they carry different padding and offsets, so the correct one has to
	* be chosen rather than always using the base class.
	*/
	$ss_input_class   = $ss_show_filter ? 'heroickb-sb-inputwrapper__input' : 'heroickb-sb-inputwrapper__input_wo_cat';
	$ss_results_class = $ss_show_filter ? 'heroickb-searchresults' : 'heroickb-searchresults__wo-cat';
	?>
	<form role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>">
		<div class="heroickb-sb-inputwrapper" style="<?php echo esc_attr( $ss_style ); ?>">

				<?php if( $ss_show_icon ): ?>
					<button
						type="submit"
						class="heroickb-sb-inputwrapper__btn"
						style="<?php echo esc_attr( $ss_button_style ); ?>"
						aria-label="<?php esc_attr_e( 'Search', 'knowall-child' ); ?>"
					>
						<svg class="heroickb-site-search__icon" viewBox="0 0 1792 1792" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
							<path style="fill:<?php echo esc_attr( $ss_icon_color ); ?>" d="M1216 832q0-185-131.5-316.5t-316.5-131.5-316.5 131.5-131.5 316.5 131.5 316.5 316.5 131.5 316.5-131.5 131.5-316.5zm512 832q0 52-38 90t-90 38q-54 0-90-38l-343-342q-179 124-399 124-143 0-273.5-55.5t-225-150-150-225-55.5-273.5 55.5-273.5 150-225 225-150 273.5-55.5 273.5 55.5 225 150 150 225 55.5 273.5q0 220-124 399l343 343q37 37 37 90z" />
						</svg>
					</button>
				<?php endif; ?>

				<?php if( $ss_show_filter ): ?>
					<div class="select-container" style="position: relative;">
						<select
							class="heroickb-sb-inputwrapper__select"
							name="post_type"
							aria-label="<?php esc_attr_e( 'Filter by content type', 'knowall-child' ); ?>"
							data-ss-type
						>
							<option value=""><?php echo esc_html( $ss_type_placeholder ); ?></option>
							<?php foreach( Site_Search_Engine::get_post_types() as $ss_type ): ?>
								<option value="<?php echo esc_attr( $ss_type ); ?>">
									<?php echo esc_html( Site_Search_Engine::get_type_label( $ss_type ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php endif; ?>

				<input
					type="search"
					class="<?php echo esc_attr( $ss_input_class ); ?>"
					style="<?php echo esc_attr( $ss_input_style ); ?>"
					id="<?php echo esc_attr( $ss_id ); ?>-input"
					name="s"
					value=""
					placeholder="<?php echo esc_attr( $ss_placeholder ); ?>"
					aria-label="<?php echo esc_attr( $ss_placeholder ); ?>"
					autocomplete="off"
					data-ss-input
					role="combobox"
					aria-expanded="false"
					aria-autocomplete="list"
					aria-controls="<?php echo esc_attr( $ss_id ); ?>-results"
				/>
		</div>
	</form>

	<?php
	/**
	* The panel's positioning context.
	*
	* In the plugin .heroickb-sb is a SIBLING of the input wrapper, not its
	* parent - it wraps only the results. That is what makes the stylesheet's
	* `top: 8px` land just below the input: the context starts where the input
	* ends. Wrapping the input in it too would offset the panel from the top of
	* the input instead, putting it straight over the box.
	*
	* Kept empty at render time and filled by view.js - results are per user, so
	* rendering any here would tie a cached page to whoever generated it.
	*/
	?>
	<div class="heroickb-sb">
		<div
			class="<?php echo esc_attr( $ss_results_class ); ?>"
			style="<?php echo esc_attr( $ss_panel_style ); ?>"
			id="<?php echo esc_attr( $ss_id ); ?>-results"
			role="listbox"
			aria-label="<?php esc_attr_e( 'Search results', 'knowall-child' ); ?>"
			data-ss-results
			hidden
		></div>
	</div>

	<div class="site-search__status screen-reader-text" role="status" aria-live="polite" data-ss-status></div>
</div>
