<?php
defined( 'ABSPATH' ) || exit;

class Shar_Booking_Webhook {

	public function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_route' ] );
	}

	public function register_route() {
		register_rest_route( 'shar/v1', '/webhook', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'handle' ],
			'permission_callback' => '__return_true',
		] );
	}

	public function handle( WP_REST_Request $request ): WP_REST_Response {
		// ── 1. Verify the request came from Square ────────────────────────────
		$signature = $request->get_header( 'x-square-hmacsha256-signature' );
		if ( ! $signature ) {
			return new WP_REST_Response( [ 'error' => 'Missing signature.' ], 401 );
		}

		$opts           = get_option( 'shar_booking_settings', [] );
		$webhook_secret = $opts['webhook_secret'] ?? '';

		if ( ! $webhook_secret ) {
			return new WP_REST_Response( [ 'error' => 'Webhook secret not configured.' ], 500 );
		}

		// Square signs the full URL + raw body with HMAC-SHA256.
		$raw_body     = $request->get_body();
		$webhook_url  = rest_url( 'shar/v1/webhook' );
		$expected_sig = base64_encode(
			hash_hmac( 'sha256', $webhook_url . $raw_body, $webhook_secret, true )
		);

		if ( ! hash_equals( $expected_sig, $signature ) ) {
			return new WP_REST_Response( [ 'error' => 'Invalid signature.' ], 401 );
		}

		// ── 2. Parse the event ────────────────────────────────────────────────
		$event      = json_decode( $raw_body, true );
		$event_type = $event['type'] ?? '';

		// Log for debugging.
		error_log( 'Shar Booking webhook received: ' . $event_type );

		// ── 3. Handle relevant events ─────────────────────────────────────────
		switch ( $event_type ) {

			// Catalog changed — service added, edited, or deleted.
			case 'catalog.version.updated':
				$this->sync_catalog();
				break;

			// Booking created from Square dashboard directly.
			case 'booking.created':
			case 'booking.updated':
			case 'booking.cancelled':
				// Currently just log — could update WC order status in future.
				error_log( 'Shar Booking: booking event received — ' . $event_type );
				break;

			default:
				// Unknown event — acknowledge receipt and ignore.
				break;
		}

		// Always return 200 so Square doesn't keep retrying.
		return new WP_REST_Response( [ 'received' => true ], 200 );
	}

	private function sync_catalog() {
		if ( ! class_exists( '\Square\SquareClient' ) ) {
			error_log( 'Shar Booking webhook: Square SDK not loaded, cannot sync.' );
			return;
		}

		$api    = new Shar_Booking_Square_API();
		$result = $api->sync_services_to_cpt();

		error_log( sprintf(
			'Shar Booking webhook sync complete — created: %d, updated: %d, categories: %d, errors: %s',
			$result['created'],
			$result['updated'],
			$result['categories'],
			implode( ', ', $result['errors'] ?: [ 'none' ] )
		) );
	}
}
