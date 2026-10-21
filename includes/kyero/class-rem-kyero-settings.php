<?php
/**
 * Kyero settings storage and REM <-> Kyero value mappings.
 *
 * The same mappings are used in both directions: exporting REM properties
 * to a Kyero feed and importing a Kyero feed into REM.
 */

defined( 'ABSPATH' ) || exit;

class REM_Kyero_Settings {

	const OPTION = 'rem_kyero_settings';

	/**
	 * Language codes accepted by Kyero v3 in <desc> and <url>.
	 *
	 * @var string[]
	 */
	public static $languages = array( 'ca', 'da', 'de', 'en', 'es', 'fi', 'fr', 'it', 'nl', 'no', 'pt', 'ru', 'sv' );

	/**
	 * Common Kyero property types, offered as suggestions in the admin.
	 *
	 * @var string[]
	 */
	public static $kyero_types = array(
		'apartment', 'bungalow', 'cave house', 'commercial', 'country house', 'detached villa', 'duplex',
		'finca', 'garage', 'house', 'land', 'penthouse', 'plot', 'quad', 'studio', 'townhouse', 'villa',
	);

	/**
	 * Optional Kyero elements that can be read from (and imported into) any REM field.
	 *
	 * @return array element => label
	 */
	public static function mappable_elements() {
		return array(
			'ref'              => __( 'Reference (ref)', 'rem-importer-wp-all-import' ),
			'built'            => __( 'Built area m² (surface_area/built)', 'rem-importer-wp-all-import' ),
			'plot'             => __( 'Plot area m² (surface_area/plot)', 'rem-importer-wp-all-import' ),
			'new_build'        => __( 'New build (yes/no)', 'rem-importer-wp-all-import' ),
			'leasehold'        => __( 'Leasehold (yes/no)', 'rem-importer-wp-all-import' ),
			'part_ownership'   => __( 'Part ownership (yes/no)', 'rem-importer-wp-all-import' ),
			'pool'             => __( 'Pool (yes/no)', 'rem-importer-wp-all-import' ),
			'consumption'      => __( 'Energy consumption rating (A-G)', 'rem-importer-wp-all-import' ),
			'emissions'        => __( 'Energy emissions rating (A-G)', 'rem-importer-wp-all-import' ),
			'catastral'        => __( 'Cadastral reference', 'rem-importer-wp-all-import' ),
			'location_detail'  => __( 'Location detail', 'rem-importer-wp-all-import' ),
			'video_url'        => __( 'Video URL', 'rem-importer-wp-all-import' ),
			'virtual_tour_url' => __( 'Virtual tour URL', 'rem-importer-wp-all-import' ),
			'notes'            => __( 'Private notes', 'rem-importer-wp-all-import' ),
			'prime'            => __( 'Prime / featured (yes/no)', 'rem-importer-wp-all-import' ),
		);
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		$lang = strtolower( substr( get_locale(), 0, 2 ) );
		return array(
			'enabled'           => 'yes',
			'feed_key'          => '',
			'language'          => in_array( $lang, self::$languages, true ) ? $lang : 'en',
			'multilingual'      => 'yes',
			'currency'          => '',
			'include_featured'  => 'yes',
			'exclude_statuses'  => array(),
			'default_country'   => 'Spain',
			'default_province'  => '',
			'default_town'      => '',
			'contact_source'    => 'agent',
			'contact_email'     => get_option( 'admin_email' ),
			'contact_phone'     => '',
			'contact_whatsapp'  => '',
			'include_tags'      => 'no',
			'types'             => array(),
			'purposes'          => array(),
			'fields'            => array(
				'built'     => 'property_area',
				'video_url' => 'property_video',
				'prime'     => 'property_featured',
			),
			'import_images'     => 'yes',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$all   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		if ( '' === $all['feed_key'] ) {
			$all['feed_key'] = self::regenerate_key();
		}
		return $all;
	}

	/**
	 * Single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : $default;
	}

	/**
	 * Create and store a new secret feed key.
	 *
	 * @return string
	 */
	public static function regenerate_key() {
		// Store a complete settings array: the admin sanitize callback runs on
		// this update too and treats missing checkboxes as unchecked.
		$saved             = get_option( self::OPTION, array() );
		$saved             = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		$saved['feed_key'] = wp_generate_password( 32, false, false );
		update_option( self::OPTION, $saved, false );
		return $saved['feed_key'];
	}

	/**
	 * REM field mapped to a Kyero element.
	 *
	 * @param string $element Kyero element.
	 * @return string REM field key or ''.
	 */
	public static function mapped_field( $element ) {
		$fields = (array) self::get( 'fields', array() );
		return isset( $fields[ $element ] ) ? (string) $fields[ $element ] : '';
	}

	/**
	 * Kyero type for a REM property type.
	 *
	 * @param string $rem_type REM type value.
	 * @return string
	 */
	public static function kyero_type( $rem_type ) {
		$map = (array) self::get( 'types', array() );
		if ( isset( $map[ $rem_type ] ) && '' !== trim( $map[ $rem_type ] ) ) {
			return trim( $map[ $rem_type ] );
		}
		return self::guess_kyero_type( $rem_type );
	}

	/**
	 * Sensible default Kyero type for a REM type label.
	 *
	 * @param string $rem_type REM type value.
	 * @return string
	 */
	public static function guess_kyero_type( $rem_type ) {
		$type    = REM_WPAI_Helpers::normalize( $rem_type );
		$aliases = array(
			'vila'   => 'villa',
			'office' => 'commercial',
			'retail' => 'commercial',
			'shop'   => 'commercial',
			'flat'   => 'apartment',
		);
		return isset( $aliases[ $type ] ) ? $aliases[ $type ] : $type;
	}

	/**
	 * REM type for a Kyero type (reverse of the type mapping).
	 *
	 * @param string $kyero_type Kyero type.
	 * @return string
	 */
	public static function rem_type( $kyero_type ) {
		$options = REM_WPAI_Helpers::field_options( 'property_type' );
		$needle  = REM_WPAI_Helpers::normalize( $kyero_type );

		foreach ( array_keys( $options ) as $rem_type ) {
			if ( REM_WPAI_Helpers::normalize( self::kyero_type( $rem_type ) ) === $needle ) {
				return (string) $rem_type;
			}
		}
		$match = REM_WPAI_Helpers::match_option( $kyero_type, $options );
		return ( null !== $match ) ? $match : ucwords( $kyero_type );
	}

	/**
	 * Kyero price_freq (sale, month, week) for a REM purpose.
	 *
	 * @param string $purpose REM purpose value.
	 * @return string
	 */
	public static function price_freq( $purpose ) {
		$map = (array) self::get( 'purposes', array() );
		if ( isset( $map[ $purpose ] ) && in_array( $map[ $purpose ], array( 'sale', 'month', 'week' ), true ) ) {
			return $map[ $purpose ];
		}
		$purpose = REM_WPAI_Helpers::normalize( $purpose );
		if ( false !== strpos( $purpose, 'week' ) || false !== strpos( $purpose, 'holiday' ) ) {
			return 'week';
		}
		if ( false !== strpos( $purpose, 'rent' ) || false !== strpos( $purpose, 'let' ) || false !== strpos( $purpose, 'lease' ) ) {
			return 'month';
		}
		return 'sale';
	}

	/**
	 * REM purpose for a Kyero price_freq.
	 *
	 * @param string $freq sale|month|week.
	 * @return string
	 */
	public static function rem_purpose( $freq ) {
		$freq    = strtolower( trim( (string) $freq ) );
		$options = array_keys( REM_WPAI_Helpers::field_options( 'property_purpose' ) );
		foreach ( $options as $purpose ) {
			if ( self::price_freq( $purpose ) === $freq ) {
				return (string) $purpose;
			}
		}
		// Weekly rentals fall back to a monthly rental purpose.
		if ( 'week' === $freq ) {
			foreach ( $options as $purpose ) {
				if ( 'month' === self::price_freq( $purpose ) ) {
					return (string) $purpose;
				}
			}
		}
		return ( 'sale' === $freq ) ? __( 'Sell', 'real-estate-manager' ) : __( 'Rent', 'real-estate-manager' );
	}

	/**
	 * Convert a WPML/Polylang/locale language code to a Kyero one.
	 *
	 * @param string $code Language code (en, en_GB, pt-pt, nb ...).
	 * @return string Kyero code or '' when unsupported.
	 */
	public static function kyero_language( $code ) {
		$code = strtolower( substr( str_replace( '_', '-', (string) $code ), 0, 2 ) );
		if ( 'nb' === $code || 'nn' === $code ) {
			$code = 'no';
		}
		$supported = apply_filters( 'rem_kyero_languages', self::$languages );
		return in_array( $code, $supported, true ) ? $code : '';
	}
}
