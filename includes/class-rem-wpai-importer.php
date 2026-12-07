<?php
/**
 * WP All Import add-on: maps import data into Real Estate Manager properties.
 */

defined( 'ABSPATH' ) || exit;

class REM_WPAI_Importer {

	/**
	 * Add-on slug. Saved imports reference it, so it must never change.
	 */
	const SLUG = 'rem_importer';

	/**
	 * Field types handled outside the generic text loop.
	 *
	 * @var string[]
	 */
	private static $skip_types = array( 'upload', 'checkboxes', 'checkbox', 'image', 'file' );

	/**
	 * @var RapidAddon
	 */
	private static $addon;

	/**
	 * Posts whose gallery/attachments were already reset during this request.
	 *
	 * @var array
	 */
	private static $reset = array();

	/**
	 * Register the add-on with WP All Import.
	 */
	public static function init() {
		if ( ! class_exists( 'RapidAddon' ) ) {
			require_once REM_WPAI_PATH . 'rapid-addon.php';
		}

		$addon = new RapidAddon( 'Real Estate Manager Settings', self::SLUG );

		$addon->add_field(
			'rem_source_format',
			__( 'Source Format', 'rem-importer-wp-all-import' ),
			'radio',
			array(
				'generic' => __( 'Generic - map the fields below', 'rem-importer-wp-all-import' ),
				'kyero'   => __( 'Kyero v3 feed - map everything automatically (fields below override)', 'rem-importer-wp-all-import' ),
			),
			__( 'Kyero mode reads each <property> node directly. Use {id[1]} as the unique identifier.', 'rem-importer-wp-all-import' )
		);

		foreach ( REM_WPAI_Helpers::property_fields() as $key => $field ) {
			if ( in_array( $field['type'], self::$skip_types, true ) ) {
				continue;
			}
			$addon->add_field( 'rem_' . $key, $field['title'], 'text', null, self::field_tooltip( $key, $field ) );
		}

		$addon->add_field(
			'rem_property_features_cbs',
			__( 'Property Features', 'rem-importer-wp-all-import' ),
			'textarea',
			null,
			__( 'One per line, or separated by | or commas', 'rem-importer-wp-all-import' )
		);

		$addon->import_images( 'rem_set_property_images', __( 'Property Gallery Images', 'rem-importer-wp-all-import' ) );

		if ( REM_WPAI_Helpers::field( 'file_attachments' ) || ! REM_WPAI_Helpers::rem_active() ) {
			$addon->import_images( 'rem_set_property_attachments', __( 'Property Attachments', 'rem-importer-wp-all-import' ), 'files' );
		}

		$addon->set_import_function( array( __CLASS__, 'import' ) );

		if ( REM_WPAI_Helpers::rem_active() ) {
			$addon->run( array( 'post_types' => array( 'rem_property' ) ) );
		} else {
			$addon->admin_notice(
				__( 'The Real Estate Manager Importer add-on requires <a href="https://wordpress.org/plugins/wp-all-import" target="_blank">WP All Import</a> and <a href="https://1.envato.market/01W74" target="_blank">Real Estate Manager</a>.', 'rem-importer-wp-all-import' )
			);
		}

		self::$addon = $addon;
	}

	/**
	 * Tooltip with the accepted values of select fields.
	 *
	 * @param string $key   Field key.
	 * @param array  $field Field definition.
	 * @return string
	 */
	private static function field_tooltip( $key, $field ) {
		if ( 'property_price' === $key || 'property_sale_price' === $key ) {
			return __( 'Digits only, example: 435000. A range like 100000-150000 is also accepted.', 'rem-importer-wp-all-import' );
		}
		if ( 'countries' === $field['type'] ) {
			return __( 'Country name or ISO code, e.g. Spain or ES', 'rem-importer-wp-all-import' );
		}
		if ( 'states' === $field['type'] ) {
			return __( 'State/province name or code', 'rem-importer-wp-all-import' );
		}
		$options = REM_WPAI_Helpers::field_options( $key );
		if ( ! empty( $options ) ) {
			return sprintf( __( 'Accepted values: %s', 'rem-importer-wp-all-import' ), implode( ', ', array_keys( $options ) ) );
		}
		return wp_strip_all_tags( (string) $field['help'] );
	}

	/**
	 * Import callback, run by WP All Import for every record.
	 *
	 * @param int   $post_id        Post ID.
	 * @param array $data           Parsed add-on field values.
	 * @param array $import_options Import record.
	 */
	public static function import( $post_id, $data, $import_options ) {
		$addon  = self::$addon;
		$values = array();

		foreach ( REM_WPAI_Helpers::property_fields() as $key => $field ) {
			$slug = 'rem_' . $key;
			if ( in_array( $field['type'], self::$skip_types, true ) || ! array_key_exists( $slug, $data ) ) {
				continue;
			}
			$values[ $key ] = self::sanitize_value( $key, $field, $data[ $slug ], $data );
		}

		$is_kyero = isset( $data['rem_source_format'] ) && 'kyero' === $data['rem_source_format'];

		foreach ( $values as $key => $value ) {
			// In Kyero mode blank fields are filled from the feed afterwards.
			if ( $is_kyero && '' === $value ) {
				continue;
			}
			if ( $addon->can_update_meta( 'rem_' . $key, $import_options ) ) {
				self::update_field( $post_id, $key, $value );
			}
		}

		$features = isset( $data['rem_property_features_cbs'] ) ? trim( (string) $data['rem_property_features_cbs'] ) : '';
		if ( '' !== $features && $addon->can_update_meta( 'rem_property_detail_cbs', $import_options ) ) {
			$selected = array();
			foreach ( REM_WPAI_Helpers::split_list( $features ) as $feature ) {
				$selected[ $feature ] = 'on';
			}
			update_post_meta( $post_id, 'rem_property_detail_cbs', $selected );
		}

		if ( $is_kyero ) {
			REM_Kyero_Importer::queue( $post_id, array(
				'filled'   => array_keys( array_filter( $values, 'strlen' ) ),
				'features' => '' !== $features,
				'options'  => $import_options,
			) );
		}
	}

	/**
	 * Normalise a raw imported value for a REM field.
	 *
	 * @param string $key   Field key.
	 * @param array  $field Field definition.
	 * @param mixed  $value Raw value.
	 * @param array  $data  All parsed values (used for country lookups).
	 * @return string
	 */
	private static function sanitize_value( $key, $field, $value, $data ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value ) {
			return '';
		}

		switch ( $field['type'] ) {
			case 'countries':
				return REM_WPAI_Helpers::country_to_iso( $value );

			case 'states':
				$country = isset( $data['rem_property_country_iso'] ) ? REM_WPAI_Helpers::country_to_iso( $data['rem_property_country_iso'] ) : '';
				return REM_WPAI_Helpers::state_to_code( $value, $country );

			case 'select':
			case 'select2':
			case 'radio':
				$match = REM_WPAI_Helpers::match_option( $value, REM_WPAI_Helpers::field_options( $key ) );
				return ( null !== $match ) ? $match : $value;
		}

		if ( 'property_price' === $key || 'property_sale_price' === $key ) {
			return preg_replace( '/[^0-9.\-]/', '', $value );
		}

		return $value;
	}

	/**
	 * Save a REM field, keeping REM's derived price meta in sync.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Field key.
	 * @param string $value   Value.
	 */
	public static function update_field( $post_id, $key, $value ) {
		update_post_meta( $post_id, 'rem_' . $key, $value );

		if ( 'property_price' === $key || 'property_sale_price' === $key ) {
			if ( 'property_price' === $key && false !== strpos( $value, '-' ) ) {
				list( $min, $max ) = array_map( 'trim', explode( '-', $value, 2 ) );
				update_post_meta( $post_id, 'rem_property_min_price', $min );
				update_post_meta( $post_id, 'rem_property_max_price', $max );
			}
			// REM sorts/filters by this key; the sale price wins when set.
			$sale  = (string) get_post_meta( $post_id, 'rem_property_sale_price', true );
			$price = (string) get_post_meta( $post_id, 'rem_property_price', true );
			update_post_meta( $post_id, 'rem_regular_price', ( '' !== $sale ) ? $sale : $price );
		}
	}

	/**
	 * Gallery image callback for the "Property Gallery Images" section.
	 *
	 * @param int    $post_id                 Post ID.
	 * @param int    $att_id                  Attachment ID.
	 * @param string $filepath                File path.
	 * @param bool   $is_keep_existing_images Keep images from earlier imports.
	 */
	public static function add_image( $post_id, $att_id, $filepath, $is_keep_existing_images ) {
		$att_id = absint( $att_id );
		if ( ! $att_id ) {
			return;
		}

		$gallery = self::start_list( $post_id, 'rem_property_images', $is_keep_existing_images );
		$gallery = is_array( $gallery ) ? array_values( array_map( 'absint', $gallery ) ) : array();

		if ( ! in_array( $att_id, $gallery, true ) ) {
			$gallery[] = $att_id;
			update_post_meta( $post_id, 'rem_property_images', $gallery );
		}

		if ( ! has_post_thumbnail( $post_id ) || ( 1 === count( $gallery ) && ! $is_keep_existing_images ) ) {
			set_post_thumbnail( $post_id, $att_id );
		}
	}

	/**
	 * File callback for the "Property Attachments" section.
	 *
	 * @param int    $post_id                 Post ID.
	 * @param int    $att_id                  Attachment ID.
	 * @param string $filepath                File path.
	 * @param bool   $is_keep_existing_images Keep files from earlier imports.
	 */
	public static function add_attachment( $post_id, $att_id, $filepath, $is_keep_existing_images ) {
		$att_id = absint( $att_id );
		if ( ! $att_id ) {
			return;
		}

		// REM stores attachments as newline separated IDs.
		$current = self::start_list( $post_id, 'rem_file_attachments', $is_keep_existing_images );
		$ids     = is_array( $current ) ? array_map( 'absint', $current ) : array_map( 'absint', REM_WPAI_Helpers::split_list( (string) $current ) );

		if ( ! in_array( $att_id, $ids, true ) ) {
			$ids[] = $att_id;
			update_post_meta( $post_id, 'rem_file_attachments', implode( "\n", $ids ) . "\n" );
		}
	}

	/**
	 * May the import overwrite this meta key on existing posts?
	 *
	 * @param string $meta_key       Meta key.
	 * @param array  $import_options Import record.
	 * @return bool
	 */
	public static function can_update_meta( $meta_key, $import_options ) {
		return self::$addon ? self::$addon->can_update_meta( $meta_key, $import_options ) : true;
	}

	/**
	 * May the import replace images on existing posts?
	 *
	 * @param array $import_options Import record.
	 * @return bool
	 */
	public static function can_update_image( $import_options ) {
		return self::$addon ? (bool) self::$addon->can_update_image( $import_options ) : true;
	}

	/**
	 * Did the "Property Gallery Images" section add images to this post in this request?
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function images_imported( $post_id ) {
		return isset( self::$reset['rem_property_images'][ $post_id ] );
	}

	/**
	 * Current value of a list meta, emptied once per request when the import
	 * replaces existing images (so removed images do not linger on updates).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param bool   $keep    Keep existing items.
	 * @return mixed
	 */
	private static function start_list( $post_id, $key, $keep ) {
		if ( ! $keep && ! isset( self::$reset[ $key ][ $post_id ] ) ) {
			self::$reset[ $key ][ $post_id ] = true;
			delete_post_meta( $post_id, $key );
			return array();
		}
		self::$reset[ $key ][ $post_id ] = true;
		return get_post_meta( $post_id, $key, true );
	}
}
