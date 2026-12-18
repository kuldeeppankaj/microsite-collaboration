<?php
/**
* Dependency manifest for editor.js.
*
* register_block_type() reads <script-name>.asset.php next to each script named
* in block.json and uses it for wp_register_script()'s $deps and $ver. A build
* setup generates this automatically; this block is build-free, so the list is
* maintained by hand.
*
* Every wp.* global editor.js touches must be listed, or the script runs before
* those globals exist and registerBlockType() never fires - which removes the
* block from the inserter entirely.
*
* editor.js uses:
*   wp.element     (createElement, Fragment)
*   wp.blocks      (registerBlockType)
*   wp.blockEditor (useBlockProps, InspectorControls)
*   wp.components  (PanelBody, TextControl, ToggleControl, RangeControl)
*   wp.data        (useSelect)
*   wp.coreData    (the 'core' store queried for post types)
*   wp.i18n        (__)
*/

$editor_js = __DIR__ . '/editor.js';

return array(
	'dependencies' => array(
		'wp-block-editor',
		'wp-blocks',
		'wp-components',
		'wp-core-data',
		'wp-data',
		'wp-element',
		'wp-i18n',
	),
	/**
	* Derived from the file's modification time rather than a hardcoded string.
	* A static version means an edit to editor.js is invisible to a browser that
	* already cached it - which makes a fixed script look like it is still
	* broken. This way every save busts the cache.
	*/
	'version' => file_exists( $editor_js ) ? (string) filemtime( $editor_js ) : '1.0.0',
);
