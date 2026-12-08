<?php
/**
 * Bin location on orders (3.53.0).
 *
 * The shelf a sold product is picked from, under its line on WooCommerce's
 * order screen, beside the SKU WooCommerce prints there.
 *
 * - "Bin location field" (Settings, beside "eBay SKU Maps To") says which
 *   product field holds the shop's bins: TCGiant's own BIN field
 *   (_bin_location, since 1.4.6) unless the shop chooses another - a field
 *   another plugin or a snippet keeps them in.
 * - Each new product line of an order is given the field's value as it was
 *   at the sale (_tcgiant_bin_location, hidden item meta): the variation's
 *   own value, else its product's. Nothing is stored when it is empty. It is
 *   written in woocommerce_before_order_item_object_save, which every save of
 *   an order item runs before the item is written - checkout (classic and
 *   blocks), an eBay order this plugin imports, an order made or added to in
 *   the admin, the REST API - so the value goes in with the item's own
 *   write, and nothing saves a second time.
 * - The order screen prints "Bin location: %s" from it, under the SKU
 *   (woocommerce_before_order_itemmeta, which only WooCommerce's admin order
 *   items template runs). A line with none - an order from before 3.53.0, or
 *   a field chosen since - shows the product's value now, labelled
 *   "Bin location (now): %s": the product may have moved since.
 * - The plugin's own item meta is hidden there (woocommerce_hidden_order_itemmeta),
 *   and an imported eBay order's _ebay_item_id reads "eBay item number".
 *
 * Nothing here is ever sent to eBay, and nothing is shown to a customer: the
 * item meta starts with an underscore, which WooCommerce leaves out of
 * emails, My Account, the thank-you page and the Store API, and the line is
 * printed by an admin-only hook.
 *
 * @package TCGiant_Sync
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TCGiant_Sync_Bin_Location class.
 */
class TCGiant_Sync_Bin_Location {

	/** The setting: the product field (post meta key) that holds the shop's bins. */
	const SETTING = 'bin_location_field';

	/** What the Settings form's text box posts for "Another field": read with SETTING, never stored. */
	const TYPED_SETTING = 'bin_location_field_typed';

	/** The list's "Another field (type its key)": no key the list offers can be it. */
	const OTHER = '*other*';

	/** TCGiant's own BIN field (since 1.4.6), the default. */
	const DEFAULT_FIELD = '_bin_location';

	/** On a product line of an order: the bin as it was when the line was made. */
	const ITEM_META = '_tcgiant_bin_location';

	/** The Settings screen's list of fields, kept for an hour. */
	const CHOICES_TRANSIENT = 'tcgiant_sync_bin_fields';

	/** How long the list is kept. */
	const CHOICES_TTL = 3600;

	/** The most fields the list offers. */
	const MAX_CHOICES = 20;

	/** An example value is cut to this many characters. */
	const EXAMPLE_CHARS = 40;

	/** A key typed for "Another field". \z, not $, which lets a final line break through. */
	const KEY_PATTERN = '/^[A-Za-z0-9_\-]{1,191}\z/';

	/** The words a field's key holds to be offered, case ignored. */
	const WORDS = array( 'bin', 'location', 'shelf', 'aisle', 'rack' );

	/**
	 * The starts of the product meta keys this plugin writes for itself:
	 * never offered (_bin_location, the shop's own field, is).
	 */
	const OWN_PREFIXES = array( '_ebay_', '_tcgiant_', '_tpl_', '_blk_' );

	/**
	 * WooCommerce's and WordPress's own product meta keys: never offered.
	 * None holds one of WORDS today; the list keeps one added later out.
	 */
	const CORE_KEYS = array(
		'_sku', '_global_unique_id', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to',
		'_price', 'total_sales', '_tax_status', '_tax_class', '_manage_stock', '_stock', '_stock_status', '_backorders',
		'_low_stock_amount', '_sold_individually', '_weight', '_length', '_width', '_height', '_upsell_ids',
		'_crosssell_ids', '_purchase_note', '_default_attributes', '_product_attributes', '_virtual', '_downloadable',
		'_downloadable_files', '_download_limit', '_download_expiry', '_product_image_gallery', '_thumbnail_id',
		'_wc_average_rating', '_wc_rating_count', '_wc_review_count', '_variation_description', '_product_version',
		'_product_url', '_button_text', '_children', '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date',
		'_wp_page_template', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug',
	);

	/**
	 * The plugin's own order item meta, hidden on the order screen: the bin
	 * stored at the sale, a website sale's stock push to eBay (queued, and
	 * when it reached eBay), and the feedback record for an eBay order's line.
	 */
	const HIDDEN_ITEM_META = array( '_tcgiant_bin_location', '_tcgiant_ebay_push_queued', '_tcgiant_ebay_push', '_tcgiant_ebay_feedback' );

	/** An imported eBay order's line: its listing, relabelled on the order screen. */
	const EBAY_ITEM_META = '_ebay_item_id';

	/**
	 * Hooks, on every request: an order is made at checkout, by the REST API,
	 * by an eBay import from WP-Cron or Action Scheduler, and in the admin.
	 */
	public static function register() {
		add_action( 'woocommerce_before_order_item_object_save', array( __CLASS__, 'snapshot' ), 10, 1 );
		add_action( 'woocommerce_before_order_itemmeta', array( __CLASS__, 'print_admin_line' ), 10, 3 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hidden_item_meta' ) );
		add_filter( 'woocommerce_order_item_display_meta_key', array( __CLASS__, 'display_meta_key' ), 10, 3 );
	}

	/**
	 * The field the shop's bins are in.
	 *
	 * @return string
	 */
	public static function field() {
		$settings = get_option( 'tcgiant_sync_ebay_settings', array() );
		$field    = is_array( $settings ) && isset( $settings[ self::SETTING ] ) && is_string( $settings[ self::SETTING ] ) ? $settings[ self::SETTING ] : '';
		return self::usable_key( $field ) ? $field : self::DEFAULT_FIELD;
	}

	/**
	 * A product's bin now: the variation's own, else its product's ('' for none).
	 *
	 * @param int $product_id   The product (a variation's parent).
	 * @param int $variation_id The variation, or 0.
	 * @return string
	 */
	public static function current_value( $product_id, $variation_id = 0 ) {
		$field = self::field();
		foreach ( array( (int) $variation_id, (int) $product_id ) as $id ) {
			if ( $id > 0 ) {
				$value = self::text( get_post_meta( $id, $field, true ) );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}
		return '';
	}

	/**
	 * woocommerce_before_order_item_object_save: a new product line takes the
	 * bin as it is now. Added to the item before WooCommerce writes it, so it
	 * is written with the item: no save of its own, and no second save. A
	 * line already saved, or one that carries a bin already (a copy), keeps
	 * what it has; a refund's line takes none.
	 *
	 * @param object $item The order item being saved.
	 */
	public static function snapshot( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product || $item->get_id() ) {
			return;
		}
		try {
			if ( '' !== self::text( $item->get_meta( self::ITEM_META ) ) || '' !== self::text( $item->get_meta( '_refunded_item_id' ) ) ) {
				return;
			}
			$value = self::current_value( (int) $item->get_product_id(), (int) $item->get_variation_id() );
			if ( '' !== $value ) {
				$item->add_meta_data( self::ITEM_META, $value, true );
			}
		} catch ( Throwable $e ) {
			// An order is never stopped for a bin.
			if ( class_exists( 'TCGiant_Sync_Logger' ) ) {
				TCGiant_Sync_Logger::warning( 'Bin location: not stored on an order line (' . $e->getMessage() . ').' );
			}
		}
	}

	/**
	 * woocommerce_before_order_itemmeta (WooCommerce's admin order items
	 * template, under the SKU): "Bin location: %s", from the line; or the
	 * product's now, "Bin location (now): %s". Nothing when there is none.
	 *
	 * @param int    $item_id The item's ID.
	 * @param object $item    The item.
	 * @param mixed  $product The item's product, or null.
	 */
	public static function print_admin_line( $item_id, $item, $product = null ) {
		$line = self::admin_line( $item );
		if ( '' !== $line ) {
			echo '<div class="wc-order-item-sku tc-bin-location">' . esc_html( $line ) . '</div>';
		}
	}

	/**
	 * The words print_admin_line() prints for a line, unescaped ('' for none).
	 *
	 * @param object $item The item.
	 * @return string
	 */
	public static function admin_line( $item ) {
		if ( ! is_admin() || ! $item instanceof WC_Order_Item_Product ) {
			return '';
		}
		$stored = self::text( $item->get_meta( self::ITEM_META ) );
		if ( '' !== $stored ) {
			/* translators: %s: the bin location stored on the order line at the sale. */
			return sprintf( __( 'Bin location: %s', 'tcgiant-sync' ), $stored );
		}
		$now = self::current_value( (int) $item->get_product_id(), (int) $item->get_variation_id() );
		if ( '' === $now ) {
			return '';
		}
		/* translators: %s: the product's bin location now; it may have moved since the sale. */
		return sprintf( __( 'Bin location (now): %s', 'tcgiant-sync' ), $now );
	}

	/**
	 * woocommerce_hidden_order_itemmeta: the plugin's own item meta.
	 *
	 * @param mixed $keys The keys hidden so far.
	 * @return array
	 */
	public static function hidden_item_meta( $keys ) {
		return array_values( array_unique( array_merge( is_array( $keys ) ? $keys : array(), self::HIDDEN_ITEM_META ) ) );
	}

	/**
	 * woocommerce_order_item_display_meta_key: an imported eBay order's
	 * _ebay_item_id reads "eBay item number" on the admin screens.
	 *
	 * @param string $display_key The label.
	 * @param mixed  $meta        The meta (key, value).
	 * @param mixed  $item        The item.
	 * @return string
	 */
	public static function display_meta_key( $display_key, $meta = null, $item = null ) {
		if ( is_admin() && is_object( $meta ) && isset( $meta->key ) && self::EBAY_ITEM_META === $meta->key ) {
			return __( 'eBay item number', 'tcgiant-sync' );
		}
		return $display_key;
	}

	/**
	 * The fields the Settings list offers, most used first: each a
	 * array( 'key', 'count' of products and variations with a value, an
	 * 'example' value cut to EXAMPLE_CHARS, '' for none ). Read once an hour,
	 * only when the Settings screen is drawn.
	 *
	 * @return array[]
	 */
	public static function choices() {
		$cached = get_transient( self::CHOICES_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$choices = self::filter_rows( self::read_choices() );
		set_transient( self::CHOICES_TRANSIENT, $choices, self::CHOICES_TTL );
		return $choices;
	}

	/**
	 * The one query behind choices(): the product meta keys holding one of
	 * WORDS, on products and variations not in the Trash, with how many have
	 * a value and the first value. One pass over those products' meta; the
	 * key's LIKE cannot use an index.
	 *
	 * @return array
	 */
	public static function read_choices() {
		global $wpdb;
		$args  = array();
		$words = array();
		foreach ( self::WORDS as $word ) {
			$words[] = 'LOWER( pm.meta_key ) LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $word ) . '%';
		}
		$own = array();
		foreach ( self::OWN_PREFIXES as $prefix ) {
			$own[]  = 'SUBSTR( pm.meta_key, 1, ' . strlen( $prefix ) . ' ) <> %s';
			$args[] = $prefix;
		}
		$args = array_merge( $args, self::CORE_KEYS );
		$sql  = "SELECT pm.meta_key AS meta_key,
				COUNT( DISTINCT CASE WHEN pm.meta_value <> '' THEN pm.post_id END ) AS filled,
				MIN( CASE WHEN pm.meta_value <> '' THEN SUBSTR( pm.meta_value, 1, 200 ) END ) AS example
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE p.post_type IN ( 'product', 'product_variation' )
				AND p.post_status <> 'trash'
				AND ( " . implode( ' OR ', $words ) . ' )
				AND ' . implode( ' AND ', $own ) . '
				AND pm.meta_key NOT IN ( ' . implode( ', ', array_fill( 0, count( self::CORE_KEYS ), '%s' ) ) . ' )
			GROUP BY pm.meta_key
			ORDER BY filled DESC, pm.meta_key ASC
			LIMIT ' . (int) self::MAX_CHOICES;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared here; cached by choices().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The query's rows as choices: each key checked again (a word, not the
	 * plugin's own, not WooCommerce's), its count, its example cut and left
	 * out when it looks like serialized data. Most used first, at most
	 * MAX_CHOICES.
	 *
	 * @param array $rows Rows of meta_key, filled, example.
	 * @return array[]
	 */
	public static function filter_rows( array $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			$key = isset( $row['meta_key'] ) && is_string( $row['meta_key'] ) ? $row['meta_key'] : '';
			if ( ! self::offered( $key ) || isset( $out[ $key ] ) ) {
				continue;
			}
			$out[ $key ] = array(
				'key'     => $key,
				'count'   => max( 0, (int) ( $row['filled'] ?? 0 ) ),
				'example' => self::example( $row['example'] ?? '' ),
			);
		}
		$out = array_values( $out );
		usort( $out, function ( $a, $b ) {
			return $b['count'] === $a['count'] ? strcmp( $a['key'], $b['key'] ) : $b['count'] - $a['count'];
		} );
		return array_slice( $out, 0, self::MAX_CHOICES );
	}

	/**
	 * Whether a key may be offered: it holds one of WORDS, and is neither the
	 * plugin's own (but _bin_location) nor WooCommerce's or WordPress's.
	 *
	 * @param string $key The meta key.
	 * @return bool
	 */
	public static function offered( $key ) {
		if ( ! self::usable_key( $key ) || ! preg_match( '/' . implode( '|', self::WORDS ) . '/i', $key ) ) {
			return false;
		}
		if ( self::DEFAULT_FIELD === $key ) {
			return true;
		}
		foreach ( self::OWN_PREFIXES as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return false;
			}
		}
		return ! in_array( $key, self::CORE_KEYS, true );
	}

	/**
	 * An example value for the list: one line, cut to EXAMPLE_CHARS, '' when
	 * it looks like serialized data. Escaped where it is printed.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function example( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( '' === $value || self::looks_serialized( $value ) ) {
			return '';
		}
		$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value ) );
		$long  = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
		if ( $long > self::EXAMPLE_CHARS ) {
			$value = ( function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::EXAMPLE_CHARS, 'UTF-8' ) : substr( $value, 0, self::EXAMPLE_CHARS ) ) . '…';
		}
		return $value;
	}

	/**
	 * Whether a value looks like PHP's serialized data (an array, an object, a
	 * string, a number, a boolean or null, whole or cut short).
	 *
	 * @param string $value The value.
	 * @return bool
	 */
	public static function looks_serialized( $value ) {
		return 1 === preg_match( '/^(?:[aOC]:\d+:[{"]|s:\d+:"|[idb]:[^;]*;$|N;$)/', trim( (string) $value ) );
	}

	/**
	 * The setting, as a save gives it: the list's choice, or for "Another
	 * field" the key typed - letters, numbers, _ and - only, 1 to 191. A
	 * choice the list offered (as it was last read), or the field already
	 * stored, is taken as it is. Anything else is refused, and the stored
	 * field stays.
	 *
	 * @param mixed  $chosen  What the list posted.
	 * @param mixed  $typed   What the text box posted.
	 * @param string $stored  The field stored now, or ''.
	 * @return array array( 'value' => the field to store, '' for none; 'refused' => why, '' if taken ).
	 */
	public static function sanitize_choice( $chosen, $typed, $stored ) {
		$stored = self::usable_key( $stored ) ? (string) $stored : '';
		$chosen = is_scalar( $chosen ) ? trim( (string) $chosen ) : '';
		if ( self::OTHER === $chosen ) {
			$key = is_scalar( $typed ) ? trim( (string) $typed ) : '';
			if ( 1 === preg_match( self::KEY_PATTERN, $key ) ) {
				return array( 'value' => $key, 'refused' => '' );
			}
			$why = '' === $key
				? 'no field key was typed for "Another field"'
				: sprintf( '"%s" is not a field key (letters, numbers, _ and - only, up to 191)', self::example( $key ) );
			return array( 'value' => $stored, 'refused' => $why );
		}
		if ( $chosen === $stored && '' !== $stored ) {
			return array( 'value' => $stored, 'refused' => '' );
		}
		if ( 1 === preg_match( self::KEY_PATTERN, $chosen ) ) {
			return array( 'value' => $chosen, 'refused' => '' );
		}
		$offered = get_transient( self::CHOICES_TRANSIENT );
		if ( self::usable_key( $chosen ) && is_array( $offered ) && in_array( $chosen, array_column( $offered, 'key' ), true ) ) {
			return array( 'value' => $chosen, 'refused' => '' );
		}
		return array( 'value' => $stored, 'refused' => '' === $chosen ? 'no field was chosen' : 'that field is no longer in the list; choose it again' );
	}

	/**
	 * The Settings field: the list, "Another field" and its text box.
	 *
	 * @param array $settings The stored settings.
	 */
	public static function render_setting( array $settings ) {
		$current = isset( $settings[ self::SETTING ] ) && self::usable_key( $settings[ self::SETTING ] ) ? (string) $settings[ self::SETTING ] : self::DEFAULT_FIELD;
		$choices = self::choices();
		$keys    = array_column( $choices, 'key' );
		$own     = array( 'key' => self::DEFAULT_FIELD, 'count' => 0, 'example' => '' );
		foreach ( $choices as $choice ) {
			if ( self::DEFAULT_FIELD === $choice['key'] ) {
				$own = $choice;
			}
		}
		$listed = in_array( $current, $keys, true ) || self::DEFAULT_FIELD === $current;
		?>
		<div class="tc-field" id="tc-bin-location-field">
			<label class="tc-label" for="tc_bin_location_field"><?php esc_html_e( 'Bin Location Field', 'tcgiant-sync' ); ?></label>
			<select name="tcgiant_sync_ebay_settings[<?php echo esc_attr( self::SETTING ); ?>]" id="tc_bin_location_field" class="tc-select">
				<option value="<?php echo esc_attr( self::DEFAULT_FIELD ); ?>" <?php selected( $listed ? $current : '', self::DEFAULT_FIELD ); ?>><?php echo esc_html( self::choice_label( $own, true ) ); ?></option>
				<?php foreach ( $choices as $choice ) : ?>
					<?php if ( self::DEFAULT_FIELD !== $choice['key'] ) : ?>
						<option value="<?php echo esc_attr( $choice['key'] ); ?>" <?php selected( $listed ? $current : '', $choice['key'] ); ?>><?php echo esc_html( self::choice_label( $choice, false ) ); ?></option>
					<?php endif; ?>
				<?php endforeach; ?>
				<option value="<?php echo esc_attr( self::OTHER ); ?>" <?php selected( $listed ? '' : self::OTHER, self::OTHER ); ?>><?php esc_html_e( 'Another field (type its key)', 'tcgiant-sync' ); ?></option>
			</select>
			<input type="text" class="tc-input" style="margin-top:6px;max-width:320px;" maxlength="191" name="tcgiant_sync_ebay_settings[<?php echo esc_attr( self::TYPED_SETTING ); ?>]" id="tc_bin_location_field_typed" value="<?php echo esc_attr( $listed ? '' : $current ); ?>" placeholder="<?php esc_attr_e( 'For Another field: its key, e.g. _my_bin', 'tcgiant-sync' ); ?>" aria-label="<?php esc_attr_e( 'Another field\'s key', 'tcgiant-sync' ); ?>">
			<p class="tc-hint"><?php esc_html_e( 'The product field that holds your bin locations. Each product sold shows it under its SKU on the WooCommerce order screen, as it was at the sale, and products on the Listings screen\'s Sold view show it too. If your bins are in another plugin\'s field, choose it here. Only the order screen shows it: never your customers, and never eBay.', 'tcgiant-sync' ); ?></p>
		</div>
		<?php
	}

	/**
	 * A choice's words in the list.
	 *
	 * @param array $choice The choice.
	 * @param bool  $own    Whether it is TCGiant's own BIN field.
	 * @return string
	 */
	private static function choice_label( array $choice, $own ) {
		$name = $own
			/* translators: %s: TCGiant's BIN field's meta key, _bin_location. */
			? sprintf( __( 'TCGiant\'s BIN field (%s)', 'tcgiant-sync' ), $choice['key'] )
			: $choice['key'];
		if ( $choice['count'] < 1 ) {
			return $name . ' - ' . __( 'no products have a value', 'tcgiant-sync' );
		}
		/* translators: %s: how many products have a value in the field. */
		$count = sprintf( _n( '%s product', '%s products', (int) $choice['count'], 'tcgiant-sync' ), number_format_i18n( (int) $choice['count'] ) );
		if ( '' !== $choice['example'] ) {
			/* translators: %s: one value from the field. */
			$count .= ', ' . sprintf( __( 'e.g. %s', 'tcgiant-sync' ), $choice['example'] );
		}
		return $name . ' - ' . $count;
	}

	/**
	 * A meta value as text: a string or a number, trimmed; '' for anything else.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	private static function text( $value ) {
		return is_scalar( $value ) && ! is_bool( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * A key that can name a post meta field: a string of 1 to 191
	 * characters, none of them a control character.
	 *
	 * @param mixed $key The key.
	 * @return bool
	 */
	private static function usable_key( $key ) {
		return is_string( $key ) && '' !== $key && strlen( $key ) <= 191 && ! preg_match( '/[\x00-\x1F\x7F]/', $key ) && trim( $key ) === $key;
	}
}
