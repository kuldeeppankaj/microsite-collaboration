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
*   wp.element      (createElement, Fragment)
*   wp.blocks       (registerBlockType)
*   wp.blockEditor  (useBlockProps, InspectorControls)
*   wp.components   (PanelBody, RangeControl, SelectControl, ToggleControl,
*                    Spinner)
*   wp.data         (useSelect)
*   wp.coreData     (the 'core' store queried by useSelect)
*   wp.htmlEntities (decodeEntities)
*   wp.i18n         (__)
*
* Matches the reference block's own dependency list, minus react-jsx-runtime
* which only a JSX build needs.
*/

return array(
	'dependencies' => array(
		'wp-block-editor',
		'wp-blocks',
		'wp-components',
		'wp-core-data',
		'wp-data',
		'wp-element',
		'wp-html-entities',
		'wp-i18n',
	),
	'version' => '1.0.0',
);
