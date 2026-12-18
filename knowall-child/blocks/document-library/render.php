<?php
/**
* Render callback for the Document Library block.
*
* Emits a grid of cards. Each card carries the data the popup needs in data-
* attributes, so view.js can open the right kind of viewer without a second
* request. The dialog markup itself is emitted once per block.
*
* @see https://developer.wordpress.org/block-editor/reference-guides/block-api/block-metadata/#render
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __FILE__ ) . '/includes/class-document-library-helpers.php';

$dl_attributes = is_array( $attributes ) ? $attributes : array();

$dl_items = Document_Library_Helpers::normalize_items(
	isset( $dl_attributes['items'] ) ? $dl_attributes['items'] : array()
);

//nothing usable: render nothing rather than an empty heading and grid
if( empty( $dl_items ) ){
	return;
}

$dl_heading       = isset( $dl_attributes['heading'] ) ? (string) $dl_attributes['heading'] : '';
$dl_columns       = isset( $dl_attributes['columns'] ) ? (int) $dl_attributes['columns'] : 2;
$dl_columns       = max( 1, min( 4, $dl_columns ) );
$dl_show_icons    = isset( $dl_attributes['showIcons'] ) ? (bool) $dl_attributes['showIcons'] : true;
$dl_show_subs     = isset( $dl_attributes['showSubtitles'] ) ? (bool) $dl_attributes['showSubtitles'] : false;
$dl_open_in       = ( isset( $dl_attributes['openIn'] ) && 'tab' === $dl_attributes['openIn'] ) ? 'tab' : 'popup';

//id scopes the dialog to this instance, so two blocks on a page stay separate
$dl_id = isset( $dl_attributes['blockId'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $dl_attributes['blockId'] ) : '';
if( empty( $dl_id ) ){
	$dl_id = wp_unique_id( 'document-library-' );
}

$dl_classes = array(
	'document-library',
	'document-library--cols-' . $dl_columns,
);

if( $dl_show_icons ){
	$dl_classes[] = 'document-library--has-icons';
}

$dl_wrapper = get_block_wrapper_attributes( array( 'class' => implode( ' ', $dl_classes ) ) );
?>
<div <?php echo $dl_wrapper; ?> id="<?php echo esc_attr( $dl_id ); ?>" data-open-in="<?php echo esc_attr( $dl_open_in ); ?>">

	<?php if( '' !== trim( $dl_heading ) ): ?>
		<h2 class="document-library__heading"><?php echo esc_html( $dl_heading ); ?></h2>
	<?php endif; ?>

	<ul class="document-library__list" role="list">
		<?php foreach( $dl_items as $dl_index => $dl_item ): ?>
			<li class="document-library__item">
				<?php
				/**
				* The card is a link to the file, so it works with JavaScript
				* disabled, opens in a new tab from the context menu, and is
				* announced correctly by screen readers. view.js intercepts the
				* click to open the popup instead when popup mode is on.
				*/
				?>
				<a
					class="document-library__card document-library__card--<?php echo esc_attr( $dl_item['mode'] ); ?>"
					href="<?php echo esc_url( $dl_item['url'] ); ?>"
					data-dl-index="<?php echo esc_attr( $dl_index ); ?>"
					data-dl-mode="<?php echo esc_attr( $dl_item['mode'] ); ?>"
					data-dl-title="<?php echo esc_attr( $dl_item['title'] ); ?>"
					data-dl-ext="<?php echo esc_attr( $dl_item['ext'] ); ?>"
					data-dl-label="<?php echo esc_attr( $dl_item['label'] ); ?>"
					data-dl-embed="<?php echo esc_url( $dl_item['embed_url'] ); ?>"
					<?php if( !empty( $dl_item['rest_url'] ) ): ?>data-dl-rest="<?php echo esc_url( $dl_item['rest_url'] ); ?>"<?php endif; ?>
					data-dl-reachable="<?php echo $dl_item['reachable'] ? '1' : '0'; ?>"
					<?php if( 'tab' === $dl_open_in ): ?>target="_blank" rel="noopener"<?php endif; ?>
				>
					<?php if( $dl_show_icons ): ?>
						<span class="document-library__icon" aria-hidden="true">
							<?php
							//generated inline SVG from a fixed allowlist of paths
							echo Document_Library_Helpers::get_icon( $dl_item['ext'] );
							?>
						</span>
					<?php endif; ?>

					<span class="document-library__text">
						<span class="document-library__title"><?php echo esc_html( $dl_item['title'] ); ?></span>
						<?php if( $dl_show_subs && '' !== trim( $dl_item['subtitle'] ) ): ?>
							<span class="document-library__subtitle"><?php echo esc_html( $dl_item['subtitle'] ); ?></span>
						<?php endif; ?>
					</span>

					<?php // the corner affordance from the design - decorative, the card is the control ?>
					<span class="document-library__open" aria-hidden="true">
						<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" focusable="false">
							<path d="M14 3h7v7h-2V6.4l-8.3 8.3-1.4-1.4L17.6 5H14V3zM5 5h5v2H6v11h11v-4h2v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z"/>
						</svg>
					</span>
				</a>
			</li>
		<?php endforeach; ?>
	</ul>

	<?php if( 'popup' === $dl_open_in ): ?>
		<?php
		/**
		* One dialog per block. Kept empty until opened - the viewer element is
		* built by view.js from the clicked card's data attributes, so a page
		* with many files does not load them all up front.
		*/
		?>
		<div class="document-library__dialog" data-dl-dialog hidden>
			<div class="document-library__backdrop" data-dl-close></div>
			<div class="document-library__modal" role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr( $dl_id ); ?>-dialog-title">
				<div class="document-library__modal-head">
					<h3 class="document-library__modal-title" id="<?php echo esc_attr( $dl_id ); ?>-dialog-title"></h3>
					<div class="document-library__modal-actions">
						<?php // no download control - files are view-only ?>
						<button type="button" class="document-library__close" data-dl-close aria-label="<?php esc_attr_e( 'Close', 'knowall-child' ); ?>">
							<svg fill="#000000" width="50" height="50" viewBox="0 0 1024 1024" xmlns="http://www.w3.org/2000/svg"><path d="M697.4 759.2l61.8-61.8L573.8 512l185.4-185.4-61.8-61.8L512 450.2 326.6 264.8l-61.8 61.8L450.2 512 264.8 697.4l61.8 61.8L512 573.8z"/></svg>
						</button>
					</div>
				</div>
				<div class="document-library__modal-body" data-dl-body></div>
			</div>
		</div>
	<?php endif; ?>

</div>
