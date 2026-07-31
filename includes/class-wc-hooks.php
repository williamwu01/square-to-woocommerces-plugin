<?php
defined( 'ABSPATH' ) || exit;

class Shar_Booking_WC_Hooks {

	public function __construct() {
		add_action( 'add_meta_boxes', [ $this, 'add_order_booking_meta_box' ] );
	}

	public function add_order_booking_meta_box() {
		add_meta_box(
			'shar_booking_details',
			'Booking Details',
			[ $this, 'render_order_booking_meta_box' ],
			'woocommerce_page_wc-orders',
			'side'
		);
		add_meta_box(
			'shar_booking_details',
			'Booking Details',
			[ $this, 'render_order_booking_meta_box' ],
			'shop_order',
			'side'
		);
	}

	public function render_order_booking_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WP_Post
			? wc_get_order( $post_or_order->ID )
			: $post_or_order;

		$booking_id      = $order->get_meta( '_shar_square_booking_id' );
		$start_at        = $order->get_meta( '_shar_booking_start_at' );
		$services        = json_decode( $order->get_meta( '_shar_booking_services' ), true );
		$deposit_percent = (int) $order->get_meta( '_shar_deposit_percent' );
		$balance_cents   = (int) $order->get_meta( '_shar_balance_cents' );

		if ( ! $start_at && ! $services ) {
			echo '<p>Not a booking order.</p>';
			return;
		}

		if ( $deposit_percent && $deposit_percent < 100 ) {
			echo '<p style="color:#c00;"><strong>⚠ Deposit only — ' . esc_html( $deposit_percent ) . '% charged.</strong><br>Balance due at appointment: <strong>$' . esc_html( number_format( $balance_cents / 100, 2 ) ) . '</strong></p>';
		}

		if ( $services ) {
			$names = array_map( fn( $s ) => $s['variation_id'] ?? '—', $services );
			echo '<p><strong>Services:</strong><br>' . esc_html( implode( ', ', array_column( $services, 'variation_id' ) ) ) . '</p>';
		}

		if ( $start_at ) {
			$dt = new DateTime( $start_at );
			echo '<p><strong>Appointment:</strong><br>' . esc_html( $dt->format( 'D, M j Y g:i A' ) ) . '</p>';
		}

		if ( $booking_id ) {
			echo '<p><strong>Square Booking ID:</strong><br>' . esc_html( $booking_id ) . '</p>';
		} else {
			echo '<p style="color:red;"><strong>⚠ No Square booking yet.</strong></p>';
		}
	}
}
