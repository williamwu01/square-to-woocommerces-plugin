<?php
/**
 * Plugin Name: Shar Booking
 * Description: Square Appointments booking flow for Shar Hair Salon.
 * Version: 1.0.0
 * Requires Plugins: woocommerce, woocommerce-square
 */

defined( 'ABSPATH' ) || exit;

define( 'SHAR_BOOKING_PATH', plugin_dir_path( __FILE__ ) );
define( 'SHAR_BOOKING_URL', plugin_dir_url( __FILE__ ) );

// Load the Square PHP SDK that ships inside WooCommerce Square.
add_action( 'plugins_loaded', function () {
	$sdk_autoloader = WP_PLUGIN_DIR . '/woocommerce-square/vendor/autoload.php';
	if ( file_exists( $sdk_autoloader ) ) {
		require_once $sdk_autoloader;
	} else {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p><strong>Shar Booking:</strong> WooCommerce Square plugin is required but its SDK could not be found. Please ensure WooCommerce Square is installed and active.</p></div>';
		} );
		return;
	}

	require_once SHAR_BOOKING_PATH . 'includes/class-square-api.php';
	require_once SHAR_BOOKING_PATH . 'includes/class-rest-endpoints.php';
	require_once SHAR_BOOKING_PATH . 'includes/class-wc-hooks.php';
	require_once SHAR_BOOKING_PATH . 'includes/class-admin-settings.php';
	require_once SHAR_BOOKING_PATH . 'includes/class-webhook.php';

	new Shar_Booking_REST_Endpoints();
	new Shar_Booking_WC_Hooks();
	new Shar_Booking_Admin_Settings();
	new Shar_Booking_Webhook();
}, 20 ); // priority 20 — after WooCommerce Square loads at default 10

add_action( 'wp_enqueue_scripts', function () {
	if ( is_admin() ) return;

	// Only load on pages — not needed on homepage, blog, etc.
	if ( ! is_page() && ! is_singular( 'shar-service' ) && ! is_post_type_archive( 'shar-service' ) ) {
		return;
	}

	$opts        = get_option( 'shar_booking_settings', [] );
	$environment = $opts['environment'] ?? 'sandbox';
	$square_js   = $environment === 'production'
		? 'https://web.squarecdn.com/v1/square.js'
		: 'https://sandbox.web.squarecdn.com/v1/square.js';

	wp_enqueue_script( 'square-web-payments', $square_js, [], null, true );
	wp_enqueue_style( 'shar-booking', SHAR_BOOKING_URL . 'assets/booking.css', [], '1.0.4' );
	wp_enqueue_script( 'shar-booking', SHAR_BOOKING_URL . 'assets/booking.js', [ 'square-web-payments' ], '1.0.4', true );
	wp_localize_script( 'shar-booking', 'sharBooking', [
		'restUrl'       => esc_url_raw( rest_url( 'shar/v1/' ) ),
		'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
		'applicationId' => $opts['application_id'] ?? '',
		'locationId'    => $opts['location_id'] ?? '',
		'environment'   => $environment,
		'depositPercent'=> (int) ( $opts['deposit_percent'] ?? 100 ),
	] );
} );
