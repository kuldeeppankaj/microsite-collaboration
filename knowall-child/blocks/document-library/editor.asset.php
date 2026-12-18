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
*   wp.blockEditor (useBlockProps, InspectorControls, MediaUpload,
*                   MediaUploadCheck)
*   wp.components  (PanelBody, Button, RangeControl, TextControl,
*                   ToggleControl, SelectControl, Placeholder)
*   wp.i18n        (__)
*
* MediaUpload also needs the media modal itself, which comes from wp-media-utils
* rather than wp-block-editor.
*/

return array(
	'dependencies' => array(
		'wp-block-editor',
		'wp-blocks',
		'wp-components',
		'wp-element',
		'wp-i18n',
		'wp-media-utils',
	),
	'version' => '1.0.0',
);
