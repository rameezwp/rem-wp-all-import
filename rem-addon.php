<?php
/*
 * Plugin Name: Real Estate Manager Importer for WP All Import
 * Description: Import property listings into Real Estate Manager using WP All Import, and export them as a Kyero v3 XML feed.
 * Plugin URI: https://webcodingplace.com/real-estate-manager-wordpress-plugin/
 * Version: 2.0.1
 * Author: WebCodingPlace
 * Author URI: https://webcodingplace.com/
 * License: GPLv2 or later
 * License URI: http://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: rem-importer-wp-all-import
 * Domain Path: /languages
 * Requires PHP: 7.0
*/

defined( 'ABSPATH' ) || exit;

define( 'REM_WPAI_VERSION', '2.0.1' );
define( 'REM_WPAI_FILE', __FILE__ );
define( 'REM_WPAI_PATH', plugin_dir_path( __FILE__ ) );

require_once REM_WPAI_PATH . 'includes/class-rem-wpai-helpers.php';
require_once REM_WPAI_PATH . 'includes/class-rem-wpai-importer.php';
require_once REM_WPAI_PATH . 'includes/kyero/class-rem-kyero-settings.php';
require_once REM_WPAI_PATH . 'includes/kyero/class-rem-kyero-exporter.php';
require_once REM_WPAI_PATH . 'includes/kyero/class-rem-kyero-feed.php';
require_once REM_WPAI_PATH . 'includes/kyero/class-rem-kyero-importer.php';
require_once REM_WPAI_PATH . 'includes/kyero/class-rem-kyero-admin.php';

/*
 * Runs on init so Real Estate Manager (and its field definitions) is loaded
 * regardless of plugin load order.
 */
add_action( 'init', array( 'REM_WPAI_Importer', 'init' ), 5 );
add_action( 'init', array( 'REM_Kyero_Importer', 'init' ), 5 );
add_action( 'plugins_loaded', array( 'REM_Kyero_Feed', 'init' ) );

if ( is_admin() ) {
	REM_Kyero_Admin::init();
}

register_deactivation_hook( __FILE__, array( 'REM_Kyero_Feed', 'deactivate' ) );

/*
 * Image section callbacks. WP All Import stores the section slug in saved
 * imports and RapidAddon needs global functions, so these names must stay.
 */
function rem_set_property_images( $post_id, $att_id, $filepath, $is_keep_existing_images ) {
	REM_WPAI_Importer::add_image( $post_id, $att_id, $filepath, $is_keep_existing_images );
}

function rem_set_property_attachments( $post_id, $att_id, $filepath, $is_keep_existing_images ) {
	REM_WPAI_Importer::add_attachment( $post_id, $att_id, $filepath, $is_keep_existing_images );
}

/**
 * Property fields, kept for backwards compatibility.
 *
 * @return array
 */
function rem_importer_single_property_fields() {
	return array_values( REM_WPAI_Helpers::property_fields() );
}
