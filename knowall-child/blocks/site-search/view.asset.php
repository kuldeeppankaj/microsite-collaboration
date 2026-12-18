<?php
/**
* Dependency manifest for view.js.
*
* Plain ES5 using fetch and standard DOM APIs, so there are no library
* dependencies.
*/

$view_js = __DIR__ . '/view.js';

return array(
	'dependencies' => array(),
	//mtime, so an edit is never masked by a cached copy in the browser
	'version'      => file_exists( $view_js ) ? (string) filemtime( $view_js ) : '1.0.0',
);
