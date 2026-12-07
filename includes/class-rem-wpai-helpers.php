<?php
/**
 * Shared helpers for reading the Real Estate Manager data model.
 *
 * Used by both the WP All Import add-on and the Kyero exporter/importer so
 * field definitions, option lists and country/state lookups live in one place.
 */

defined( 'ABSPATH' ) || exit;

class REM_WPAI_Helpers {

	/**
	 * Request-level cache of the property field definitions.
	 *
	 * @var array|null
	 */
	private static $fields = null;

	/**
	 * Request-level cache of country/state lookups.
	 *
	 * @var array
	 */
	private static $lookup = array();

	/**
	 * Is Real Estate Manager (free or pro) loaded?
	 *
	 * @return bool
	 */
	public static function rem_active() {
		return class_exists( 'WCP_Real_Estate_Management' ) || function_exists( 'rem_get_option' );
	}

	/**
	 * Main REM object, when available.
	 *
	 * @return object|null
	 */
	public static function rem() {
		global $rem_ob;
		return ( is_object( $rem_ob ) ) ? $rem_ob : null;
	}

	/**
	 * Property field definitions, taken from REM itself so fields added with
	 * the REM fields builder are picked up automatically.
	 *
	 * @return array
	 */
	public static function property_fields() {
		if ( null !== self::$fields ) {
			return self::$fields;
		}

		$fields = array();
		$rem    = self::rem();

		if ( $rem && method_exists( $rem, 'single_property_fields' ) ) {
			$fields = $rem->single_property_fields();
		} else {
			$saved = get_option( 'rem_property_fields' );
			$fields = ( is_array( $saved ) && ! empty( $saved ) ) ? $saved : self::default_fields();
		}

		$clean = array();
		foreach ( (array) $fields as $field ) {
			if ( ! is_array( $field ) || empty( $field['key'] ) ) {
				continue;
			}
			$field = wp_parse_args( $field, array(
				'type'    => 'text',
				'title'   => $field['key'],
				'help'    => '',
				'options' => array(),
			) );
			$clean[ $field['key'] ] = $field;
		}

		self::$fields = apply_filters( 'rem_wpai_property_fields', $clean );
		return self::$fields;
	}

	/**
	 * A single field definition.
	 *
	 * @param string $key Field key without the "rem_" prefix.
	 * @return array|null
	 */
	public static function field( $key ) {
		$fields = self::property_fields();
		return isset( $fields[ $key ] ) ? $fields[ $key ] : null;
	}

	/**
	 * Options of a select style field as value => label.
	 *
	 * @param string $key Field key.
	 * @return array
	 */
	public static function field_options( $key ) {
		$field = self::field( $key );
		if ( ! $field || empty( $field['options'] ) ) {
			return array();
		}
		$options = $field['options'];
		if ( ! is_array( $options ) ) {
			$options = array_filter( array_map( 'trim', explode( "\n", $options ) ) );
			$options = array_combine( $options, $options );
		}
		return $options;
	}

	/**
	 * Fallback field list used only when REM is not loaded.
	 *
	 * @return array
	 */
	public static function default_fields() {
		$text = array(
			'property_price'      => __( 'Price', 'real-estate-manager' ),
			'before_price_text'   => __( 'Before Price', 'real-estate-manager' ),
			'after_price_text'    => __( 'After Price', 'real-estate-manager' ),
			'property_sale_price' => __( 'Sale Price', 'real-estate-manager' ),
			'property_latitude'   => __( 'Latitude', 'real-estate-manager' ),
			'property_longitude'  => __( 'Longitude', 'real-estate-manager' ),
			'property_video'      => __( 'Video URL', 'real-estate-manager' ),
			'property_type'       => __( 'Property Type', 'real-estate-manager' ),
			'property_purpose'    => __( 'Purpose', 'real-estate-manager' ),
			'property_status'     => __( 'Status', 'real-estate-manager' ),
			'property_bedrooms'   => __( 'Bedrooms', 'real-estate-manager' ),
			'property_bathrooms'  => __( 'Bathrooms', 'real-estate-manager' ),
			'property_area'       => __( 'Area', 'real-estate-manager' ),
			'property_address'    => __( 'Address', 'real-estate-manager' ),
			'property_country_iso' => __( 'Country', 'real-estate-manager' ),
			'property_state_iso'  => __( 'State', 'real-estate-manager' ),
			'property_city'       => __( 'City', 'real-estate-manager' ),
			'property_zipcode'    => __( 'Zip Code', 'real-estate-manager' ),
			'property_rooms'      => __( 'Rooms', 'real-estate-manager' ),
		);

		$fields = array();
		foreach ( $text as $key => $title ) {
			$type = 'text';
			if ( 'property_country_iso' === $key ) {
				$type = 'countries';
			} elseif ( 'property_state_iso' === $key ) {
				$type = 'states';
			}
			$fields[] = array( 'key' => $key, 'title' => $title, 'type' => $type, 'help' => '' );
		}
		$fields[] = array(
			'key'   => 'file_attachments',
			'title' => __( 'File Attachments', 'real-estate-manager' ),
			'type'  => 'upload',
			'help'  => '',
		);
		return $fields;
	}

	/**
	 * Get a REM setting with a default.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function option( $key, $default = '' ) {
		return function_exists( 'rem_get_option' ) ? rem_get_option( $key, $default ) : $default;
	}

	/**
	 * Countries as ISO => name.
	 *
	 * @return array
	 */
	public static function countries() {
		if ( ! isset( self::$lookup['countries'] ) ) {
			self::$lookup['countries'] = class_exists( 'REM_Countries' ) ? (array) ( new REM_Countries() )->get_countries() : array();
		}
		return self::$lookup['countries'];
	}

	/**
	 * States of a country as code => name.
	 *
	 * @param string $country_iso Country ISO code.
	 * @return array
	 */
	public static function states( $country_iso ) {
		$country_iso = strtoupper( (string) $country_iso );
		if ( '' === $country_iso ) {
			return array();
		}
		if ( ! isset( self::$lookup[ 'states_' . $country_iso ] ) ) {
			$states = class_exists( 'REM_Countries' ) ? ( new REM_Countries() )->get_states( $country_iso ) : array();
			self::$lookup[ 'states_' . $country_iso ] = is_array( $states ) ? $states : array();
		}
		return self::$lookup[ 'states_' . $country_iso ];
	}

	/**
	 * Lowercase, accent-free version of a string for loose comparisons.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function normalize( $value ) {
		$value = remove_accents( wp_strip_all_tags( (string) $value ) );
		$value = strtolower( trim( preg_replace( '/\s+/', ' ', $value ) ) );
		return $value;
	}

	/**
	 * Find the key of $value in $options by key or label, case/accent insensitive.
	 *
	 * @param string $value   Raw value.
	 * @param array  $options key => label.
	 * @return string|null Matching key or null.
	 */
	public static function match_option( $value, $options ) {
		$needle = self::normalize( $value );
		if ( '' === $needle ) {
			return null;
		}
		foreach ( $options as $key => $label ) {
			if ( self::normalize( $key ) === $needle || self::normalize( $label ) === $needle ) {
				return (string) $key;
			}
		}
		return null;
	}

	/**
	 * Convert a country name or code into its ISO code.
	 *
	 * @param string $value Country name or code.
	 * @return string ISO code, or the raw value when unknown.
	 */
	public static function country_to_iso( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$iso = self::match_option( $value, self::countries() );
		return ( null !== $iso ) ? $iso : $value;
	}

	/**
	 * Convert a state name or code into its code for the given country.
	 *
	 * @param string $value       State name or code.
	 * @param string $country_iso Country ISO code.
	 * @return string State code, or the raw value when unknown.
	 */
	public static function state_to_code( $value, $country_iso ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$code = self::match_option( $value, self::states( $country_iso ) );
		return ( null !== $code ) ? $code : $value;
	}

	/**
	 * Human readable country name of a property.
	 *
	 * @param int $post_id Property ID.
	 * @return string
	 */
	public static function property_country_name( $post_id ) {
		$iso = get_post_meta( $post_id, 'rem_property_country_iso', true );
		if ( '' === $iso ) {
			return (string) get_post_meta( $post_id, 'rem_property_country', true );
		}
		$countries = self::countries();
		return isset( $countries[ $iso ] ) ? html_entity_decode( $countries[ $iso ], ENT_QUOTES, 'UTF-8' ) : $iso;
	}

	/**
	 * Human readable state/province name of a property.
	 *
	 * @param int $post_id Property ID.
	 * @return string
	 */
	public static function property_state_name( $post_id ) {
		$code = get_post_meta( $post_id, 'rem_property_state_iso', true );
		if ( '' === $code ) {
			return (string) get_post_meta( $post_id, 'rem_property_state', true );
		}
		$states = self::states( get_post_meta( $post_id, 'rem_property_country_iso', true ) );
		return isset( $states[ $code ] ) ? html_entity_decode( $states[ $code ], ENT_QUOTES, 'UTF-8' ) : $code;
	}

	/**
	 * Extract a whole number from a formatted value ("€ 250.000", "1,200 sqft").
	 *
	 * @param mixed $value Raw value.
	 * @return float|null
	 */
	public static function to_number( $value ) {
		if ( is_array( $value ) || null === $value ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		// A range such as "100000-150000" uses the lower bound.
		if ( preg_match( '/^\s*([^-]+?)\s*-\s*[^-]+$/', $value, $m ) && preg_match( '/\d/', $m[1] ) ) {
			$value = $m[1];
		}
		$value = preg_replace( '/[^0-9.,]/', '', $value );
		if ( '' === $value ) {
			return null;
		}
		// Treat the last separator as decimal only when followed by 1-2 digits.
		if ( preg_match( '/^(.*)[.,](\d{1,2})$/', $value, $m ) ) {
			$value = preg_replace( '/[.,]/', '', $m[1] ) . '.' . $m[2];
		} else {
			$value = preg_replace( '/[.,]/', '', $value );
		}
		return (float) $value;
	}

	/**
	 * Is a stored value "truthy" (yes, on, 1, true, a non-empty array)?
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_truthy( $value ) {
		if ( is_array( $value ) ) {
			return ! empty( $value );
		}
		$value = self::normalize( $value );
		if ( '' === $value ) {
			return false;
		}
		return ! in_array( $value, array( '0', 'no', 'off', 'false', 'none', 'n' ), true );
	}

	/**
	 * Selected features of a property.
	 *
	 * @param int $post_id Property ID.
	 * @return string[]
	 */
	public static function property_features( $post_id ) {
		$saved = get_post_meta( $post_id, 'rem_property_detail_cbs', true );
		if ( ! is_array( $saved ) ) {
			return array();
		}
		$features = array();
		foreach ( $saved as $feature => $state ) {
			if ( 'on' === $state || true === $state || '1' === (string) $state ) {
				$features[] = stripcslashes( (string) $feature );
			}
		}
		return $features;
	}

	/**
	 * Gallery attachment IDs of a property (REM stores both lists and id => id maps).
	 *
	 * @param int $post_id Property ID.
	 * @return int[]
	 */
	public static function property_images( $post_id ) {
		$ids = get_post_meta( $post_id, 'rem_property_images', true );
		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * Split a multi-value string on new lines, pipes or commas.
	 *
	 * @param string $value Raw value.
	 * @return string[]
	 */
	public static function split_list( $value ) {
		$value = (string) $value;
		$sep   = ( preg_match( '/[\r\n]/', $value ) ) ? '/[\r\n]+/' : ( false !== strpos( $value, '|' ) ? '/\|/' : '/,/' );
		return array_values( array_filter( array_map( 'trim', preg_split( $sep, $value ) ), 'strlen' ) );
	}
}
