<?php
/**
 * Plugin Name:          ZoneProof – Shipping Zone Tester for WooCommerce
 * Description:          Save sample destinations and check which WooCommerce shipping zone each one matches after you change your shipping settings.
 * Version:              1.0.1
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Zignites
 * Author URI:           https://zignites.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          zoneproof
 * WC requires at least: 8.9
 * WC tested up to:      11.3
 *
 * @package ZoneProof
 */

namespace Zignites\ZoneProof;

defined( 'ABSPATH' ) || exit;

const VERSION      = '1.0.1';
const PAGE         = 'zoneproof';
const POST_TYPE    = 'zoneproof_check';
const ACTION       = 'zoneproof_change';
const DISMISS      = 'zoneproof_dismiss';
const OPTION       = 'zoneproof_status';
const META_PREFIX  = '_zoneproof_';
const MAX_CHECKS   = 100;
const MAX_LABEL    = 100;
const MAX_STATE    = 80;
const MAX_POSTCODE = 32;
const MAX_CART     = 14;
const EXPORT       = 'zoneproof_export';
const IMPORT       = 'zoneproof_import';
const MAX_IMPORT   = 102400; // Bytes. 100 checks fit in a fraction of this.
const MAX_ROW_ERRS = 10;
const CSV_COLUMNS  = array( 'label', 'country', 'state', 'postcode', 'zone', 'cart_value' );
const ROW_ERRORS   = array( 'invalid', 'invalid_state', 'invalid_cart_value', 'unknown_zone', 'ambiguous_zone' );

add_action( 'before_woocommerce_init', __NAMESPACE__ . '\\declare_wc_compatibility' );
add_action( 'init', __NAMESPACE__ . '\\register_check_type' );
add_action( 'admin_menu', __NAMESPACE__ . '\\add_menu' );
add_action( 'admin_post_' . ACTION, __NAMESPACE__ . '\\handle_change' );
add_action( 'admin_post_' . DISMISS, __NAMESPACE__ . '\\handle_dismiss' );
add_action( 'admin_post_' . EXPORT, __NAMESPACE__ . '\\handle_export' );
add_action( 'admin_post_' . IMPORT, __NAMESPACE__ . '\\handle_import' );
add_action( 'woocommerce_after_shipping_zone_object_save', __NAMESPACE__ . '\\flag_recheck' );
add_action( 'woocommerce_delete_shipping_zone', __NAMESPACE__ . '\\flag_recheck' );
add_action( 'admin_notices', __NAMESPACE__ . '\\render_change_notice' );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), __NAMESPACE__ . '\\action_links' );

/**
 * Tells WooCommerce this plugin works with HPOS and the block checkout.
 * The plugin never reads or writes orders and adds nothing to checkout.
 *
 * @return void
 */
function declare_wc_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}

/**
 * Registers the private post type that stores saved checks.
 *
 * @return void
 */
function register_check_type() {
	\register_post_type(
		POST_TYPE,
		array(
			'label'            => __( 'Shipping zone checks', 'zoneproof' ),
			'public'           => false,
			'show_ui'          => false,
			'show_in_rest'     => false,
			'rewrite'          => false,
			'query_var'        => false,
			'can_export'       => false,
			'delete_with_user' => false,
			'supports'         => array( 'title' ),
		)
	);
}

/**
 * Whether the WooCommerce shipping classes this plugin needs are loaded.
 *
 * @return bool
 */
function wc_ready() {
	return class_exists( 'WC_Shipping_Zones' ) && function_exists( 'WC' );
}

/**
 * URL of the plugin admin page.
 *
 * @return string
 */
function page_url() {
	return add_query_arg( 'page', PAGE, admin_url( 'admin.php' ) );
}

/**
 * Adds the admin page under the WooCommerce menu.
 *
 * @return void
 */
function add_menu() {
	if ( ! wc_ready() ) {
		return;
	}
	$hook = add_submenu_page(
		'woocommerce',
		__( 'ZoneProof', 'zoneproof' ),
		__( 'ZoneProof', 'zoneproof' ),
		'manage_woocommerce',
		PAGE,
		__NAMESPACE__ . '\\render_page'
	);
	if ( $hook ) {
		add_action( 'load-' . $hook, __NAMESPACE__ . '\\load_page' );
	}
}

/**
 * Runs only when the tester page loads, so assets stay off other screens.
 *
 * @return void
 */
function load_page() {
	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_assets' );
}

/**
 * States per country, for countries WooCommerce lists states for.
 *
 * @return array<string, array<string, string>>
 */
function country_states() {
	$out = array();
	foreach ( array_keys( WC()->countries->get_countries() ) as $code ) {
		$states = WC()->countries->get_states( $code );
		if ( is_array( $states ) && $states ) {
			$out[ (string) $code ] = array_map( 'wp_strip_all_tags', array_map( 'strval', $states ) );
		}
	}
	return $out;
}

/**
 * Loads the script that updates the state list when the country changes.
 *
 * @return void
 */
function enqueue_assets() {
	if ( ! wc_ready() || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	wp_enqueue_script(
		'zoneproof-admin',
		plugins_url( 'assets/admin.js', __FILE__ ),
		array(),
		VERSION,
		array( 'in_footer' => true )
	);
	$states = array_map(
		function ( $states ) {
			return (object) $states;
		},
		country_states()
	);
	$data   = array(
		'states' => (object) $states,
		'i18n'   => array(
			'any'  => __( 'Any state', 'zoneproof' ),
			'none' => __( 'No states for this country', 'zoneproof' ),
		),
	);
	wp_add_inline_script( 'zoneproof-admin', 'window.zoneproofData = ' . wp_json_encode( $data ) . ';', 'before' );
}

/**
 * Adds an "Open tester" link on the Plugins screen.
 *
 * @param array $links Existing action links.
 * @return array
 */
function action_links( $links ) {
	if ( wc_ready() && current_user_can( 'manage_woocommerce' ) ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( page_url() ), esc_html__( 'Open tester', 'zoneproof' ) )
		);
	}
	return $links;
}

/**
 * Shipping zones keyed by ID, including "Rest of the world" as zone 0.
 *
 * @return array<int, string>
 */
function zones() {
	$list = array( 0 => __( 'Rest of the world', 'zoneproof' ) );
	foreach ( \WC_Shipping_Zones::get_zones() as $zone ) {
		$list[ (int) $zone['zone_id'] ] = (string) $zone['zone_name'];
	}
	return $list;
}

/**
 * Stops the request unless the user can manage WooCommerce, and, when asked,
 * unless WooCommerce is loaded.
 *
 * @param bool $need_wc Whether the handler needs WooCommerce.
 * @return void
 */
function require_manager( $need_wc = true ) {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die(
			esc_html__( 'You are not allowed to manage shipping zone checks.', 'zoneproof' ),
			'',
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
	}
	if ( $need_wc && ! wc_ready() ) {
		wp_die(
			esc_html__( 'WooCommerce must be active to use ZoneProof.', 'zoneproof' ),
			'',
			array(
				'response'  => 400,
				'back_link' => true,
			)
		);
	}
}

/**
 * Handles the add, edit, and remove forms. Runs on admin-post.php.
 *
 * @return void
 */
function handle_change() {
	require_manager();
	check_admin_referer( ACTION );

	$input = array();
	foreach ( array( 'operation', 'check', 'label', 'country', 'state', 'postcode', 'zone', 'cart_value' ) as $key ) {
		$input[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
	}

	$args = array();
	if ( 'remove' === $input['operation'] ) {
		$notice = remove_check( $input['check'] );
	} elseif ( 'update' === $input['operation'] ) {
		$id     = absint( $input['check'] );
		$notice = $id ? save_check( $input, $id ) : 'error';
		if ( 'updated' !== $notice && 'error' !== $notice ) {
			// Keep the edit form open so the user can fix the input.
			$args['edit'] = $id;
		}
	} else {
		$notice = save_check( $input );
	}
	$args['zoneproof_notice'] = $notice;

	wp_safe_redirect( add_query_arg( $args, page_url() ) );
	exit;
}

/**
 * Validates and saves a check. Adds a new one, or updates an existing one
 * when an ID is given.
 *
 * @param array<string, string> $input Sanitized form values.
 * @param int                   $id    Check to update, or 0 to add a new one.
 * @return string Notice code.
 */
function save_check( array $input, $id = 0 ) {
	$id = absint( $id );
	if ( $id && POST_TYPE !== get_post_type( $id ) ) {
		return 'error';
	}

	$data = validate_check( $input );
	if ( is_string( $data ) ) {
		return $data;
	}

	if ( ! $id && count_checks() >= MAX_CHECKS ) {
		return 'limit';
	}

	if ( ! write_check( $data, $id ) ) {
		return 'error';
	}
	return $id ? 'updated' : 'saved';
}

/**
 * Validates check input. Used by the form and by CSV import.
 *
 * @param array<string, string>   $input Sanitized values: label, country, state, postcode, zone ID, cart_value.
 * @param array<int, string>|null $zones Current zones from zones(), or null to load them.
 * @return array<string, mixed>|string Clean check data, or an error code.
 */
function validate_check( array $input, $zones = null ) {
	$zones     = is_array( $zones ) ? $zones : zones();
	$label     = isset( $input['label'] ) ? (string) $input['label'] : '';
	$country   = isset( $input['country'] ) ? strtoupper( (string) $input['country'] ) : '';
	$state     = isset( $input['state'] ) ? strtoupper( (string) $input['state'] ) : '';
	$postcode  = isset( $input['postcode'] ) ? (string) $input['postcode'] : '';
	$zone      = isset( $input['zone'] ) ? (string) $input['zone'] : '';
	$countries = WC()->countries->get_countries();

	if (
		'' === $label
		|| mb_strlen( $label ) > MAX_LABEL
		|| ! isset( $countries[ $country ] )
		|| strlen( $state ) > MAX_STATE
		|| strlen( $postcode ) > MAX_POSTCODE
		|| ! preg_match( '/^\d+$/', $zone )
		|| ! array_key_exists( (int) $zone, $zones )
	) {
		return 'invalid';
	}

	if ( '' !== $state ) {
		$states = WC()->countries->get_states( $country );
		if ( ! is_array( $states ) || ! isset( $states[ $state ] ) ) {
			return 'invalid_state';
		}
	}

	$cart_value = parse_cart_value( isset( $input['cart_value'] ) ? $input['cart_value'] : '' );
	if ( null === $cart_value ) {
		return 'invalid_cart_value';
	}

	return array(
		'label'      => $label,
		'country'    => $country,
		'state'      => $state,
		'postcode'   => $postcode,
		'zone'       => (int) $zone,
		'cart_value' => $cart_value,
	);
}

/**
 * Stores validated check data as a new check, or over an existing one.
 *
 * @param array<string, mixed> $data Output of validate_check().
 * @param int                  $id   Check to update, or 0 to add a new one.
 * @return bool
 */
function write_check( array $data, $id = 0 ) {
	$post = array(
		'post_type'   => POST_TYPE,
		'post_status' => 'private',
		'post_title'  => $data['label'],
		'meta_input'  => array(
			META_PREFIX . 'country'    => $data['country'],
			META_PREFIX . 'state'      => $data['state'],
			META_PREFIX . 'postcode'   => $data['postcode'],
			META_PREFIX . 'zone'       => (int) $data['zone'],
			META_PREFIX . 'cart_value' => $data['cart_value'],
		),
	);
	if ( $id ) {
		$post['ID'] = absint( $id );
		$result     = wp_update_post( wp_slash( $post ), true );
	} else {
		$result = wp_insert_post( wp_slash( $post ), true );
	}
	return ! is_wp_error( $result ) && $result;
}

/**
 * A key that is the same for two checks with the same values, used to skip
 * duplicate rows on import.
 *
 * @param array<string, mixed> $check Check data.
 * @return string
 */
function check_key( array $check ) {
	$parts = array();
	foreach ( CSV_COLUMNS as $column ) {
		$parts[] = isset( $check[ $column ] ) ? (string) $check[ $column ] : '';
	}
	return implode( "\x1F", $parts );
}

/**
 * Quotes one CSV cell. Cells that a spreadsheet would run as a formula get
 * a leading apostrophe, so an exported name cannot turn into one.
 *
 * @param mixed $value Cell value.
 * @return string
 */
function csv_cell( $value ) {
	$value = (string) $value;
	if ( preg_match( '/^[=+\-@\t\r]/', $value ) ) {
		$value = "'" . $value;
	}
	return '"' . str_replace( '"', '""', $value ) . '"';
}

/**
 * Reads one CSV cell: drops the formula guard added by csv_cell(), then sanitizes.
 *
 * @param mixed $cell Raw cell from the file.
 * @return string
 */
function csv_value( $cell ) {
	$value = (string) $cell;
	if ( preg_match( "/^'[=+\\-@\t\r]/", $value ) ) {
		$value = substr( $value, 1 );
	}
	return trim( sanitize_text_field( $value ) );
}

/**
 * All saved checks as CSV, with a header row. Zones are written by name,
 * because zone IDs differ from store to store.
 *
 * @return string
 */
function export_csv() {
	$zones = zones();
	$lines = array( implode( ',', array_map( __NAMESPACE__ . '\\csv_cell', CSV_COLUMNS ) ) );
	foreach ( get_checks() as $check ) {
		$row     = array(
			$check['label'],
			$check['country'],
			$check['state'],
			$check['postcode'],
			isset( $zones[ $check['zone'] ] ) ? $zones[ $check['zone'] ] : '',
			$check['cart_value'],
		);
		$lines[] = implode( ',', array_map( __NAMESPACE__ . '\\csv_cell', $row ) );
	}
	// The byte order mark lets spreadsheet apps read accented names correctly.
	return "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n";
}

/**
 * Sends the saved checks as a CSV download.
 *
 * @return void
 */
function handle_export() {
	require_manager();
	check_admin_referer( EXPORT );
	$csv = export_csv();
	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="shipping-zone-checks-' . gmdate( 'Y-m-d' ) . '.csv"' );
	header( 'X-Content-Type-Options: nosniff' );
	echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, every cell is quoted and formula-guarded by csv_cell().
	exit;
}

/**
 * Normalizes a zone name for matching: trimmed and lowercase.
 *
 * WordPress has no fallback for mb_strtolower(), so without the mbstring
 * extension only ASCII letters are lowercased. Both sides of a match go
 * through this function, so names that match exactly still match.
 *
 * @param string $name Zone name.
 * @return string
 */
function zone_key( $name ) {
	$name = trim( wp_strip_all_tags( (string) $name ) );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
}

/**
 * Zone IDs by normalized name. A name can belong to more than one zone.
 * The English "Rest of the world" always works, so files move between
 * stores in different languages.
 *
 * @param array<int, string> $zones Current zones from zones().
 * @return array<string, int[]>
 */
function zone_lookup( array $zones ) {
	$map = array();
	foreach ( $zones as $id => $name ) {
		$map[ zone_key( $name ) ][] = (int) $id;
	}
	$rest = zone_key( 'Rest of the world' );
	if ( ! isset( $map[ $rest ] ) ) {
		$map[ $rest ] = array( 0 );
	}
	return $map;
}

/**
 * Checks an uploaded file, then imports it.
 *
 * @param array $file One entry of $_FILES.
 * @return array<string, mixed> Result, see import_csv().
 */
function import_upload( array $file ) {
	$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
	if ( UPLOAD_ERR_NO_FILE === $error ) {
		return array( 'notice' => 'import_no_file' );
	}
	$tmp  = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
	$name = isset( $file['name'] ) && is_string( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
	if (
		UPLOAD_ERR_OK !== $error
		|| '' === $tmp
		|| ! is_uploaded_file( $tmp )
		|| 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) )
	) {
		return array( 'notice' => 'import_file' );
	}
	return import_csv( $tmp );
}

/**
 * Imports checks from a CSV file. Every row is validated like the form.
 * If any row is invalid, or the file would go over the check limit, nothing
 * is saved. Rows that match a saved check, or an earlier row, are skipped.
 *
 * @param string $path Path of a readable CSV file.
 * @return array{notice: string, count?: int, skipped?: int, rows?: array<int, array{0: int, 1: string}>, errors?: int}
 */
function import_csv( $path ) {
	$path = (string) $path;
	if ( ! is_file( $path ) || ! is_readable( $path ) || filesize( $path ) > MAX_IMPORT ) {
		return array( 'notice' => 'import_file' );
	}
	try {
		$file = new \SplFileObject( $path, 'rb' );
	} catch ( \Throwable $e ) {
		return array( 'notice' => 'import_file' );
	}

	// Header row. Spreadsheet apps in some locales save with semicolons.
	$first   = (string) preg_replace( '/^\xEF\xBB\xBF/', '', (string) $file->fgets() );
	$sep     = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
	$columns = array();
	foreach ( str_getcsv( trim( $first ), $sep, '"', '' ) as $index => $name ) {
		$name = str_replace( ' ', '_', strtolower( trim( (string) $name ) ) );
		if ( in_array( $name, CSV_COLUMNS, true ) && ! isset( $columns[ $name ] ) ) {
			$columns[ $name ] = $index;
		}
	}
	foreach ( array( 'label', 'country', 'zone' ) as $required ) {
		if ( ! isset( $columns[ $required ] ) ) {
			return array( 'notice' => 'import_columns' );
		}
	}

	$zones  = zones();
	$lookup = zone_lookup( $zones );
	$seen   = array();
	foreach ( get_checks() as $check ) {
		$seen[ check_key( $check ) ] = true;
	}

	$new         = array();
	$errors      = array();
	$error_count = 0;
	$skipped     = 0;
	$rows        = 0;
	$line        = 1;
	while ( ! $file->eof() ) {
		$cells = $file->fgetcsv( $sep, '"', '' );
		++$line;
		if ( ! is_array( $cells ) || '' === trim( implode( '', array_map( 'strval', $cells ) ) ) ) {
			continue; // Blank line.
		}
		if ( ++$rows > MAX_CHECKS ) {
			return array( 'notice' => 'import_limit' );
		}

		$input = array();
		foreach ( CSV_COLUMNS as $column ) {
			$input[ $column ] = isset( $columns[ $column ], $cells[ $columns[ $column ] ] ) ? csv_value( $cells[ $columns[ $column ] ] ) : '';
		}

		$ids  = isset( $lookup[ zone_key( $input['zone'] ) ] ) ? $lookup[ zone_key( $input['zone'] ) ] : array();
		$data = null;
		if ( ! $ids ) {
			$code = 'unknown_zone';
		} elseif ( count( $ids ) > 1 ) {
			$code = 'ambiguous_zone';
		} else {
			$input['zone'] = (string) $ids[0];
			$data          = validate_check( $input, $zones );
			$code          = is_string( $data ) ? $data : '';
		}

		if ( '' !== $code || ! is_array( $data ) ) {
			++$error_count;
			if ( count( $errors ) < MAX_ROW_ERRS ) {
				$errors[] = array( $line, $code );
			}
			continue;
		}

		$key = check_key( $data );
		if ( isset( $seen[ $key ] ) ) {
			++$skipped;
			continue;
		}
		$seen[ $key ] = true;
		$new[]        = $data;
	}

	if ( $error_count ) {
		return array(
			'notice' => 'import_failed',
			'rows'   => $errors,
			'errors' => $error_count,
		);
	}
	if ( ! $new && ! $skipped ) {
		return array( 'notice' => 'import_empty' );
	}
	if ( count_checks() + count( $new ) > MAX_CHECKS ) {
		return array( 'notice' => 'import_limit' );
	}

	$count = 0;
	foreach ( $new as $data ) {
		if ( write_check( $data ) ) {
			++$count;
		}
	}
	return array(
		'notice'  => 'imported',
		'count'   => $count,
		'skipped' => $skipped,
	);
}

/**
 * Query args that carry an import result to the notice on the tester page.
 *
 * @param array<string, mixed> $result Output of import_csv().
 * @return array<string, string|int>
 */
function import_args( array $result ) {
	$args = array( 'zoneproof_notice' => isset( $result['notice'] ) ? (string) $result['notice'] : 'error' );
	if ( 'imported' === $args['zoneproof_notice'] ) {
		$args['zoneproof_count']   = isset( $result['count'] ) ? absint( $result['count'] ) : 0;
		$args['zoneproof_skipped'] = isset( $result['skipped'] ) ? absint( $result['skipped'] ) : 0;
	} elseif ( 'import_failed' === $args['zoneproof_notice'] ) {
		$rows = array();
		foreach ( isset( $result['rows'] ) ? (array) $result['rows'] : array() as $row ) {
			$rows[] = absint( $row[0] ) . '-' . sanitize_key( $row[1] );
		}
		$args['zoneproof_rows']   = implode( '.', $rows );
		$args['zoneproof_errors'] = isset( $result['errors'] ) ? absint( $result['errors'] ) : count( $rows );
	}
	return $args;
}

/**
 * Handles the CSV import form.
 *
 * @return void
 */
function handle_import() {
	require_manager();
	check_admin_referer( IMPORT );
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Checked field by field in import_upload(): tmp_name with is_uploaded_file(), name sanitized for its extension only.
	$file   = isset( $_FILES['zoneproof_file'] ) && is_array( $_FILES['zoneproof_file'] ) ? $_FILES['zoneproof_file'] : array();
	$result = import_upload( $file );
	wp_safe_redirect( add_query_arg( import_args( $result ), page_url() ) . '#zoneproof-csv' );
	exit;
}

/**
 * Validates an optional sample cart value.
 *
 * Accepts digits with up to four decimals, using a dot or a comma.
 *
 * @param string $raw Sanitized form value.
 * @return string|null Decimal string, empty string when blank, null when invalid.
 */
function parse_cart_value( $raw ) {
	$raw = trim( (string) $raw );
	if ( '' === $raw ) {
		return '';
	}
	if ( strlen( $raw ) > MAX_CART || ! preg_match( '/^\d{1,9}(?:[.,]\d{1,4})?$/', $raw ) ) {
		return null;
	}
	return wc_format_decimal( str_replace( ',', '.', $raw ), wc_get_price_decimals() );
}

/**
 * Deletes a saved check. Refuses any post that is not a check.
 *
 * @param string $raw_id Post ID from the form.
 * @return string Notice code.
 */
function remove_check( $raw_id ) {
	$id = absint( $raw_id );
	if ( ! $id || POST_TYPE !== get_post_type( $id ) ) {
		return 'error';
	}
	return wp_delete_post( $id, true ) ? 'removed' : 'error';
}

/**
 * Number of saved checks, up to MAX_CHECKS.
 *
 * Queries IDs directly instead of wp_count_posts(), whose cached count can
 * go stale under a persistent object cache and let the limit be bypassed.
 *
 * @return int
 */
function count_checks() {
	$query = new \WP_Query(
		array(
			'post_type'              => POST_TYPE,
			'post_status'            => 'private',
			'fields'                 => 'ids',
			'posts_per_page'         => MAX_CHECKS,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'cache_results'          => false,
		)
	);
	return count( $query->posts );
}

/**
 * Saved checks, oldest first. Skips any record missing its data.
 *
 * @return array<int, array<string, mixed>>
 */
function get_checks() {
	$posts  = get_posts(
		array(
			'post_type'     => POST_TYPE,
			'post_status'   => 'private',
			'numberposts'   => MAX_CHECKS,
			'orderby'       => 'ID',
			'order'         => 'ASC',
			'no_found_rows' => true,
		)
	);
	$checks = array();
	foreach ( $posts as $post ) {
		$check = check_from_post( $post );
		if ( $check ) {
			$checks[] = $check;
		}
	}
	return $checks;
}

/**
 * One saved check by ID.
 *
 * @param int $id Post ID.
 * @return array<string, mixed>|null Null when the post is not a check or is missing its data.
 */
function get_check( $id ) {
	$post = get_post( absint( $id ) );
	if ( ! $post || POST_TYPE !== $post->post_type ) {
		return null;
	}
	return check_from_post( $post );
}

/**
 * Check data from its post and meta.
 *
 * @param \WP_Post $post Check post.
 * @return array<string, mixed>|null Null when the record is missing its data.
 */
function check_from_post( $post ) {
	$country = (string) get_post_meta( $post->ID, META_PREFIX . 'country', true );
	$zone    = get_post_meta( $post->ID, META_PREFIX . 'zone', true );
	if ( '' === $country || '' === $zone ) {
		return null;
	}
	return array(
		'id'         => (int) $post->ID,
		'label'      => (string) $post->post_title,
		'country'    => $country,
		'state'      => (string) get_post_meta( $post->ID, META_PREFIX . 'state', true ),
		'postcode'   => (string) get_post_meta( $post->ID, META_PREFIX . 'postcode', true ),
		'zone'       => (int) $zone,
		'cart_value' => (string) get_post_meta( $post->ID, META_PREFIX . 'cart_value', true ),
	);
}

/**
 * Sample cart value of a check as a number. Blank counts as zero.
 *
 * @param array<string, mixed> $check Saved check.
 * @return float
 */
function cart_value( array $check ) {
	return isset( $check['cart_value'] ) && '' !== $check['cart_value'] ? (float) $check['cart_value'] : 0.0;
}

/**
 * Builds a shipping package for a check: the destination plus one unsaved
 * sample item with no shipping class, priced at the check's cart value.
 *
 * @param array<string, mixed> $check Saved check.
 * @return array
 */
function build_package( array $check ) {
	$value   = cart_value( $check );
	$product = new \WC_Product_Simple();
	$product->set_regular_price( (string) $value );
	$product->set_price( (string) $value );

	return array(
		'destination'     => array(
			'country'   => $check['country'],
			'state'     => $check['state'],
			'postcode'  => $check['postcode'],
			'city'      => '',
			'address'   => '',
			'address_1' => '',
			'address_2' => '',
		),
		'contents'        => array(
			'zoneproof_sample' => array(
				'key'               => 'zoneproof_sample',
				'product_id'        => 0,
				'variation_id'      => 0,
				'variation'         => array(),
				'quantity'          => 1,
				'data'              => $product,
				'line_total'        => $value,
				'line_tax'          => 0,
				'line_subtotal'     => $value,
				'line_subtotal_tax' => 0,
			),
		),
		'contents_cost'   => $value,
		'cart_subtotal'   => $value,
		'applied_coupons' => array(),
		'user'            => array( 'ID' => 0 ),
	);
}

/**
 * Asks WooCommerce which zone it would pick for a check's destination.
 *
 * @param array<string, mixed> $check Saved check.
 * @return \WC_Shipping_Zone|null Null when another plugin's filter throws.
 */
function match_zone( array $check ) {
	try {
		return \WC_Shipping_Zones::get_zone_matching_package( build_package( $check ) );
	} catch ( \Throwable $e ) {
		return null;
	}
}

/**
 * Filter callback that turns tax off while sample rates are calculated.
 * Admin requests have no cart or customer to base shipping tax on.
 *
 * @return bool
 */
function disable_tax() {
	return false;
}

/**
 * Rates a core method returns for a package, excluding tax.
 *
 * @param \WC_Shipping_Method $method  Zone method instance.
 * @param array               $package Package from build_package().
 * @return \WC_Shipping_Rate[]|null Null when the method or a filter throws.
 */
function core_rates( $method, array $package ) {
	add_filter( 'wc_tax_enabled', __NAMESPACE__ . '\\disable_tax', PHP_INT_MAX );
	try {
		$rates = $method->get_rates_for_package( $package );
	} catch ( \Throwable $e ) {
		$rates = null;
	} finally {
		remove_filter( 'wc_tax_enabled', __NAMESPACE__ . '\\disable_tax', PHP_INT_MAX );
	}
	return is_array( $rates ) ? $rates : null;
}

/**
 * Free shipping result, read from the method settings. The method's own
 * availability check needs a live cart, which admin requests do not have.
 *
 * @param \WC_Shipping_Method $method Free shipping instance.
 * @param float               $value  Sample cart value.
 * @return array{cost: float|null, note: string}
 */
function free_shipping_rate( $method, $value ) {
	$requires = (string) $method->get_option( 'requires', '' );
	$min      = (float) $method->get_option( 'min_amount', 0 );
	$meets    = $value >= $min;
	$amount   = wp_strip_all_tags( wc_price( $min ) );
	$free     = array(
		'cost' => 0.0,
		'note' => '',
	);

	switch ( $requires ) {
		case '':
			return $free;
		case 'min_amount':
			if ( $meets ) {
				return $free;
			}
			/* translators: %s: minimum order amount. */
			$note = sprintf( __( 'Free on orders of %s or more', 'zoneproof' ), $amount );
			break;
		case 'either':
			if ( $meets ) {
				return $free;
			}
			/* translators: %s: minimum order amount. */
			$note = sprintf( __( 'Free with a coupon or on orders of %s or more', 'zoneproof' ), $amount );
			break;
		case 'both':
			/* translators: %s: minimum order amount. */
			$note = sprintf( __( 'Free with a coupon on orders of %s or more', 'zoneproof' ), $amount );
			break;
		case 'coupon':
			$note = __( 'Free with a coupon', 'zoneproof' );
			break;
		default:
			$note = __( 'Check at checkout', 'zoneproof' );
	}
	return array(
		'cost' => null,
		'note' => $note,
	);
}

/**
 * Enabled methods of a zone and what each costs for a check's sample cart.
 *
 * Only core flat rate, free shipping, and local pickup are calculated.
 * Other methods, such as live carrier rates, show "Check at checkout".
 *
 * @param \WC_Shipping_Zone    $zone  Zone the destination matches.
 * @param array<string, mixed> $check Saved check.
 * @return array<int, array{title: string, cost: float|null, note: string}>|null Null on error.
 */
function zone_rates( $zone, array $check ) {
	try {
		$methods = $zone->get_shipping_methods( true );
	} catch ( \Throwable $e ) {
		return null;
	}

	$package  = build_package( $check );
	$at_check = __( 'Check at checkout', 'zoneproof' );
	$rows     = array();
	foreach ( $methods as $method ) {
		if ( ! $method instanceof \WC_Shipping_Method ) {
			continue;
		}
		$title = wp_strip_all_tags( (string) $method->get_title() );

		if ( 'free_shipping' === $method->id ) {
			$rows[] = array( 'title' => $title ) + free_shipping_rate( $method, cart_value( $check ) );
			continue;
		}

		$rates = in_array( $method->id, array( 'flat_rate', 'local_pickup' ), true ) ? core_rates( $method, $package ) : null;
		if ( ! $rates ) {
			// Not a core method, a flat rate with only class costs, or an error.
			$rows[] = array(
				'title' => $title,
				'cost'  => null,
				'note'  => $at_check,
			);
			continue;
		}
		foreach ( $rates as $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				continue;
			}
			$label  = wp_strip_all_tags( (string) $rate->get_label() );
			$rows[] = array(
				'title' => '' !== $label ? $label : $title,
				'cost'  => (float) $rate->get_cost(),
				'note'  => '',
			);
		}
	}
	return $rows;
}

/**
 * Compares a check's expected zone with the zone WooCommerce picks now.
 *
 * @param array<string, mixed> $check Saved check.
 * @param array<int, string>   $zones Current zones from zones().
 * @return array{result: string, actual: string, match: \WC_Shipping_Zone|null} Result is pass, mismatch, deleted, or error.
 */
function evaluate_check( array $check, array $zones ) {
	$expected = $check['zone'];
	$match    = match_zone( $check );
	$actual   = '';
	if ( $match ) {
		$id     = (int) $match->get_id();
		$actual = isset( $zones[ $id ] ) ? $zones[ $id ] : (string) $match->get_zone_name();
	}
	if ( ! isset( $zones[ $expected ] ) ) {
		$result = 'deleted';
	} elseif ( ! $match ) {
		$result = 'error';
	} elseif ( (int) $match->get_id() === $expected ) {
		$result = 'pass';
	} else {
		$result = 'mismatch';
	}
	return array(
		'result' => $result,
		'actual' => $actual,
		'match'  => $match,
	);
}

/**
 * Stored summary of the last run, with defaults for missing keys.
 *
 * @return array{pending: bool, total: int, failed: int, checked_at: int, dismissed: bool}
 */
function get_status() {
	$defaults = array(
		'pending'    => false,
		'total'      => 0,
		'failed'     => 0,
		'checked_at' => 0,
		'dismissed'  => true,
	);
	$status   = get_option( OPTION, array() );
	if ( ! is_array( $status ) ) {
		return $defaults;
	}
	return array(
		'pending'    => ! empty( $status['pending'] ),
		'total'      => isset( $status['total'] ) ? (int) $status['total'] : 0,
		'failed'     => isset( $status['failed'] ) ? (int) $status['failed'] : 0,
		'checked_at' => isset( $status['checked_at'] ) ? (int) $status['checked_at'] : 0,
		'dismissed'  => ! isset( $status['dismissed'] ) || ! empty( $status['dismissed'] ),
	);
}

/**
 * Saves the run summary.
 *
 * @param int  $total     Checks evaluated.
 * @param int  $failed    Checks that did not pass.
 * @param bool $dismissed Whether the summary notice is already seen.
 * @return array Saved summary.
 */
function save_status( $total, $failed, $dismissed ) {
	$status = array(
		'pending'    => false,
		'total'      => (int) $total,
		'failed'     => (int) $failed,
		'checked_at' => time(),
		'dismissed'  => (bool) $dismissed,
	);
	update_option( OPTION, $status, true );
	return $status;
}

/**
 * Marks checks as needing a rerun. Runs when a zone is saved, reordered, or
 * deleted, so it only writes a flag and never does heavy work.
 *
 * @return void
 */
function flag_recheck() {
	$status = get_status();
	if ( $status['pending'] ) {
		return;
	}
	$status['pending'] = true;
	update_option( OPTION, $status, true );
}

/**
 * Runs every saved check and stores the summary.
 *
 * @return array Saved summary.
 */
function run_checks() {
	$results = check_results();
	return save_status( count( $results ), count_failed( $results ), false );
}

/**
 * Display labels for each check result.
 *
 * @return array<string, string>
 */
function result_labels() {
	return array(
		'pass'     => __( 'Pass', 'zoneproof' ),
		'mismatch' => __( 'Zone mismatch', 'zoneproof' ),
		'deleted'  => __( 'Expected zone deleted', 'zoneproof' ),
		'error'    => __( 'Could not check', 'zoneproof' ),
	);
}

/**
 * Runs every saved check and returns one plain row per check. Changes nothing.
 *
 * @return array<int, array{id: int, label: string, country: string, state: string, postcode: string, expected: string, actual: string, result: string}>
 */
function check_results() {
	$zones = zones();
	$rows  = array();
	foreach ( get_checks() as $check ) {
		$outcome = evaluate_check( $check, $zones );
		$rows[]  = array(
			'id'       => $check['id'],
			'label'    => $check['label'],
			'country'  => $check['country'],
			'state'    => $check['state'],
			'postcode' => $check['postcode'],
			'expected' => isset( $zones[ $check['zone'] ] ) ? $zones[ $check['zone'] ] : __( 'Deleted zone', 'zoneproof' ),
			'actual'   => $outcome['actual'],
			'result'   => $outcome['result'],
		);
	}
	return $rows;
}

/**
 * Number of rows from check_results() that did not pass.
 *
 * @param array<int, array<string, mixed>> $results Rows from check_results().
 * @return int
 */
function count_failed( array $results ) {
	$failed = 0;
	foreach ( $results as $row ) {
		if ( 'pass' !== $row['result'] ) {
			++$failed;
		}
	}
	return $failed;
}

/**
 * After zones change, reruns checks once and shows the outcome on admin screens.
 *
 * @return void
 */
function render_change_notice() {
	if ( ! wc_ready() || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && 'woocommerce_page_' . PAGE === $screen->id ) {
		return; // The tester page shows full results.
	}

	$status = get_status();
	if ( $status['pending'] ) {
		$status = run_checks();
	}
	if ( $status['dismissed'] || ! $status['total'] ) {
		return;
	}

	if ( ! $status['failed'] ) {
		save_status( $status['total'], 0, true );
		$message = sprintf(
			/* translators: %d: number of saved checks. */
			_n(
				'Shipping zones changed. Your %d saved check still matches its expected zone.',
				'Shipping zones changed. All %d saved checks still match their expected zones.',
				$status['total'],
				'zoneproof'
			),
			$status['total']
		);
		printf(
			'<div class="notice notice-success is-dismissible"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'ZoneProof:', 'zoneproof' ),
			esc_html( $message )
		);
		return;
	}

	$message = sprintf(
		/* translators: 1: number of checks that changed, 2: total number of checks. */
		_n(
			'%1$d of %2$d saved checks no longer matches its expected zone.',
			'%1$d of %2$d saved checks no longer match their expected zones.',
			$status['failed'],
			'zoneproof'
		),
		$status['failed'],
		$status['total']
	);
	$dismiss_url = wp_nonce_url( add_query_arg( 'action', DISMISS, admin_url( 'admin-post.php' ) ), DISMISS );
	printf(
		'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a> <a class="button" href="%5$s">%6$s</a></p></div>',
		esc_html__( 'ZoneProof:', 'zoneproof' ),
		esc_html( $message ),
		esc_url( page_url() ),
		esc_html__( 'Review checks', 'zoneproof' ),
		esc_url( $dismiss_url ),
		esc_html__( 'Dismiss', 'zoneproof' )
	);
}

/**
 * Hides the zone change notice until zones change again.
 *
 * @return void
 */
function handle_dismiss() {
	require_manager( false );
	check_admin_referer( DISMISS );
	$status = get_status();
	save_status( $status['total'], $status['failed'], true );
	$back = wp_get_referer();
	wp_safe_redirect( $back ? $back : admin_url() );
	exit;
}

/**
 * Prints the notice for the last action, if any.
 *
 * @return void
 */
function render_notice() {
	// Display only: the value is mapped to a fixed message and never stored or acted on.
	$code     = isset( $_GET['zoneproof_notice'] ) ? sanitize_key( wp_unslash( $_GET['zoneproof_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$messages = array(
		'saved'              => array( 'success', __( 'Check saved.', 'zoneproof' ) ),
		'updated'            => array( 'success', __( 'Check updated.', 'zoneproof' ) ),
		'removed'            => array( 'success', __( 'Check removed.', 'zoneproof' ) ),
		'invalid'            => array( 'error', __( 'Check the destination fields and select an existing zone.', 'zoneproof' ) ),
		'invalid_cart_value' => array( 'error', __( 'Enter the sample cart value as a plain number, such as 50 or 49.99, or leave it empty.', 'zoneproof' ) ),
		'invalid_state'      => array( 'error', __( 'Choose a state from the list for the selected country, or choose Any state.', 'zoneproof' ) ),
		'limit'              => array( 'error', __( 'You have reached the maximum number of checks. Remove one to add another.', 'zoneproof' ) ),
		'error'              => array( 'error', __( 'Something went wrong. Please try again.', 'zoneproof' ) ),
		'import_no_file'     => array( 'error', __( 'Choose a CSV file to import.', 'zoneproof' ) ),
		/* translators: %s: maximum file size, such as 100 KB. */
		'import_file'        => array( 'error', sprintf( __( 'The file could not be read. Upload a .csv file of %s or less.', 'zoneproof' ), size_format( MAX_IMPORT ) ) ),
		'import_columns'     => array( 'error', __( 'The file needs a header row with at least the label, country, and zone columns. Nothing was imported.', 'zoneproof' ) ),
		/* translators: %d: maximum number of checks. */
		'import_limit'       => array( 'error', sprintf( __( 'Importing this file would go over the limit of %d checks. Nothing was imported.', 'zoneproof' ), MAX_CHECKS ) ),
		'import_empty'       => array( 'error', __( 'The file has no checks to import.', 'zoneproof' ) ),
	);
	if ( 'imported' === $code ) {
		render_imported_notice();
		return;
	}
	if ( 'import_failed' === $code ) {
		render_import_errors();
		return;
	}
	if ( ! isset( $messages[ $code ] ) ) {
		return;
	}
	printf(
		'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
		esc_attr( $messages[ $code ][0] ),
		esc_html( $messages[ $code ][1] )
	);
}

/**
 * Prints the success notice after an import.
 *
 * Display only: the counts are cast to integers and never stored or acted on.
 *
 * @return void
 */
function render_imported_notice() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$count   = isset( $_GET['zoneproof_count'] ) ? absint( wp_unslash( $_GET['zoneproof_count'] ) ) : 0;
	$skipped = isset( $_GET['zoneproof_skipped'] ) ? absint( wp_unslash( $_GET['zoneproof_skipped'] ) ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	/* translators: %d: number of imported checks. */
	$message = sprintf( _n( 'Imported %d check.', 'Imported %d checks.', $count, 'zoneproof' ), $count );
	if ( $skipped ) {
		$message .= ' ' . sprintf(
			/* translators: %d: number of skipped rows. */
			_n( 'Skipped %d row that matches a saved check.', 'Skipped %d rows that match saved checks.', $skipped, 'zoneproof' ),
			$skipped
		);
	}
	printf(
		'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
		esc_attr( $count ? 'success' : 'info' ),
		esc_html( $message )
	);
}

/**
 * Prints the rows that stopped an import.
 *
 * Display only: row numbers are cast to integers and codes are mapped to
 * fixed messages. Anything else in the value is ignored.
 *
 * @return void
 */
function render_import_errors() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$raw   = isset( $_GET['zoneproof_rows'] ) ? sanitize_text_field( wp_unslash( $_GET['zoneproof_rows'] ) ) : '';
	$total = isset( $_GET['zoneproof_errors'] ) ? absint( wp_unslash( $_GET['zoneproof_errors'] ) ) : 0;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	$messages = array(
		'invalid'            => __( 'check the name, country, and postcode.', 'zoneproof' ),
		'invalid_state'      => __( 'the state code is not listed for this country.', 'zoneproof' ),
		'invalid_cart_value' => __( 'the cart value must be a plain number, such as 49.99.', 'zoneproof' ),
		'unknown_zone'       => __( 'no shipping zone has this name.', 'zoneproof' ),
		'ambiguous_zone'     => __( 'more than one shipping zone has this name.', 'zoneproof' ),
	);
	$rows     = array();
	foreach ( explode( '.', $raw ) as $part ) {
		if ( count( $rows ) < MAX_ROW_ERRS && preg_match( '/^(\d{1,6})-([a-z_]{1,30})$/', $part, $m ) && isset( $messages[ $m[2] ] ) ) {
			/* translators: 1: row number in the CSV file, 2: what is wrong with the row. */
			$rows[] = sprintf( __( 'Row %1$d: %2$s', 'zoneproof' ), (int) $m[1], $messages[ $m[2] ] );
		}
	}
	$total = max( $total, count( $rows ) );

	echo '<div class="notice notice-error is-dismissible"><p>';
	echo esc_html(
		sprintf(
			/* translators: %d: number of rows with problems. */
			_n( 'Nothing was imported. %d row needs fixing:', 'Nothing was imported. %d rows need fixing:', $total, 'zoneproof' ),
			$total
		)
	);
	echo '</p>';
	if ( $rows ) {
		echo '<ul style="list-style:disc;margin-left:2em">';
		foreach ( $rows as $row ) {
			printf( '<li>%s</li>', esc_html( $row ) );
		}
		echo '</ul>';
	}
	if ( $total > count( $rows ) ) {
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: %d: number of rows not listed. */
					_n( 'And %d more row.', 'And %d more rows.', $total - count( $rows ), 'zoneproof' ),
					$total - count( $rows )
				)
			)
		);
	}
	echo '</div>';
}

/**
 * Opens a form that posts to admin-post.php with a nonce for its action.
 *
 * @param string $action    Admin-post action, ACTION by default.
 * @param bool   $multipart Whether the form uploads a file.
 * @return void
 */
function form_open( $action = ACTION, $multipart = false ) {
	printf(
		'<form method="post" action="%1$s"%2$s><input type="hidden" name="action" value="%3$s">',
		esc_url( admin_url( 'admin-post.php' ) ),
		$multipart ? ' enctype="multipart/form-data"' : '',
		esc_attr( $action )
	);
	wp_nonce_field( $action );
}

/**
 * Prints the state dropdown for a country. The admin script swaps the
 * options when the country changes.
 *
 * @param string $country  Selected country code.
 * @param string $selected Saved state code, or empty.
 * @return void
 */
function render_state_select( $country, $selected ) {
	$country  = (string) $country;
	$selected = (string) $selected;
	$states   = WC()->countries->get_states( $country );
	$states   = is_array( $states ) ? $states : array();

	if ( ! $states && '' === $selected ) {
		printf(
			'<select name="state" id="zoneproof-state" disabled><option value="">%s</option></select>',
			esc_html__( 'No states for this country', 'zoneproof' )
		);
		return;
	}

	echo '<select name="state" id="zoneproof-state">';
	printf( '<option value="">%s</option>', esc_html__( 'Any state', 'zoneproof' ) );
	if ( '' !== $selected && ! isset( $states[ $selected ] ) ) {
		// Keep a saved code WooCommerce no longer lists, so editing other fields does not drop it silently.
		printf(
			'<option value="%1$s" selected>%2$s</option>',
			esc_attr( $selected ),
			/* translators: %s: state code. */
			esc_html( sprintf( __( '%s (not listed by WooCommerce)', 'zoneproof' ), $selected ) )
		);
	}
	foreach ( $states as $code => $name ) {
		printf(
			'<option value="%1$s" %2$s>%3$s</option>',
			esc_attr( (string) $code ),
			selected( $selected, (string) $code, false ),
			esc_html( wp_strip_all_tags( (string) $name ) )
		);
	}
	echo '</select>';
}

/**
 * Prints the methods and rates cell for a check.
 *
 * @param \WC_Shipping_Zone|null $zone  Zone the destination matches now.
 * @param array<string, mixed>   $check Saved check.
 * @return void
 */
function render_rates( $zone, array $check ) {
	if ( ! $zone ) {
		return;
	}
	$rows = zone_rates( $zone, $check );
	if ( null === $rows ) {
		esc_html_e( 'Could not load methods', 'zoneproof' );
		return;
	}
	if ( ! $rows ) {
		esc_html_e( 'No shipping methods', 'zoneproof' );
		return;
	}
	echo '<ul style="margin:0">';
	foreach ( $rows as $row ) {
		if ( null === $row['cost'] ) {
			$cost = esc_html( $row['note'] );
		} elseif ( $row['cost'] <= 0 ) {
			$cost = esc_html__( 'Free', 'zoneproof' );
		} else {
			$cost = wp_kses_post( wc_price( $row['cost'] ) );
		}
		printf( '<li>%1$s: %2$s</li>', esc_html( $row['title'] ), $cost ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $cost is escaped above.
	}
	echo '</ul>';
}

/**
 * Renders the admin page.
 *
 * @return void
 */
function render_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! wc_ready() ) {
		return;
	}
	$zones   = zones();
	$checks  = get_checks();
	$at_max  = count_checks() >= MAX_CHECKS;
	$country = WC()->countries->get_countries();
	// Display only: picks which check to prefill. Saving still needs a nonce.
	$edit_id = isset( $_GET['edit'] ) ? absint( wp_unslash( $_GET['edit'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$editing = $edit_id ? get_check( $edit_id ) : null;
	$form    = $editing ? $editing : array(
		'label'      => '',
		'country'    => WC()->countries->get_base_country(),
		'state'      => '',
		'postcode'   => '',
		'cart_value' => '',
		'zone'       => null,
	);
	?>
	<div class="wrap">
	<h1><?php esc_html_e( 'ZoneProof', 'zoneproof' ); ?></h1>
	<?php render_notice(); ?>
	<p><?php esc_html_e( 'Save sample destinations with the zone you expect. Open this page after changing shipping zones to see which zone each destination matches now.', 'zoneproof' ); ?></p>

	<?php if ( $checks ) : ?>
		<p><a class="button" href="<?php echo esc_url( page_url() ); ?>"><?php esc_html_e( 'Run checks again', 'zoneproof' ); ?></a></p>
		<div style="overflow-x:auto"><table class="widefat striped">
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Destination', 'zoneproof' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Expected zone', 'zoneproof' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Actual zone', 'zoneproof' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Result', 'zoneproof' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Methods and rates', 'zoneproof' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Actions', 'zoneproof' ); ?></th>
		</tr></thead>
		<tbody>
		<?php
		$labels = result_labels();
		$failed = 0;
		foreach ( $checks as $check ) :
			$outcome  = evaluate_check( $check, $zones );
			$expected = $check['zone'];
			$result   = $labels[ $outcome['result'] ];
			if ( 'pass' !== $outcome['result'] ) {
				++$failed;
			}
			$where = array_filter( array( $check['country'], $check['state'], $check['postcode'] ), 'strlen' );
			/* translators: %s: check name. */
			$remove_label = sprintf( __( 'Remove check: %s', 'zoneproof' ), $check['label'] );
			/* translators: %s: check name. */
			$edit_label = sprintf( __( 'Edit check: %s', 'zoneproof' ), $check['label'] );
			$edit_url   = add_query_arg( 'edit', $check['id'], page_url() ) . '#zoneproof-form';
			?>
			<tr>
				<th scope="row"><?php echo esc_html( $check['label'] ); ?><br><small><?php echo esc_html( implode( ' · ', $where ) ); ?>
					<?php if ( '' !== $check['cart_value'] ) : ?>
						<br>
						<?php
						/* translators: %s: sample cart value with currency. */
						echo wp_kses_post( sprintf( esc_html__( 'Cart value: %s', 'zoneproof' ), wc_price( cart_value( $check ) ) ) );
						?>
					<?php endif; ?>
				</small></th>
				<td><?php echo esc_html( isset( $zones[ $expected ] ) ? $zones[ $expected ] : __( 'Deleted zone', 'zoneproof' ) ); ?></td>
				<td><?php echo esc_html( $outcome['actual'] ); ?></td>
				<td><strong><?php echo esc_html( $result ); ?></strong></td>
				<td><?php render_rates( $outcome['match'], $check ); ?></td>
				<td>
					<a class="button" href="<?php echo esc_url( $edit_url ); ?>" aria-label="<?php echo esc_attr( $edit_label ); ?>"><?php esc_html_e( 'Edit', 'zoneproof' ); ?></a>
					<?php form_open(); ?>
					<input type="hidden" name="operation" value="remove">
					<input type="hidden" name="check" value="<?php echo esc_attr( (string) $check['id'] ); ?>">
					<button class="button" style="margin-top:4px" aria-label="<?php echo esc_attr( $remove_label ); ?>"><?php esc_html_e( 'Remove', 'zoneproof' ); ?></button>
					</form>
				</td>
			</tr>
			<?php
		endforeach;
		// The user is looking at full results, so the zone change notice is no longer needed.
		$status = get_status();
		if ( $status['pending'] || ! $status['dismissed'] || count( $checks ) !== $status['total'] || $failed !== $status['failed'] ) {
			save_status( count( $checks ), $failed, true );
		}
		?>
		</tbody></table></div>
		<p class="description"><?php esc_html_e( 'Methods and rates are for the actual zone, using one sample item with no shipping class at the cart value saved with the check. Costs exclude tax. Coupons, shipping classes, and live carrier rates should still be tested at checkout.', 'zoneproof' ); ?></p>
	<?php endif; ?>

	<?php if ( $editing ) : ?>
		<h2 id="zoneproof-form">
			<?php
			/* translators: %s: check name. */
			echo esc_html( sprintf( __( 'Edit check: %s', 'zoneproof' ), $editing['label'] ) );
			?>
		</h2>
	<?php else : ?>
		<h2 id="zoneproof-form"><?php esc_html_e( 'Add a destination check', 'zoneproof' ); ?></h2>
	<?php endif; ?>
	<?php if ( $at_max && ! $editing ) : ?>
		<p><?php esc_html_e( 'You have reached the maximum number of checks. Remove one to add another.', 'zoneproof' ); ?></p>
	<?php else : ?>
		<?php form_open(); ?>
		<?php if ( $editing ) : ?>
			<input type="hidden" name="operation" value="update">
			<input type="hidden" name="check" value="<?php echo esc_attr( (string) $editing['id'] ); ?>">
		<?php endif; ?>
		<p><label><?php esc_html_e( 'Check name', 'zoneproof' ); ?><br>
			<input name="label" required maxlength="<?php echo esc_attr( (string) MAX_LABEL ); ?>" class="regular-text" value="<?php echo esc_attr( $form['label'] ); ?>"></label></p>
		<p><label for="zoneproof-country"><?php esc_html_e( 'Country or region', 'zoneproof' ); ?></label><br>
			<select name="country" id="zoneproof-country">
			<?php foreach ( $country as $code => $name ) : ?>
				<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $form['country'], $code ); ?>><?php echo esc_html( $name ); ?></option>
			<?php endforeach; ?>
			</select></p>
		<p><label for="zoneproof-state"><?php esc_html_e( 'State, optional', 'zoneproof' ); ?></label><br>
			<?php render_state_select( $form['country'], $form['state'] ); ?></p>
		<p><label><?php esc_html_e( 'Postcode, if applicable', 'zoneproof' ); ?><br>
			<input name="postcode" maxlength="<?php echo esc_attr( (string) MAX_POSTCODE ); ?>" value="<?php echo esc_attr( $form['postcode'] ); ?>"></label></p>
		<p><label><?php esc_html_e( 'Sample cart value, optional (e.g. 49.99)', 'zoneproof' ); ?><br>
			<input name="cart_value" inputmode="decimal" maxlength="<?php echo esc_attr( (string) MAX_CART ); ?>" value="<?php echo esc_attr( $form['cart_value'] ); ?>"></label></p>
		<p><label><?php esc_html_e( 'Expected shipping zone', 'zoneproof' ); ?><br>
			<select name="zone" required>
				<option value=""><?php esc_html_e( 'Choose a zone', 'zoneproof' ); ?></option>
				<?php foreach ( $zones as $id => $name ) : ?>
					<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $form['zone'], $id ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select></label></p>
		<?php if ( $editing ) : ?>
			<p class="submit">
				<?php submit_button( __( 'Update and check destination', 'zoneproof' ), 'primary', 'submit', false ); ?>
				<a class="button" href="<?php echo esc_url( page_url() ); ?>"><?php esc_html_e( 'Cancel', 'zoneproof' ); ?></a>
			</p>
		<?php else : ?>
			<?php submit_button( __( 'Save and check destination', 'zoneproof' ) ); ?>
		<?php endif; ?>
		</form>
	<?php endif; ?>

	<h2 id="zoneproof-csv"><?php esc_html_e( 'Import and export', 'zoneproof' ); ?></h2>
	<p><?php esc_html_e( 'Reuse checks on another store with a CSV file. The columns are label, country, state, postcode, zone, and cart_value. Use two-letter country codes, WooCommerce state codes, and zone names as they appear in WooCommerce.', 'zoneproof' ); ?></p>
	<?php if ( $checks ) : ?>
		<?php form_open( EXPORT ); ?>
		<?php submit_button( __( 'Export checks', 'zoneproof' ), 'secondary', 'zoneproof-export-submit', false ); ?>
		</form>
	<?php endif; ?>
	<?php if ( $at_max ) : ?>
		<p><?php esc_html_e( 'You have reached the maximum number of checks, so there is no room to import more.', 'zoneproof' ); ?></p>
	<?php else : ?>
		<?php form_open( IMPORT, true ); ?>
		<p><label for="zoneproof-file"><?php esc_html_e( 'CSV file to import', 'zoneproof' ); ?></label><br>
			<input type="file" name="zoneproof_file" id="zoneproof-file" accept=".csv,text/csv" required></p>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: maximum file size, 2: maximum number of checks. */
					__( 'Up to %1$s and %2$d checks. Every row is checked like the form above. If any row has a problem, nothing is imported. Rows that match a saved check are skipped.', 'zoneproof' ),
					size_format( MAX_IMPORT ),
					MAX_CHECKS
				)
			);
			?>
		</p>
		<?php submit_button( __( 'Import checks', 'zoneproof' ), 'secondary', 'zoneproof-import-submit' ); ?>
		</form>
	<?php endif; ?>
	</div>
	<?php
}

/**
 * Runs every saved check. Exits with an error when any check fails.
 *
 * A check fails when WooCommerce picks a different zone, the expected
 * zone was deleted, or the zone could not be checked. The result column
 * is pass, mismatch, deleted, or error. Nothing is changed, so it is safe
 * to run in deploy pipelines.
 *
 * ## OPTIONS
 *
 * [--format=<format>]
 * : Output format.
 * ---
 * default: table
 * options:
 *   - table
 *   - csv
 *   - json
 *   - yaml
 * ---
 *
 * ## EXAMPLES
 *
 *     # Stop a deploy when a destination lands in the wrong zone.
 *     $ wp zoneproof run
 *
 *     # Results as JSON for another tool.
 *     $ wp zoneproof run --format=json
 *
 * @param array $args       Positional arguments. Not used.
 * @param array $assoc_args Named arguments.
 * @return void
 */
function cli_run( $args, $assoc_args ) {
	if ( ! wc_ready() ) {
		\WP_CLI::error( __( 'WooCommerce must be active to use ZoneProof.', 'zoneproof' ) );
	}

	$format  = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
	$results = check_results();
	$fields  = array( 'id', 'label', 'country', 'state', 'postcode', 'expected', 'actual', 'result' );

	if ( ! $results ) {
		if ( 'table' !== $format ) {
			\WP_CLI\Utils\format_items( $format, array(), $fields );
		}
		\WP_CLI::warning( __( 'No checks saved. Add some under WooCommerce > ZoneProof.', 'zoneproof' ) );
		return;
	}

	\WP_CLI\Utils\format_items( $format, $results, $fields );

	$total  = count( $results );
	$failed = count_failed( $results );
	if ( $failed ) {
		\WP_CLI::error(
			sprintf(
				/* translators: 1: number of failed checks, 2: total number of checks. */
				_n( '%1$d of %2$d check failed.', '%1$d of %2$d checks failed.', $total, 'zoneproof' ),
				$failed,
				$total
			)
		);
	}
	if ( 'table' === $format ) {
		\WP_CLI::success(
			sprintf(
				/* translators: %d: number of checks. */
				_n( '%d check passed.', 'All %d checks passed.', $total, 'zoneproof' ),
				$total
			)
		);
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'zoneproof run', __NAMESPACE__ . '\\cli_run' );
}
