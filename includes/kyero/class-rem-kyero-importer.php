<?php
/**
 * Kyero v3 import mode for WP All Import.
 *
 * When an import uses "Source Format: Kyero v3", the generic add-on callback
 * saves whatever the user mapped and queues the post. Once WP All Import has
 * finished the record (pmxi_saved_post) the raw <property> node is read here
 * and every field the user left blank is filled from the feed.
 */

defined( 'ABSPATH' ) || exit;

class REM_Kyero_Importer {

	/**
	 * Posts waiting for the Kyero mapping, post ID => context.
	 *
	 * @var array
	 */
	private static $queue = array();

	public static function init() {
		add_action( 'pmxi_saved_post', array( __CLASS__, 'saved_post' ), 10, 3 );
	}

	/**
	 * @param int   $post_id Post ID.
	 * @param array $context filled (REM keys the user mapped), features (bool), options (import record).
	 */
	public static function queue( $post_id, $context ) {
		self::$queue[ $post_id ] = $context;
	}

	/**
	 * @param int              $post_id   Post ID.
	 * @param SimpleXMLElement $node      Current record.
	 * @param bool             $is_update Existing post updated.
	 */
	public static function saved_post( $post_id, $node, $is_update ) {
		if ( ! isset( self::$queue[ $post_id ] ) || ! ( $node instanceof SimpleXMLElement ) ) {
			return;
		}
		$context = self::$queue[ $post_id ];
		unset( self::$queue[ $post_id ] );

		self::apply( $post_id, $node, $context, $is_update );
		REM_Kyero_Feed::mark_stale();
	}

	/**
	 * Map one Kyero <property> node onto a REM property.
	 *
	 * @param int              $post_id   Post ID.
	 * @param SimpleXMLElement $p         <property> node.
	 * @param array            $context   Queue context.
	 * @param bool             $is_update Existing post updated.
	 */
	public static function apply( $post_id, SimpleXMLElement $p, $context, $is_update = false ) {
		$context = wp_parse_args( $context, array( 'filled' => array(), 'features' => false, 'options' => array() ) );
		$can     = function ( $meta_key ) use ( $context, $is_update ) {
			return ! $is_update || empty( $context['options'] ) || REM_WPAI_Importer::can_update_meta( $meta_key, $context['options'] );
		};

		$freq    = strtolower( self::value( $p, 'price_freq' ) );
		$country = REM_WPAI_Helpers::country_to_iso( self::value( $p, 'country' ) ? self::value( $p, 'country' ) : 'Spain' );
		$town    = self::title_case( self::value( $p, 'town' ) );
		$prov    = self::title_case( self::value( $p, 'province' ) );
		$detail  = self::value( $p, 'location_detail' );

		$values = array(
			'property_price'       => self::value( $p, 'price' ),
			'property_purpose'     => REM_Kyero_Settings::rem_purpose( $freq ? $freq : 'sale' ),
			'property_type'        => REM_Kyero_Settings::rem_type( self::value( $p, 'type' ) ),
			'property_city'        => $town,
			'property_country_iso' => $country,
			'property_state_iso'   => REM_WPAI_Helpers::state_to_code( $prov, $country ),
			'property_latitude'    => self::value( $p, 'location/latitude' ),
			'property_longitude'   => self::value( $p, 'location/longitude' ),
			'property_bedrooms'    => self::value( $p, 'beds' ),
			'property_bathrooms'   => self::value( $p, 'baths' ),
			'property_address'     => implode( ', ', array_filter( array( $detail, $town, $prov ) ) ),
		);
		if ( 'month' === $freq || 'week' === $freq ) {
			$values['after_price_text'] = ( 'week' === $freq ) ? __( '/ Week', 'rem-importer-wp-all-import' ) : __( '/ Month', 'rem-importer-wp-all-import' );
		}

		$factor = REM_Kyero_Exporter::area_factor();
		$extra  = array(
			'ref'              => self::value( $p, 'ref' ),
			'built'            => self::area( self::value( $p, 'surface_area/built' ), $factor ),
			'plot'             => self::area( self::value( $p, 'surface_area/plot' ), $factor ),
			'new_build'        => self::value( $p, 'new_build' ),
			'leasehold'        => self::value( $p, 'leasehold' ),
			'part_ownership'   => self::value( $p, 'part_ownership' ),
			'pool'             => self::value( $p, 'pool' ),
			'consumption'      => self::value( $p, 'energy_rating/consumption' ),
			'emissions'        => self::value( $p, 'energy_rating/emissions' ),
			'catastral'        => self::value( $p, 'catastral' ),
			'location_detail'  => $detail,
			'video_url'        => self::value( $p, 'video_url' ),
			'virtual_tour_url' => self::value( $p, 'virtual_tour_url' ),
			'notes'            => self::value( $p, 'notes' ),
			'prime'            => self::value( $p, 'prime' ),
		);
		$flags = array( 'new_build', 'leasehold', 'part_ownership', 'pool', 'prime' );

		foreach ( $extra as $element => $value ) {
			$key = REM_Kyero_Settings::mapped_field( $element );
			if ( '' === $key || '' === $value ) {
				continue;
			}
			$values[ $key ] = in_array( $element, $flags, true ) ? self::flag_value( $key, $value ) : $value;
		}

		$values = apply_filters( 'rem_kyero_import_values', $values, $p, $post_id );

		foreach ( $values as $key => $value ) {
			$field = REM_WPAI_Helpers::field( $key );
			if ( '' === (string) $value || in_array( $key, $context['filled'], true ) || ( ! $field && REM_WPAI_Helpers::rem_active() ) || ! $can( 'rem_' . $key ) ) {
				continue;
			}
			if ( $field && in_array( $field['type'], array( 'select', 'select2', 'radio' ), true ) ) {
				$match = REM_WPAI_Helpers::match_option( $value, REM_WPAI_Helpers::field_options( $key ) );
				$value = ( null !== $match ) ? $match : $value;
			}
			REM_WPAI_Importer::update_field( $post_id, $key, $value );
		}

		// Raw identifiers: the exporter reuses the ref, so listings keep it on round trips.
		update_post_meta( $post_id, 'rem_kyero_id', self::value( $p, 'id' ) );
		update_post_meta( $post_id, 'rem_kyero_ref', $extra['ref'] );

		if ( ! $context['features'] && $can( 'rem_property_detail_cbs' ) ) {
			self::import_features( $post_id, $p );
		}

		self::import_description( $post_id, $p );

		if ( 'yes' === REM_Kyero_Settings::get( 'import_images' ) && ! REM_WPAI_Importer::images_imported( $post_id ) ) {
			if ( ! $is_update || empty( $context['options'] ) || REM_WPAI_Importer::can_update_image( $context['options'] ) ) {
				self::import_images( $post_id, $p );
			}
		}

		do_action( 'rem_kyero_imported_property', $post_id, $p );
	}

	/**
	 * Text of a child element by path, e.g. "surface_area/built".
	 *
	 * @param SimpleXMLElement $p    Node.
	 * @param string           $path Child path.
	 * @return string
	 */
	private static function value( SimpleXMLElement $p, $path ) {
		$node = $p;
		foreach ( explode( '/', $path ) as $part ) {
			if ( ! isset( $node->{$part} ) ) {
				return '';
			}
			$node = $node->{$part};
		}
		return trim( (string) $node );
	}

	/**
	 * "almunecar" -> "Almunecar"; values that already have capitals are kept.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function title_case( $value ) {
		return ( function_exists( 'mb_strtolower' ) && mb_strtolower( $value, 'UTF-8' ) === $value && function_exists( 'mb_convert_case' ) ) ? mb_convert_case( $value, MB_CASE_TITLE, 'UTF-8' ) : $value;
	}

	/**
	 * Area from m² into the REM area unit.
	 *
	 * @param string $value  Area in m².
	 * @param float  $factor REM unit to m² factor.
	 * @return string
	 */
	private static function area( $value, $factor ) {
		$number = REM_WPAI_Helpers::to_number( $value );
		return ( $number && $factor ) ? (string) round( $number / $factor ) : '';
	}

	/**
	 * Kyero 0/1 as the matching Yes/No option of a REM field.
	 *
	 * @param string $key   REM field key.
	 * @param string $value Kyero value.
	 * @return string
	 */
	private static function flag_value( $key, $value ) {
		$label = REM_WPAI_Helpers::is_truthy( $value ) ? 'Yes' : 'No';
		$match = REM_WPAI_Helpers::match_option( __( $label, 'real-estate-manager' ), REM_WPAI_Helpers::field_options( $key ) ); // phpcs:ignore WordPress.WP.I18n
		if ( null === $match ) {
			$match = REM_WPAI_Helpers::match_option( $label, REM_WPAI_Helpers::field_options( $key ) );
		}
		return ( null !== $match ) ? $match : $label;
	}

	/**
	 * Save <features> (plus "Pool" when <pool> is 1) as REM features,
	 * reusing the spelling of features REM already knows.
	 *
	 * @param int              $post_id Post ID.
	 * @param SimpleXMLElement $p       Node.
	 */
	private static function import_features( $post_id, SimpleXMLElement $p ) {
		$names = array();
		if ( isset( $p->features->feature ) ) {
			foreach ( $p->features->feature as $feature ) {
				$names[] = trim( (string) $feature );
			}
		}
		if ( REM_WPAI_Helpers::is_truthy( self::value( $p, 'pool' ) ) ) {
			$names[] = __( 'Pool', 'real-estate-manager' );
		}

		$known = array();
		$rem   = REM_WPAI_Helpers::rem();
		if ( $rem && method_exists( $rem, 'get_all_property_features' ) ) {
			$known = (array) $rem->get_all_property_features();
			$known = array_combine( $known, $known );
		}

		$selected = array();
		foreach ( array_filter( $names, 'strlen' ) as $name ) {
			$match = REM_WPAI_Helpers::match_option( $name, $known );
			$name  = ( null !== $match ) ? $match : ucfirst( $name );
			$selected[ $name ] = 'on';
		}

		if ( ! empty( $selected ) ) {
			update_post_meta( $post_id, 'rem_property_detail_cbs', $selected );
		}
	}

	/**
	 * Use <desc> when the import left the content empty.
	 *
	 * @param int              $post_id Post ID.
	 * @param SimpleXMLElement $p       Node.
	 */
	private static function import_description( $post_id, SimpleXMLElement $p ) {
		if ( '' !== trim( (string) get_post_field( 'post_content', $post_id ) ) || ! isset( $p->desc ) ) {
			return;
		}
		$lang = REM_Kyero_Settings::get( 'language', 'en' );
		$desc = self::value( $p, 'desc/' . $lang );
		if ( '' === $desc ) {
			foreach ( $p->desc->children() as $child ) {
				if ( '' !== trim( (string) $child ) ) {
					$desc = trim( (string) $child );
					break;
				}
			}
		}
		if ( '' !== $desc ) {
			wp_update_post( array(
				'ID'           => $post_id,
				'post_content' => wpautop( wp_kses_post( $desc ) ),
			) );
		}
	}

	/**
	 * Download <images>, reusing attachments already imported from the same URL.
	 *
	 * @param int              $post_id Post ID.
	 * @param SimpleXMLElement $p       Node.
	 */
	private static function import_images( $post_id, SimpleXMLElement $p ) {
		if ( ! isset( $p->images->image ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$max = (int) apply_filters( 'rem_kyero_import_max_images', 50, $post_id );
		$ids = array();

		foreach ( $p->images->image as $image ) {
			$url = esc_url_raw( trim( (string) $image->url ) );
			if ( '' === $url ) {
				continue;
			}

			$existing = get_posts( array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_rem_kyero_source', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $url, // phpcs:ignore WordPress.DB.SlowDBQuery
			) );

			if ( ! empty( $existing ) ) {
				$att_id = (int) $existing[0];
			} else {
				$att_id = media_sideload_image( $url, $post_id, null, 'id' );
				if ( is_wp_error( $att_id ) ) {
					continue;
				}
				update_post_meta( $att_id, '_rem_kyero_source', $url );
			}

			$ids[] = (int) $att_id;
			if ( count( $ids ) >= $max ) {
				break;
			}
		}

		if ( empty( $ids ) ) {
			return;
		}
		update_post_meta( $post_id, 'rem_property_images', array_values( array_unique( $ids ) ) );
		set_post_thumbnail( $post_id, $ids[0] );
	}
}
