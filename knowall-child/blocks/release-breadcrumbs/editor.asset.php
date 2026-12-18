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
*   wp.components  (PanelBody, ToggleControl, TextControl, ComboboxControl,
*                   Notice)
*   wp.data        (useSelect)
*   wp.coreData    (the 'core' store queried by useSelect)
*   wp.i18n        (__)
*
* No wp-server-side-render: the editor draws a sample trail directly, because
* the real trail depends on a release or category being viewed and would render
* empty inside a template.
*/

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
	* From the file's own mtime, not a fixed string - a hardcoded version leaves the
	* browser serving the cached script after an edit, so a change appears to have
	* had no effect.
	*/
	'version' => (string) @filemtime( __DIR__ . '/editor.js' ),
);
