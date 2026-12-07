<?php
/**
 * Kyero feed file: caching, public endpoint, scheduled rebuilds.
 *
 * The feed is built to a file in uploads and served from there, so Kyero's
 * crawler never triggers a full rebuild. Property changes mark the file stale
 * and schedule a rebuild a minute later, batching bulk edits/imports.
 */

defined( 'ABSPATH' ) || exit;

class REM_Kyero_Feed {

	const QUERY_VAR    = 'rem-kyero-feed';
	const STATUS       = 'rem_kyero_feed_status';
	const STALE        = 'rem_kyero_feed_stale';
	const CRON_REBUILD = 'rem_kyero_rebuild_feed';
	const CRON_DAILY   = 'rem_kyero_daily_rebuild';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_serve' ), 20 );
		add_action( self::CRON_REBUILD, array( __CLASS__, 'rebuild' ) );
		add_action( self::CRON_DAILY, array( __CLASS__, 'rebuild' ) );

		add_action( 'save_post_rem_property', array( __CLASS__, 'mark_stale' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'maybe_mark_stale' ) );
		add_action( 'transitioned_post_status', array( __CLASS__, 'maybe_mark_stale_status' ), 10, 3 );
		add_action( 'pmxi_after_xml_import', array( __CLASS__, 'mark_stale' ) );
		add_action( 'update_option_' . REM_Kyero_Settings::OPTION, array( __CLASS__, 'mark_stale' ) );
		add_action( 'delete_attachment', array( 'REM_Kyero_Exporter', 'delete_converted_image' ) );

		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_DAILY );
		}
	}

	/**
	 * Remove scheduled events (plugin deactivation).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_DAILY );
		wp_clear_scheduled_hook( self::CRON_REBUILD );
	}

	/**
	 * Public feed URL.
	 *
	 * @return string
	 */
	public static function url() {
		return add_query_arg( self::QUERY_VAR, rawurlencode( REM_Kyero_Settings::get( 'feed_key' ) ), home_url( '/' ) );
	}

	/**
	 * Directory holding the feed, protected from direct access.
	 *
	 * @return string
	 */
	private static function dir() {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( $uploads['basedir'] ) . 'rem-kyero';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
			@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		}
		return $dir;
	}

	/**
	 * Feed file path. The name depends on the secret key so it cannot be guessed.
	 *
	 * @return string
	 */
	public static function file() {
		return self::dir() . '/kyero-' . substr( md5( REM_Kyero_Settings::get( 'feed_key' ) . wp_salt( 'auth' ) ), 0, 16 ) . '.xml';
	}

	/**
	 * Build the feed file now.
	 *
	 * @return array|WP_Error
	 */
	public static function rebuild() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}

		// Drop old files, e.g. after the feed key changed.
		foreach ( (array) glob( self::dir() . '/kyero-*.xml' ) as $old ) {
			if ( $old !== self::file() ) {
				@unlink( $old ); // phpcs:ignore
			}
		}

		delete_option( self::STALE );
		$started  = microtime( true );
		$exporter = new REM_Kyero_Exporter();
		$result   = $exporter->build( self::file() );

		$status = array(
			'time'     => time(),
			'duration' => round( microtime( true ) - $started, 2 ),
		);
		if ( is_wp_error( $result ) ) {
			$status['error'] = $result->get_error_message();
		} else {
			$status = array_merge( $status, $result );
		}
		update_option( self::STATUS, $status, false );

		return $result;
	}

	/**
	 * Last build status.
	 *
	 * @return array
	 */
	public static function status() {
		$status = get_option( self::STATUS, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Is the cached file missing or out of date?
	 *
	 * @return bool
	 */
	public static function is_stale() {
		return ! file_exists( self::file() ) || (bool) get_option( self::STALE );
	}

	/**
	 * Mark the feed out of date and schedule a rebuild.
	 */
	public static function mark_stale() {
		if ( ! get_option( self::STALE ) ) {
			update_option( self::STALE, 1, false );
		}
		if ( ! wp_next_scheduled( self::CRON_REBUILD ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_REBUILD );
		}
	}

	/**
	 * @param int $post_id Post being deleted.
	 */
	public static function maybe_mark_stale( $post_id ) {
		if ( 'rem_property' === get_post_type( $post_id ) ) {
			self::mark_stale();
		}
	}

	/**
	 * @param string  $new  New status.
	 * @param string  $old  Old status.
	 * @param WP_Post $post Post.
	 */
	public static function maybe_mark_stale_status( $new, $old, $post ) {
		if ( $new !== $old && 'rem_property' === $post->post_type && ( 'publish' === $new || 'publish' === $old ) ) {
			self::mark_stale();
		}
	}

	/**
	 * Serve the feed when the secret URL is requested.
	 */
	public static function maybe_serve() {
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		$key = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'yes' !== REM_Kyero_Settings::get( 'enabled' ) || ! hash_equals( (string) REM_Kyero_Settings::get( 'feed_key' ), $key ) ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		self::send( false );
	}

	/**
	 * Stream the feed file, rebuilding it first when out of date.
	 *
	 * @param bool $download Send as an attachment.
	 */
	public static function send( $download ) {
		if ( self::is_stale() ) {
			$result = self::rebuild();
			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 500 ) );
			}
		}

		$file = self::file();
		$time = filemtime( $file );

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/xml; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $time ) . ' GMT' );
		header( 'Content-Length: ' . filesize( $file ) );
		if ( $download ) {
			header( 'Content-Disposition: attachment; filename="kyero-feed-' . gmdate( 'Y-m-d', $time ) . '.xml"' );
		}
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
