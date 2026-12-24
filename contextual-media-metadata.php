<?php
/**
 * Plugin Name: Contextual Media Metadata
 * Description: Review AI-generated image titles and descriptions informed by the published posts that use them.
 * Version: 0.1.6
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Author: Roger & Contributors
 * License: GPL-2.0-or-later
 * Text Domain: contextual-media-metadata
 */

defined( 'ABSPATH' ) || exit;
define( 'CMM_VERSION', '0.1.6' );
define( 'CMM_FILE', __FILE__ );
require_once __DIR__ . '/includes/class-cmm-index.php';
require_once __DIR__ . '/includes/class-cmm-ai.php';
require_once __DIR__ . '/includes/class-cmm-plugin.php';
register_activation_hook( __FILE__, array( 'CMM_Index', 'install' ) );
new CMM_Plugin();
