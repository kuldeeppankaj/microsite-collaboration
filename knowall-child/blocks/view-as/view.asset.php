<?php
/**
* Dependency manifest for view.js.
*
* The script is plain ES5 with no library dependencies - it only uses
* matchMedia and standard DOM APIs - so the list is deliberately empty. The
* file still needs to exist, otherwise register_block_type() falls back to a
* version of false and the browser caches the script indefinitely.
*/

return array(
	'dependencies' => array(),
	'version'      => '1.0.0',
);
