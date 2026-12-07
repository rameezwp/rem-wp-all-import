<?php
/**
 * Kyero admin screen (Properties > Kyero Feed) and per-property exclude box.
 */

defined( 'ABSPATH' ) || exit;

class REM_Kyero_Admin {

	const PAGE = 'rem-kyero-feed';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_post_rem_kyero_action', array( __CLASS__, 'handle_action' ) );
		add_action( 'add_meta_boxes_rem_property', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_rem_property', array( __CLASS__, 'save_meta_box' ), 5 );
		add_filter( 'plugin_action_links_' . plugin_basename( REM_WPAI_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=rem_property',
			__( 'Kyero Feed', 'rem-importer-wp-all-import' ),
			__( 'Kyero Feed', 'rem-importer-wp-all-import' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * @param array $links Plugin action links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Kyero Feed', 'rem-importer-wp-all-import' ) . '</a>' );
		return $links;
	}

	/**
	 * @return string
	 */
	private static function page_url() {
		return admin_url( 'edit.php?post_type=rem_property&page=' . self::PAGE );
	}

	public static function register_setting() {
		register_setting( self::PAGE, REM_Kyero_Settings::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array( __CLASS__, 'sanitize' ),
		) );
	}

	/**
	 * Sanitize the settings form. The feed key is not part of the form and is kept.
	 *
	 * @param array $input Submitted values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input   = is_array( $input ) ? $input : array();
		$current = get_option( REM_Kyero_Settings::OPTION, array() );
		$yes_no  = function ( $key ) use ( $input ) {
			return ( isset( $input[ $key ] ) && 'yes' === $input[ $key ] ) ? 'yes' : 'no';
		};
		$text    = function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) ? sanitize_text_field( wp_unslash( $input[ $key ] ) ) : '';
		};
		$map     = function ( $key, $callback ) use ( $input ) {
			$out = array();
			if ( isset( $input[ $key ] ) && is_array( $input[ $key ] ) ) {
				foreach ( wp_unslash( $input[ $key ] ) as $from => $to ) {
					$to = call_user_func( $callback, $to );
					if ( '' !== $to ) {
						$out[ sanitize_text_field( $from ) ] = $to;
					}
				}
			}
			return $out;
		};

		$language = $text( 'language' );

		return array(
			// The form never sends the key; REM_Kyero_Settings::regenerate_key() does.
			'feed_key'         => ! empty( $input['feed_key'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $input['feed_key'] ) : ( isset( $current['feed_key'] ) ? $current['feed_key'] : '' ),
			'enabled'          => $yes_no( 'enabled' ),
			'language'         => in_array( $language, REM_Kyero_Settings::$languages, true ) ? $language : 'en',
			'multilingual'     => $yes_no( 'multilingual' ),
			'currency'         => strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', $text( 'currency' ) ), 0, 3 ) ),
			'include_featured' => $yes_no( 'include_featured' ),
			'include_tags'     => $yes_no( 'include_tags' ),
			'exclude_statuses' => isset( $input['exclude_statuses'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $input['exclude_statuses'] ) ) : array(),
			'default_country'  => $text( 'default_country' ),
			'default_province' => $text( 'default_province' ),
			'default_town'     => $text( 'default_town' ),
			'contact_source'   => ( 'site' === $text( 'contact_source' ) ) ? 'site' : 'agent',
			'contact_email'    => sanitize_email( $text( 'contact_email' ) ),
			'contact_phone'    => $text( 'contact_phone' ),
			'contact_whatsapp' => $text( 'contact_whatsapp' ),
			'types'            => $map( 'types', function ( $v ) {
				return strtolower( sanitize_text_field( $v ) );
			} ),
			'purposes'         => $map( 'purposes', function ( $v ) {
				return in_array( $v, array( 'sale', 'month', 'week' ), true ) ? $v : '';
			} ),
			'fields'           => $map( 'fields', function ( $v ) {
				return null !== REM_WPAI_Helpers::field( $v ) ? $v : '';
			} ),
			'import_images'    => $yes_no( 'import_images' ),
		);
	}

	/**
	 * Rebuild / download / reset key buttons.
	 */
	public static function handle_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rem-importer-wp-all-import' ) );
		}
		check_admin_referer( 'rem_kyero_action' );

		$do     = isset( $_REQUEST['do'] ) ? sanitize_key( $_REQUEST['do'] ) : '';
		$notice = '';

		switch ( $do ) {
			case 'download':
				REM_Kyero_Feed::send( true );
				break;

			case 'rebuild':
				$result = REM_Kyero_Feed::rebuild();
				$notice = is_wp_error( $result ) ? 'error' : 'rebuilt';
				break;

			case 'reset_key':
				REM_Kyero_Settings::regenerate_key();
				REM_Kyero_Feed::rebuild();
				$notice = 'key';
				break;
		}

		wp_safe_redirect( add_query_arg( 'rem_kyero_notice', $notice, self::page_url() ) );
		exit;
	}

	/**
	 * Admin URL running an action.
	 *
	 * @param string $do Action.
	 * @return string
	 */
	private static function action_url( $do ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=rem_kyero_action&do=' . $do ), 'rem_kyero_action' );
	}

	/**
	 * Settings page.
	 */
	public static function render() {
		$s       = REM_Kyero_Settings::all();
		$status  = REM_Kyero_Feed::status();
		$name    = REM_Kyero_Settings::OPTION;
		$notice  = isset( $_GET['rem_kyero_notice'] ) ? sanitize_key( $_GET['rem_kyero_notice'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$fields  = REM_WPAI_Helpers::property_fields();
		$types   = REM_WPAI_Helpers::field_options( 'property_type' );
		$purpose = REM_WPAI_Helpers::field_options( 'property_purpose' );
		$states  = REM_WPAI_Helpers::field_options( 'property_status' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Kyero Feed', 'rem-importer-wp-all-import' ); ?></h1>

			<?php if ( 'rebuilt' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Feed rebuilt.', 'rem-importer-wp-all-import' ); ?></p></div>
			<?php elseif ( 'key' === $notice ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A new feed URL was created. Send the new URL to Kyero; the old one no longer works.', 'rem-importer-wp-all-import' ); ?></p></div>
			<?php elseif ( 'error' === $notice && ! empty( $status['error'] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $status['error'] ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Feed', 'rem-importer-wp-all-import' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Feed URL', 'rem-importer-wp-all-import' ); ?></th>
					<td>
						<input type="text" class="large-text code" readonly value="<?php echo esc_attr( REM_Kyero_Feed::url() ); ?>" onclick="this.select();">
						<p class="description"><?php esc_html_e( 'Give this URL to Kyero. It contains a secret key; anyone with the URL can read the feed.', 'rem-importer-wp-all-import' ); ?></p>
						<?php if ( 'yes' !== $s['enabled'] ) : ?>
							<p class="description" style="color:#b32d2e;"><?php esc_html_e( 'The public feed is disabled. Enable it below.', 'rem-importer-wp-all-import' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Last build', 'rem-importer-wp-all-import' ); ?></th>
					<td>
						<?php if ( empty( $status['time'] ) ) : ?>
							<?php esc_html_e( 'Not built yet.', 'rem-importer-wp-all-import' ); ?>
						<?php else : ?>
							<?php
							printf(
								/* translators: 1: date, 2: number of properties, 3: seconds */
								esc_html__( '%1$s - %2$d properties in %3$s s', 'rem-importer-wp-all-import' ),
								esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $status['time'] ) ),
								isset( $status['exported'] ) ? (int) $status['exported'] : 0,
								esc_html( $status['duration'] )
							);
							if ( REM_Kyero_Feed::is_stale() ) {
								echo ' &mdash; <em>' . esc_html__( 'changes pending, the feed is rebuilt automatically', 'rem-importer-wp-all-import' ) . '</em>';
							}
							?>
						<?php endif; ?>
						<p>
							<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'rebuild' ) ); ?>"><?php esc_html_e( 'Rebuild now', 'rem-importer-wp-all-import' ); ?></a>
							<a class="button" href="<?php echo esc_url( self::action_url( 'download' ) ); ?>"><?php esc_html_e( 'Download XML', 'rem-importer-wp-all-import' ); ?></a>
							<a class="button" href="<?php echo esc_url( self::action_url( 'reset_key' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'The current feed URL will stop working. Continue?', 'rem-importer-wp-all-import' ) ); ?>');"><?php esc_html_e( 'Generate new URL', 'rem-importer-wp-all-import' ); ?></a>
						</p>
					</td>
				</tr>
				<?php if ( ! empty( $status['warnings'] ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Incomplete listings', 'rem-importer-wp-all-import' ); ?></th>
						<td>
							<p class="description"><?php esc_html_e( 'Kyero may reject these listings until the missing data is added:', 'rem-importer-wp-all-import' ); ?></p>
							<ul>
								<?php foreach ( $status['warnings'] as $post_id => $missing ) : ?>
									<li>
										<a href="<?php echo esc_url( get_edit_post_link( $post_id ) ); ?>"><?php echo esc_html( get_the_title( $post_id ) ? get_the_title( $post_id ) : '#' . $post_id ); ?></a>:
										<code><?php echo esc_html( implode( ', ', $missing ) ); ?></code>
									</li>
								<?php endforeach; ?>
							</ul>
						</td>
					</tr>
				<?php endif; ?>
			</table>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>

				<h2><?php esc_html_e( 'General', 'rem-importer-wp-all-import' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Public feed', 'rem-importer-wp-all-import' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enabled]" value="yes" <?php checked( $s['enabled'], 'yes' ); ?>> <?php esc_html_e( 'Serve the feed at the URL above', 'rem-importer-wp-all-import' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Description language', 'rem-importer-wp-all-import' ); ?></th>
						<td>
							<select name="<?php echo esc_attr( $name ); ?>[language]">
								<?php foreach ( REM_Kyero_Settings::$languages as $lang ) : ?>
									<option value="<?php echo esc_attr( $lang ); ?>" <?php selected( $s['language'], $lang ); ?>><?php echo esc_html( $lang ); ?></option>
								<?php endforeach; ?>
							</select>
							<p><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[multilingual]" value="yes" <?php checked( $s['multilingual'], 'yes' ); ?>> <?php esc_html_e( 'When WPML or Polylang is active, export every translation under its own language code', 'rem-importer-wp-all-import' ); ?></label></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Currency', 'rem-importer-wp-all-import' ); ?></th>
						<td>
							<input type="text" class="small-text" maxlength="3" name="<?php echo esc_attr( $name ); ?>[currency]" value="<?php echo esc_attr( $s['currency'] ); ?>" placeholder="<?php echo esc_attr( REM_WPAI_Helpers::option( 'currency', 'EUR' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Leave blank to use the Real Estate Manager currency.', 'rem-importer-wp-all-import' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Images & features', 'rem-importer-wp-all-import' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[include_featured]" value="yes" <?php checked( $s['include_featured'], 'yes' ); ?>> <?php esc_html_e( 'Put the featured image first', 'rem-importer-wp-all-import' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[include_tags]" value="yes" <?php checked( $s['include_tags'], 'yes' ); ?>> <?php esc_html_e( 'Add property tags to the feature list', 'rem-importer-wp-all-import' ); ?></label>
						</td>
					</tr>
					<?php if ( ! empty( $states ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Exclude statuses', 'rem-importer-wp-all-import' ); ?></th>
							<td>
								<?php foreach ( $states as $value => $label ) : ?>
									<label style="margin-right:12px;"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[exclude_statuses][]" value="<?php echo esc_attr( $value ); ?>" <?php checked( in_array( (string) $value, (array) $s['exclude_statuses'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Single properties can also be excluded from their edit screen.', 'rem-importer-wp-all-import' ); ?></p>
							</td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Location fallbacks', 'rem-importer-wp-all-import' ); ?></th>
						<td>
							<input type="text" name="<?php echo esc_attr( $name ); ?>[default_town]" value="<?php echo esc_attr( $s['default_town'] ); ?>" placeholder="<?php esc_attr_e( 'Town', 'rem-importer-wp-all-import' ); ?>">
							<input type="text" name="<?php echo esc_attr( $name ); ?>[default_province]" value="<?php echo esc_attr( $s['default_province'] ); ?>" placeholder="<?php esc_attr_e( 'Province', 'rem-importer-wp-all-import' ); ?>">
							<input type="text" name="<?php echo esc_attr( $name ); ?>[default_country]" value="<?php echo esc_attr( $s['default_country'] ); ?>" placeholder="<?php esc_attr_e( 'Country', 'rem-importer-wp-all-import' ); ?>">
							<p class="description"><?php esc_html_e( 'Used when a property has no city, state or country. Kyero requires town and province.', 'rem-importer-wp-all-import' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Contact details', 'rem-importer-wp-all-import' ); ?></th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[contact_source]" value="agent" <?php checked( $s['contact_source'], 'agent' ); ?>> <?php esc_html_e( "Property agent's email, mobile and WhatsApp; the values below as fallback", 'rem-importer-wp-all-import' ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $name ); ?>[contact_source]" value="site" <?php checked( $s['contact_source'], 'site' ); ?>> <?php esc_html_e( 'Always the values below', 'rem-importer-wp-all-import' ); ?></label>
							<p>
								<input type="email" name="<?php echo esc_attr( $name ); ?>[contact_email]" value="<?php echo esc_attr( $s['contact_email'] ); ?>" placeholder="<?php esc_attr_e( 'Email', 'rem-importer-wp-all-import' ); ?>">
								<input type="text" name="<?php echo esc_attr( $name ); ?>[contact_phone]" value="<?php echo esc_attr( $s['contact_phone'] ); ?>" placeholder="<?php esc_attr_e( 'Phone, e.g. 0034666555444', 'rem-importer-wp-all-import' ); ?>">
								<input type="text" name="<?php echo esc_attr( $name ); ?>[contact_whatsapp]" value="<?php echo esc_attr( $s['contact_whatsapp'] ); ?>" placeholder="<?php esc_attr_e( 'WhatsApp', 'rem-importer-wp-all-import' ); ?>">
							</p>
						</td>
					</tr>
				</table>

				<?php if ( ! empty( $types ) ) : ?>
					<h2><?php esc_html_e( 'Property types', 'rem-importer-wp-all-import' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Kyero type for each Real Estate Manager type. Also used in reverse when importing a Kyero feed.', 'rem-importer-wp-all-import' ); ?></p>
					<datalist id="rem-kyero-types">
						<?php foreach ( REM_Kyero_Settings::$kyero_types as $kyero_type ) : ?>
							<option value="<?php echo esc_attr( $kyero_type ); ?>">
						<?php endforeach; ?>
					</datalist>
					<table class="form-table" role="presentation">
						<?php foreach ( $types as $value => $label ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $label ); ?></th>
								<td><input type="text" list="rem-kyero-types" name="<?php echo esc_attr( $name ); ?>[types][<?php echo esc_attr( $value ); ?>]" value="<?php echo esc_attr( isset( $s['types'][ $value ] ) ? $s['types'][ $value ] : '' ); ?>" placeholder="<?php echo esc_attr( REM_Kyero_Settings::guess_kyero_type( $value ) ); ?>"></td>
							</tr>
						<?php endforeach; ?>
					</table>
				<?php endif; ?>

				<?php if ( ! empty( $purpose ) ) : ?>
					<h2><?php esc_html_e( 'Purposes', 'rem-importer-wp-all-import' ); ?></h2>
					<table class="form-table" role="presentation">
						<?php foreach ( $purpose as $value => $label ) : ?>
							<?php $current = isset( $s['purposes'][ $value ] ) ? $s['purposes'][ $value ] : REM_Kyero_Settings::price_freq( $value ); ?>
							<tr>
								<th scope="row"><?php echo esc_html( $label ); ?></th>
								<td>
									<select name="<?php echo esc_attr( $name ); ?>[purposes][<?php echo esc_attr( $value ); ?>]">
										<option value="sale" <?php selected( $current, 'sale' ); ?>><?php esc_html_e( 'For sale (sale)', 'rem-importer-wp-all-import' ); ?></option>
										<option value="month" <?php selected( $current, 'month' ); ?>><?php esc_html_e( 'Rent per month (month)', 'rem-importer-wp-all-import' ); ?></option>
										<option value="week" <?php selected( $current, 'week' ); ?>><?php esc_html_e( 'Rent per week (week)', 'rem-importer-wp-all-import' ); ?></option>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
					</table>
				<?php endif; ?>

				<h2><?php esc_html_e( 'Extra fields', 'rem-importer-wp-all-import' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Choose which Real Estate Manager field holds each optional Kyero value. Create missing fields with the REM fields builder.', 'rem-importer-wp-all-import' ); ?></p>
				<table class="form-table" role="presentation">
					<?php foreach ( REM_Kyero_Settings::mappable_elements() as $element => $label ) : ?>
						<?php $current = REM_Kyero_Settings::mapped_field( $element ); ?>
						<tr>
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<td>
								<select name="<?php echo esc_attr( $name ); ?>[fields][<?php echo esc_attr( $element ); ?>]">
									<option value=""><?php esc_html_e( '— Not used —', 'rem-importer-wp-all-import' ); ?></option>
									<?php foreach ( $fields as $key => $field ) : ?>
										<?php
										if ( in_array( $field['type'], array( 'upload', 'checkboxes' ), true ) ) {
											continue;
										}
										?>
										<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $current, $key ); ?>><?php echo esc_html( wp_strip_all_tags( $field['title'] ) . ' (' . $key . ')' ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>

				<h2><?php esc_html_e( 'Importing Kyero feeds', 'rem-importer-wp-all-import' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Images', 'rem-importer-wp-all-import' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[import_images]" value="yes" <?php checked( $s['import_images'], 'yes' ); ?>> <?php esc_html_e( 'Download <images> automatically in Kyero mode (skipped when images are mapped in the Property Gallery Images section)', 'rem-importer-wp-all-import' ); ?></label>
							<p class="description"><?php esc_html_e( 'In WP All Import choose Real Estate Manager Settings > Source Format > Kyero v3. Map Title (e.g. {type[1]} in {town[1]}), Content ({desc[1]/en[1]}) and use {id[1]} as the unique identifier.', 'rem-importer-wp-all-import' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public static function add_meta_box() {
		add_meta_box( 'rem-kyero', __( 'Kyero Feed', 'rem-importer-wp-all-import' ), array( __CLASS__, 'render_meta_box' ), 'rem_property', 'side', 'low' );
	}

	/**
	 * @param WP_Post $post Property.
	 */
	public static function render_meta_box( $post ) {
		wp_nonce_field( 'rem_kyero_meta', 'rem_kyero_meta_nonce' );
		$ref = get_post_meta( $post->ID, 'rem_kyero_ref', true );
		?>
		<label><input type="checkbox" name="rem_kyero_exclude" value="yes" <?php checked( get_post_meta( $post->ID, '_rem_kyero_exclude', true ), 'yes' ); ?>> <?php esc_html_e( 'Exclude from the Kyero feed', 'rem-importer-wp-all-import' ); ?></label>
		<?php if ( '' !== $ref ) : ?>
			<p class="description"><?php echo esc_html( sprintf( __( 'Kyero ref: %s', 'rem-importer-wp-all-import' ), $ref ) ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param int $post_id Property ID.
	 */
	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['rem_kyero_meta_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['rem_kyero_meta_nonce'] ), 'rem_kyero_meta' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['rem_kyero_exclude'] ) ) {
			update_post_meta( $post_id, '_rem_kyero_exclude', 'yes' );
		} else {
			delete_post_meta( $post_id, '_rem_kyero_exclude' );
		}
	}
}
