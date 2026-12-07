<?php
/**
 * Builds a Kyero v3 XML feed from Real Estate Manager properties.
 *
 * Properties are read in batches and streamed to disk with XMLWriter, so
 * memory use stays flat regardless of the number of listings.
 */

defined( 'ABSPATH' ) || exit;

class REM_Kyero_Exporter {

	const BATCH     = 100;
	const MAX_IMAGE = 50;

	/**
	 * Settings snapshot for the current build.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Multilingual provider info: provider, default, languages (plugin code => Kyero code).
	 *
	 * @var array
	 */
	private $i18n;

	/**
	 * Build statistics.
	 *
	 * @var array
	 */
	private $stats = array(
		'exported' => 0,
		'skipped'  => 0,
		'warnings' => array(),
	);

	public function __construct() {
		$this->settings = REM_Kyero_Settings::all();
		$this->i18n     = $this->detect_languages();
	}

	/**
	 * Write the feed to $file.
	 *
	 * @param string $file Destination path.
	 * @return array|WP_Error Build statistics.
	 */
	public function build( $file ) {
		if ( ! class_exists( 'XMLWriter' ) ) {
			return new WP_Error( 'rem_kyero_xmlwriter', __( 'The PHP XMLWriter extension is required to build the Kyero feed.', 'rem-importer-wp-all-import' ) );
		}

		$tmp = $file . '.tmp';
		$xml = new XMLWriter();
		if ( ! $xml->openUri( $tmp ) ) {
			return new WP_Error( 'rem_kyero_write', sprintf( __( 'Could not write to %s', 'rem-importer-wp-all-import' ), $tmp ) );
		}

		$xml->setIndent( true );
		$xml->setIndentString( "\t" );
		$xml->startDocument( '1.0', 'utf-8', 'yes' );
		$xml->startElement( 'root' );
		$xml->startElement( 'kyero' );
		$xml->writeElement( 'feed_version', '3' );
		$xml->endElement();

		$this->switch_language( $this->i18n['default'] );

		$page = 1;
		do {
			$ids = $this->query( $page++ );
			foreach ( $ids as $post_id ) {
				$data = $this->property_data( $post_id );
				if ( empty( $data ) ) {
					$this->stats['skipped']++;
					continue;
				}
				$this->write( $xml, 'property', $data );
				$this->stats['exported']++;
			}
			$xml->flush();
			$this->flush_runtime_cache();
		} while ( count( $ids ) === self::BATCH );

		$this->switch_language( null );

		$xml->endElement();
		$xml->endDocument();
		$xml->flush();
		unset( $xml );

		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'rem_kyero_write', sprintf( __( 'Could not write to %s', 'rem-importer-wp-all-import' ), $file ) );
		}

		return $this->stats;
	}

	/**
	 * One page of published property IDs in the default language.
	 *
	 * @param int $page Page number.
	 * @return int[]
	 */
	private function query( $page ) {
		$args = array(
			'post_type'              => 'rem_property',
			'post_status'            => 'publish',
			'posts_per_page'         => self::BATCH,
			'paged'                  => $page,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'suppress_filters'       => false,
			'update_post_term_cache' => false,
			'meta_query'             => array(
				array(
					'key'     => '_rem_kyero_exclude',
					'compare' => 'NOT EXISTS',
				),
			),
		);

		$statuses = array_filter( (array) $this->settings['exclude_statuses'] );
		if ( ! empty( $statuses ) ) {
			$args['meta_query'][] = array(
				'relation' => 'OR',
				array(
					'key'     => 'rem_property_status',
					'value'   => $statuses,
					'compare' => 'NOT IN',
				),
				array(
					'key'     => 'rem_property_status',
					'compare' => 'NOT EXISTS',
				),
			);
		}

		if ( 'polylang' === $this->i18n['provider'] ) {
			$args['lang'] = $this->i18n['default'];
		}

		$ids = get_posts( apply_filters( 'rem_kyero_query_args', $args ) );
		if ( ! empty( $ids ) ) {
			update_meta_cache( 'post', $ids );
		}
		return array_map( 'absint', $ids );
	}

	/**
	 * Kyero data for one property, in feed element order.
	 *
	 * @param int $post_id Property ID.
	 * @return array Empty to skip the property.
	 */
	public function property_data( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}

		$s     = $this->settings;
		$meta  = function ( $key ) use ( $post_id ) {
			return get_post_meta( $post_id, 'rem_' . $key, true );
		};
		$field = function ( $element ) use ( $meta ) {
			$key = REM_Kyero_Settings::mapped_field( $element );
			return ( '' !== $key ) ? $meta( $key ) : '';
		};

		$price = REM_WPAI_Helpers::to_number( $meta( 'property_sale_price' ) );
		if ( ! $price ) {
			$price = REM_WPAI_Helpers::to_number( $meta( 'property_price' ) );
		}

		// Mapped field, then the ref kept from a Kyero import, then the post ID.
		$ref = $this->text( $field( 'ref' ) );
		if ( '' === $ref ) {
			$ref = $this->text( get_post_meta( $post_id, 'rem_kyero_ref', true ) );
		}

		$features = REM_WPAI_Helpers::property_features( $post_id );
		if ( 'yes' === $s['include_tags'] ) {
			$tags = wp_get_post_terms( $post_id, 'rem_property_tag', array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $tags ) ) {
				$features = array_unique( array_merge( $features, $tags ) );
			}
		}

		$pool = $field( 'pool' );
		if ( '' !== REM_Kyero_Settings::mapped_field( 'pool' ) ) {
			$pool = REM_WPAI_Helpers::is_truthy( $pool );
		} else {
			$pool = (bool) preg_grep( '/\b(pool|piscina)\b/i', $features );
		}

		$town     = $this->text( $meta( 'property_city' ) );
		$province = $this->text( REM_WPAI_Helpers::property_state_name( $post_id ) );
		$country  = $this->text( REM_WPAI_Helpers::property_country_name( $post_id ) );
		$type     = REM_Kyero_Settings::kyero_type( $meta( 'property_type' ) );

		// Kyero only accepts YouTube/Vimeo in <video_url>; other links (e.g. a
		// self-hosted panorama) go to <virtual_tour_url> when that is free.
		$video = $this->url( $field( 'video_url' ) );
		$tour  = $this->url( $field( 'virtual_tour_url' ) );
		if ( '' !== $video && ! self::is_kyero_video( $video ) ) {
			if ( '' === $tour ) {
				$tour = $video;
			}
			$video = '';
		}

		$data = array(
			'id'             => $post_id,
			'date'           => get_post_modified_time( 'Y-m-d H:i:s', false, $post ),
			'ref'            => '' !== $ref ? $ref : (string) $post_id,
			'price'          => $price ? (string) round( $price ) : '',
			'currency'       => strtoupper( '' !== $s['currency'] ? $s['currency'] : REM_WPAI_Helpers::option( 'currency', 'EUR' ) ),
			'price_freq'     => REM_Kyero_Settings::price_freq( $meta( 'property_purpose' ) ),
			'part_ownership' => $this->flag( $field( 'part_ownership' ) ),
			'leasehold'      => $this->flag( $field( 'leasehold' ) ),
			'new_build'      => $this->flag( $field( 'new_build' ) ),
			'type'           => $type,
			'town'           => '' !== $town ? $town : $s['default_town'],
			'province'       => '' !== $province ? $province : $s['default_province'],
			'country'        => '' !== $country ? $country : $s['default_country'],
			'location'       => $this->location( $meta( 'property_latitude' ), $meta( 'property_longitude' ) ),
			'location_detail' => $this->text( $field( 'location_detail' ) ),
			'beds'           => (string) absint( REM_WPAI_Helpers::to_number( $meta( 'property_bedrooms' ) ) ),
			'baths'          => (string) absint( REM_WPAI_Helpers::to_number( $meta( 'property_bathrooms' ) ) ),
			'pool'           => $pool ? '1' : '0',
			'surface_area'   => array(
				'built' => $this->area( $field( 'built' ) ),
				'plot'  => $this->area( $field( 'plot' ) ),
			),
			'energy_rating'  => $this->energy( $field( 'consumption' ), $field( 'emissions' ) ),
			'url'            => array(),
			'video_url'      => $video,
			'virtual_tour_url' => $tour,
			'catastral'      => $this->text( $field( 'catastral' ) ),
			'desc'           => array(),
			'features'       => array( 'feature' => array_values( array_filter( array_map( array( $this, 'text' ), $features ), 'strlen' ) ) ),
			'notes'          => $this->text( $field( 'notes' ) ),
			'images'         => array( 'image' => $this->images( $post_id ) ),
			'prime'          => '' !== REM_Kyero_Settings::mapped_field( 'prime' ) && REM_WPAI_Helpers::is_truthy( $field( 'prime' ) ) ? '1' : '',
		);

		foreach ( $this->translations( $post_id ) as $lang => $translation_id ) {
			$data['url'][ $lang ]  = get_permalink( $translation_id );
			$data['desc'][ $lang ] = $this->description( $translation_id );
			if ( 'wpml' === $this->i18n['provider'] ) {
				$plugin_lang           = array_search( $lang, $this->i18n['languages'], true );
				$data['url'][ $lang ]  = apply_filters( 'wpml_permalink', $data['url'][ $lang ], $plugin_lang, true );
			}
		}

		$data = array_merge( $data, $this->contact( $post ) );

		$this->validate( $post_id, $data );

		/**
		 * Filter the Kyero data of a property. Return an empty array to skip it.
		 *
		 * @param array   $data Element => value, in feed order.
		 * @param WP_Post $post Property.
		 */
		return apply_filters( 'rem_kyero_property_data', $data, $post );
	}

	/**
	 * Translations of a property as Kyero language => post ID.
	 *
	 * @param int $post_id Property ID (default language).
	 * @return array
	 */
	private function translations( $post_id ) {
		$out = array();

		if ( 'wpml' === $this->i18n['provider'] ) {
			foreach ( $this->i18n['languages'] as $code => $kyero ) {
				$tid = apply_filters( 'wpml_object_id', $post_id, 'rem_property', false, $code );
				if ( $tid && 'publish' === get_post_status( $tid ) ) {
					$out[ $kyero ] = (int) $tid;
				}
			}
		} elseif ( 'polylang' === $this->i18n['provider'] ) {
			foreach ( $this->i18n['languages'] as $code => $kyero ) {
				$tid = pll_get_post( $post_id, $code );
				if ( $tid && 'publish' === get_post_status( $tid ) ) {
					$out[ $kyero ] = (int) $tid;
				}
			}
		}

		if ( empty( $out ) ) {
			$out[ $this->settings['language'] ] = $post_id;
		}
		return $out;
	}

	/**
	 * Detect WPML / Polylang languages supported by Kyero.
	 *
	 * @return array
	 */
	private function detect_languages() {
		$info = array(
			'provider'  => '',
			'default'   => null,
			'languages' => array(),
		);

		if ( 'yes' !== $this->settings['multilingual'] ) {
			return $info;
		}

		if ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_active_languages' ) ) {
			$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
			if ( is_array( $languages ) ) {
				$info['provider'] = 'wpml';
				$info['default']  = apply_filters( 'wpml_default_language', null );
				foreach ( array_keys( $languages ) as $code ) {
					$kyero = REM_Kyero_Settings::kyero_language( $code );
					if ( $kyero && ! in_array( $kyero, $info['languages'], true ) ) {
						$info['languages'][ $code ] = $kyero;
					}
				}
			}
		} elseif ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_get_post' ) ) {
			$info['provider'] = 'polylang';
			$info['default']  = pll_default_language();
			foreach ( (array) pll_languages_list( array( 'fields' => 'slug' ) ) as $code ) {
				$kyero = REM_Kyero_Settings::kyero_language( $code );
				if ( $kyero && ! in_array( $kyero, $info['languages'], true ) ) {
					$info['languages'][ $code ] = $kyero;
				}
			}
		}

		return $info;
	}

	/**
	 * Switch WPML to a language (null restores the previous one).
	 *
	 * @param string|null $lang Language code.
	 */
	private function switch_language( $lang ) {
		if ( 'wpml' === $this->i18n['provider'] ) {
			do_action( 'wpml_switch_language', $lang );
		}
	}

	/**
	 * Contact elements: agent first, settings as fallback.
	 *
	 * @param WP_Post $post Property.
	 * @return array
	 */
	private function contact( $post ) {
		$s       = $this->settings;
		$email   = '';
		$phone   = '';
		$whatsap = '';

		if ( 'agent' === $s['contact_source'] && $post->post_author ) {
			$agent = get_userdata( $post->post_author );
			if ( $agent ) {
				$email   = $agent->user_email;
				$phone   = get_user_meta( $agent->ID, 'rem_mobile_url', true );
				$whatsap = get_user_meta( $agent->ID, 'rem_whatsapp', true );
			}
		}

		return array(
			'email'           => sanitize_email( '' !== $email ? $email : $s['contact_email'] ),
			'whatsapp_number' => $this->phone( '' !== (string) $whatsap ? $whatsap : $s['contact_whatsapp'] ),
			'contact_number'  => $this->phone( '' !== (string) $phone ? $phone : $s['contact_phone'] ),
		);
	}

	/**
	 * Image elements: featured image first, then the gallery (max 50).
	 *
	 * @param int $post_id Property ID.
	 * @return array
	 */
	private function images( $post_id ) {
		$ids = REM_WPAI_Helpers::property_images( $post_id );
		if ( 'yes' === $this->settings['include_featured'] && has_post_thumbnail( $post_id ) ) {
			array_unshift( $ids, (int) get_post_thumbnail_id( $post_id ) );
		}

		$images = array();
		foreach ( array_unique( $ids ) as $att_id ) {
			$url = self::image_url( $att_id );
			if ( ! $url ) {
				continue;
			}
			$images[] = array(
				'@id' => count( $images ) + 1,
				'url' => $url,
			);
			if ( count( $images ) >= self::MAX_IMAGE ) {
				break;
			}
		}
		return $images;
	}

	/**
	 * Image URL in a format Kyero accepts (gif, jpg, png).
	 *
	 * Other formats (WebP, AVIF...) are converted once to a JPEG copy stored
	 * next to the original and reused on later builds.
	 *
	 * @param int $att_id Attachment ID.
	 * @return string URL, or '' when no usable image exists.
	 */
	public static function image_url( $att_id ) {
		$url = wp_get_attachment_url( $att_id );
		if ( ! $url ) {
			return '';
		}
		// Kyero matches the whole URL against *.ext, so drop query strings.
		$url = strtok( $url, '?#' );
		if ( self::is_kyero_image( $url ) ) {
			return $url;
		}

		// WordPress keeps the uploaded original when it generates a scaled/converted copy.
		if ( function_exists( 'wp_get_original_image_url' ) ) {
			$original = wp_get_original_image_url( $att_id );
			if ( $original && self::is_kyero_image( strtok( $original, '?#' ) ) ) {
				return strtok( $original, '?#' );
			}
		}

		$source = get_attached_file( $att_id );
		if ( ! $source || ! file_exists( $source ) ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		$cached  = get_post_meta( $att_id, '_rem_kyero_jpeg', true );
		$target  = $cached ? trailingslashit( $uploads['basedir'] ) . $cached : '';

		if ( ! $target || ! file_exists( $target ) || filemtime( $target ) < filemtime( $source ) ) {
			$editor = wp_get_image_editor( $source );
			if ( is_wp_error( $editor ) ) {
				return '';
			}
			$max = (int) apply_filters( 'rem_kyero_converted_image_max_size', 2048 );
			if ( $max > 0 ) {
				$editor->resize( $max, $max, false );
			}
			$target = preg_replace( '/\.[^.\/]+$/', '', $source ) . '-kyero.jpg';
			$saved  = $editor->save( $target, 'image/jpeg' );
			if ( is_wp_error( $saved ) || empty( $saved['path'] ) ) {
				return '';
			}
			$target = $saved['path'];
			update_post_meta( $att_id, '_rem_kyero_jpeg', _wp_relative_upload_path( $target ) );
		}

		return trailingslashit( $uploads['baseurl'] ) . str_replace( '\\', '/', _wp_relative_upload_path( $target ) );
	}

	/**
	 * Does a URL end in an extension the Kyero schema accepts?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_kyero_image( $url ) {
		return (bool) preg_match( '/\.(gif|jpe?g|png)$/i', (string) $url );
	}

	/**
	 * Remove the JPEG copy when its attachment is deleted.
	 *
	 * @param int $att_id Attachment ID.
	 */
	public static function delete_converted_image( $att_id ) {
		$cached = get_post_meta( $att_id, '_rem_kyero_jpeg', true );
		if ( $cached ) {
			$uploads = wp_get_upload_dir();
			wp_delete_file( trailingslashit( $uploads['basedir'] ) . $cached );
		}
	}

	/**
	 * Plain-text description, paragraphs kept as line breaks.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function description( $post_id ) {
		$content = get_post_field( 'post_content', $post_id, 'raw' );
		$content = strip_shortcodes( $content );
		// Page builder shortcodes that are not registered in this request.
		$content = preg_replace( '/\[\/?[a-z][a-z0-9_\-]*(?:\s[^\]]*)?\]/i', '', $content );
		$content = preg_replace( '#<br\s*/?>|</p>|</li>|</h[1-6]>#i', "\n", $content );
		$content = $this->text( $content, true );
		return trim( preg_replace( "/\n{3,}/", "\n\n", $content ) );
	}

	/**
	 * Warn about missing elements Kyero requires.
	 *
	 * @param int   $post_id Property ID.
	 * @param array $data    Kyero data.
	 */
	private function validate( $post_id, $data ) {
		$missing = array();
		foreach ( array( 'price', 'type', 'town', 'province' ) as $required ) {
			if ( '' === (string) $data[ $required ] ) {
				$missing[] = $required;
			}
		}
		if ( empty( $data['images']['image'] ) ) {
			$missing[] = 'images';
		}
		if ( ! empty( $missing ) && count( $this->stats['warnings'] ) < 50 ) {
			$this->stats['warnings'][ $post_id ] = $missing;
		}
	}

	/**
	 * Recursively write an element. Arrays become child elements, lists
	 * repeat the element, "@name" keys become attributes and empty values
	 * are omitted.
	 *
	 * @param XMLWriter $xml   Writer.
	 * @param string    $name  Element name.
	 * @param mixed     $value Value.
	 */
	private function write( XMLWriter $xml, $name, $value ) {
		if ( is_array( $value ) ) {
			if ( empty( $value ) ) {
				return;
			}
			if ( wp_is_numeric_array( $value ) ) {
				foreach ( $value as $item ) {
					$this->write( $xml, $name, $item );
				}
				return;
			}
			$children = array_filter( $value, array( $this, 'has_value' ) );
			if ( empty( $children ) ) {
				return;
			}
			$xml->startElement( $name );
			foreach ( $children as $key => $child ) {
				if ( '@' === substr( $key, 0, 1 ) ) {
					$xml->writeAttribute( substr( $key, 1 ), (string) $child );
				}
			}
			foreach ( $children as $key => $child ) {
				if ( '@' !== substr( $key, 0, 1 ) ) {
					$this->write( $xml, $key, $child );
				}
			}
			$xml->endElement();
			return;
		}

		if ( $this->has_value( $value ) ) {
			$xml->writeElement( $name, (string) $value );
		}
	}

	/**
	 * Does a value produce output?
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private function has_value( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				if ( '@' !== substr( (string) $key, 0, 1 ) && $this->has_value( $child ) ) {
					return true;
				}
			}
			return false;
		}
		return null !== $value && '' !== (string) $value;
	}

	/**
	 * Clean text for XML: no tags, decoded entities, valid UTF-8 only.
	 *
	 * @param mixed $value     Value.
	 * @param bool  $multiline Keep new lines.
	 * @return string
	 */
	public function text( $value, $multiline = false ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( array_map( 'strval', $value ) ) );
		}
		$value = html_entity_decode( wp_strip_all_tags( (string) $value, ! $multiline ), ENT_QUOTES, 'UTF-8' );
		$value = wp_check_invalid_utf8( $value, true );
		$value = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $value );
		return trim( $multiline ? preg_replace( "/[ \t]+/", ' ', $value ) : preg_replace( '/\s+/', ' ', $value ) );
	}

	/**
	 * Area in m², converting from the REM area unit.
	 *
	 * @param mixed $value Raw area.
	 * @return string
	 */
	private function area( $value ) {
		$number = REM_WPAI_Helpers::to_number( $value );
		if ( ! $number ) {
			return '';
		}
		return (string) round( $number * self::area_factor() );
	}

	/**
	 * Multiplier converting the REM area unit to m².
	 *
	 * @return float
	 */
	public static function area_factor() {
		$unit = REM_WPAI_Helpers::normalize( REM_WPAI_Helpers::option( 'properties_area_unit', 'Sq Ft' ) );
		if ( preg_match( '/f(ee)?t|sqft/', $unit ) ) {
			return 0.09290304;
		}
		if ( preg_match( '/y(ar)?d/', $unit ) ) {
			return 0.83612736;
		}
		if ( false !== strpos( $unit, 'acre' ) ) {
			return 4046.8564224;
		}
		if ( preg_match( '/hectare|\bha\b/', $unit ) ) {
			return 10000;
		}
		return apply_filters( 'rem_kyero_area_factor', 1, $unit );
	}

	/**
	 * Kyero 0/1 flag.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function flag( $value ) {
		return REM_WPAI_Helpers::is_truthy( $value ) ? '1' : '0';
	}

	/**
	 * <location> with both coordinates, or nothing: Kyero rejects one without the other.
	 *
	 * @param mixed $lat Raw latitude (may also hold "lat, lng").
	 * @param mixed $lng Raw longitude.
	 * @return array
	 */
	private function location( $lat, $lng ) {
		$lat = trim( (string) $lat );
		$lng = trim( (string) $lng );
		if ( '' === $lng && preg_match( '/^\s*(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)\s*$/', $lat, $m ) ) {
			$lat = $m[1];
			$lng = $m[2];
		}
		$lat = $this->coordinate( $lat, 90 );
		$lng = $this->coordinate( $lng, 180 );
		if ( '' === $lat || '' === $lng ) {
			return array();
		}
		return array(
			'latitude'  => $lat,
			'longitude' => $lng,
		);
	}

	/**
	 * Coordinate with dot decimals, within -$max..$max.
	 *
	 * @param string $value Raw value.
	 * @param int    $max   Absolute limit (90 or 180).
	 * @return string
	 */
	private function coordinate( $value, $max ) {
		$value = trim( $value );
		if ( false === strpos( $value, '.' ) && 1 === substr_count( $value, ',' ) ) {
			$value = str_replace( ',', '.', $value );
		}
		if ( ! is_numeric( $value ) || abs( (float) $value ) > $max || 0.0 === (float) $value ) {
			return '';
		}
		return $value;
	}

	/**
	 * Does a URL match Kyero's <video_url> pattern (YouTube or Vimeo)?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_kyero_video( $url ) {
		return (bool) preg_match( '#^https?://.*(youtu\.?be|vimeo).*(/|=).+$#', (string) $url );
	}

	/**
	 * Energy ratings: A-G, or X when exempt/unknown.
	 *
	 * @param string $consumption Raw consumption rating.
	 * @param string $emissions   Raw emissions rating.
	 * @return array
	 */
	private function energy( $consumption, $emissions ) {
		if ( '' === trim( (string) $consumption ) && '' === trim( (string) $emissions ) ) {
			return array();
		}
		$grade = function ( $value ) {
			$value = strtoupper( substr( trim( (string) $value ), 0, 1 ) );
			return in_array( $value, array( 'A', 'B', 'C', 'D', 'E', 'F', 'G' ), true ) ? $value : 'X';
		};
		return array(
			'consumption' => $grade( $consumption ),
			'emissions'   => $grade( $emissions ),
		);
	}

	/**
	 * First URL found in a value (REM video fields may contain embed code).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function url( $value ) {
		if ( preg_match( '#https?://[^\s"\'<>]+#i', (string) $value, $m ) ) {
			return esc_url_raw( $m[0] );
		}
		return '';
	}

	/**
	 * Free the in-memory object cache between batches so long builds stay lean.
	 * Skipped with a persistent object cache, where flushing would be global.
	 */
	private function flush_runtime_cache() {
		if ( ! wp_using_ext_object_cache() && function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Phone number with only digits and a leading +.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function phone( $value ) {
		$value = trim( (string) $value );
		$plus  = ( '+' === substr( $value, 0, 1 ) ) ? '+' : '';
		return $plus . preg_replace( '/\D/', '', $value );
	}
}
