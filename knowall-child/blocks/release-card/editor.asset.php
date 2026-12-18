<?php
/**
* Dependency manifest for editor.js.
*
* register_block_type() looks for a <script-name>.asset.php next to each script
* referenced in block.json and uses it for wp_register_script()'s $deps and
* $ver. A build setup (@wordpress/scripts) generates this file automatically;
* this block is deliberately build-free, so the list is maintained by hand.
*
* Every wp.* global editor.js touches must be listed here, otherwise the script
* runs before those globals exist and registerBlockType() never fires - which
* removes the block from the inserter entirely.
*
* editor.js uses:
*   wp.element        (createElement, Fragment, useState)
*   wp.blocks         (registerBlockType)
*   wp.blockEditor    (useBlockProps, InspectorControls, BlockControls,
*                      HeadingLevelDropdown)
*   wp.components     (PanelBody, ToggleControl, RangeControl, SelectControl,
*                      CheckboxControl, Button, Spinner, Notice)
*   wp.data           (useSelect)
*   wp.coreData       (the 'core' store queried by useSelect)
*   wp.serverSideRender (ServerSideRender)
*   wp.i18n           (__)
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
		'wp-server-side-render',
	),
	/**
	* Taken from the file's own modification time rather than a hardcoded string.
	*
	* A fixed version means the browser keeps serving the cached script after an
	* edit, so a change appears to have had no effect - which has cost real time on
	* this build. The mtime changes whenever the file does.
	*/
	'version' => (string) @filemtime( __DIR__ . '/editor.js' ),
);
