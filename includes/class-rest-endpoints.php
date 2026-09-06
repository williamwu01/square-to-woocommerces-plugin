<?php
defined( 'ABSPATH' ) || exit;

class Shar_Booking_REST_Endpoints {

	public function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes() {
		// Fresh nonce endpoint — never cached, called by JS before each request.
		register_rest_route( 'shar/v1', '/nonce', [
			'methods'             => 'GET',
			'callback'            => function() {
				return new WP_REST_Response( [ 'nonce' => wp_create_nonce( 'wp_rest' ) ], 200 );
			},
			'permission_callback' => '__return_true',
		] );

		register_rest_route( 'shar/v1', '/month-availability', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'get_month_availability' ],
			'permission_callback' => '__return_true',
			'args'                => [
				'service_variation_ids' => [ 'required' => true ],
				'year'                  => [ 'required' => true, 'sanitize_callback' => 'absint' ],
				'month'                 => [ 'required' => true, 'sanitize_callback' => 'absint' ],
			],
		] );

		register_rest_route( 'shar/v1', '/availability', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'get_availability' ],
			'permission_callback' => '__return_true',
			'args'                => [
				'service_variation_ids' => [ 'required' => true ],
				'date'                  => [ 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
			],
		] );

		register_rest_route( 'shar/v1', '/charge-and-book', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'charge_and_book' ],
			'permission_callback' => '__return_true',
		] );
	}

	public function get_month_availability( WP_REST_Request $request ): WP_REST_Response {
		$year  = (int) $request->get_param( 'year' );
		$month = (int) $request->get_param( 'month' );

		if ( $year < 2020 || $year > 2100 || $month < 1 || $month > 12 ) {
			return new WP_REST_Response( [ 'error' => 'Invalid year or month.' ], 400 );
		}

		$raw = $request->get_param( 'service_variation_ids' );
		$ids = is_array( $raw )
			? array_map( 'sanitize_text_field', $raw )
			: array_filter( array_map( 'sanitize_text_field', explode( ',', $raw ) ) );

		if ( empty( $ids ) ) {
			return new WP_REST_Response( [ 'error' => 'No service variation IDs provided.' ], 400 );
		}

		// Build date range for the full month.
		// Note: intentionally avoids cal_days_in_month() — it requires the PHP
		// `calendar` extension, which isn't always enabled (e.g. MAMP), and
		// used to silently 500 this whole route, greying out every date.
		$days_in_month = (int) date( 't', mktime( 0, 0, 0, $month, 1, $year ) );
		$first_day     = sprintf( '%04d-%02d-01', $year, $month );
		$last_day      = sprintf( '%04d-%02d-%02d', $year, $month, $days_in_month );

		// For the current month, day 1 is already in the past — Square's
		// SearchAvailability rejects the whole range (not just the stale part)
		// if start_at is in the past, so clamp the start to today.
		$today = wp_date( 'Y-m-d' );
		if ( $first_day < $today ) {
			$first_day = $today;
		}
		if ( $last_day < $first_day ) {
			return new WP_REST_Response( [ 'available_dates' => [], 'error' => null ], 200 );
		}

		$api    = new Shar_Booking_Square_API();
		$result = $api->get_availability( $ids, $first_day, $last_day );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( [ 'available_dates' => [], 'error' => $result->get_error_message() ], 200 );
		}

		// Group slots by date (Y-m-d) — return only dates that have at least one slot.
		$available_dates = [];
		foreach ( $result as $slot ) {
			try {
				$dt   = new DateTime( $slot['start_at'] );
				$dt->setTimezone( new DateTimeZone( wp_timezone_string() ) );
				$date = $dt->format( 'Y-m-d' );
				$available_dates[ $date ] = true;
			} catch ( Exception $e ) {
				continue;
			}
		}

		return new WP_REST_Response( [
			'available_dates' => array_keys( $available_dates ),
			'error'           => null,
		], 200 );
	}

	public function get_availability( WP_REST_Request $request ): WP_REST_Response {
		$date = $request->get_param( 'date' );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return new WP_REST_Response( [ 'error' => 'Invalid date format.' ], 400 );
		}
		if ( strtotime( $date ) < strtotime( 'today' ) ) {
			return new WP_REST_Response( [ 'slots' => [], 'error' => null ], 200 );
		}

		// Accept comma-separated IDs or a JSON array.
		$raw = $request->get_param( 'service_variation_ids' );
		if ( is_array( $raw ) ) {
			$ids = array_map( 'sanitize_text_field', $raw );
		} else {
			$ids = array_filter( array_map( 'sanitize_text_field', explode( ',', $raw ) ) );
		}

		if ( empty( $ids ) ) {
			return new WP_REST_Response( [ 'error' => 'No service variation IDs provided.' ], 400 );
		}

		$api    = new Shar_Booking_Square_API();
		$result = $api->get_availability( $ids, $date );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( [
				'slots' => [],
				'error' => $result->get_error_message(),
			], 200 );
		}

		return new WP_REST_Response( [ 'slots' => $result, 'error' => null ], 200 );
	}

	public function charge_and_book( WP_REST_Request $request ): WP_REST_Response {
		try {
			return $this->charge_and_book_inner( $request );
		} catch ( \Throwable $e ) {
			error_log( 'Shar Booking charge_and_book exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() );
			return new WP_REST_Response( [ 'error' => 'Server error: ' . $e->getMessage() ], 500 );
		}
	}

	private function charge_and_book_inner( WP_REST_Request $request ): WP_REST_Response {
		$params      = $request->get_json_params();
		$source_id   = sanitize_text_field( $params['source_id'] ?? '' );
		$services_raw= $params['services'] ?? [];
		$start_at    = sanitize_text_field( $params['start_at'] ?? '' );
		$first_name  = sanitize_text_field( $params['first_name'] ?? '' );
		$last_name   = sanitize_text_field( $params['last_name'] ?? '' );
		$email       = sanitize_email( $params['email'] ?? '' );
		$phone       = sanitize_text_field( $params['phone'] ?? '' );

		if ( ! $source_id || empty( $services_raw ) || ! $start_at || ! $email ) {
			return new WP_REST_Response( [ 'error' => 'Missing required fields.' ], 400 );
		}

		$opts        = get_option( 'shar_booking_settings', [] );
		$location_id = $opts['location_id'] ?? '';
		$api         = new Shar_Booking_Square_API();
		$sq_client   = $api->get_client();

		// ── 1. Calculate totals ───────────────────────────────────────────────
		$total_cents = 0;
		$item_names  = [];
		foreach ( $services_raw as $svc ) {
			$total_cents += (int) round( (float) ( $svc['price'] ?? 0 ) * 100 );
			$item_names[] = sanitize_text_field( $svc['name'] ?? '' );
		}

		$deposit_percent = (int) ( $opts['deposit_percent'] ?? 100 );
		if ( $deposit_percent < 1 || $deposit_percent > 100 ) {
			$deposit_percent = 100;
		}
		$charge_cents  = $deposit_percent >= 100 ? $total_cents : (int) round( $total_cents * $deposit_percent / 100 );
		$balance_cents = $total_cents - $charge_cents;

		$services_for_booking = array_map( function ( $svc ) {
			return [
				'variation_id'   => sanitize_text_field( $svc['variation_id'] ?? '' ),
				'team_member_id' => sanitize_text_field( $svc['team_member_id'] ?? '' ),
				'duration'       => (int) ( $svc['duration'] ?? 60 ),
			];
		}, $services_raw );

		// ── 2. Create Square customer ─────────────────────────────────────────
		$customer_id = $api->upsert_customer( $first_name, $last_name, $email, $phone );

		// ── 3. Create Square booking FIRST (before charging) ─────────────────
		$booking_error = null;
		$booking_id    = $api->create_booking( [
			'services'      => $services_for_booking,
			'start_at'      => $start_at,
			'customer_id'   => $customer_id,
			'customer_note' => $deposit_percent < 100
				? sprintf( 'Deposit paid online: $%.2f (%d%%). Balance due in person: $%.2f.', $charge_cents / 100, $deposit_percent, $balance_cents / 100 )
				: 'Booked & paid online.',
		], $booking_error );

		if ( ! $booking_id ) {
			return new WP_REST_Response( [
				'error' => 'Could not secure your appointment slot — it may have just been taken. Please try a different time. (' . ( $booking_error ?: 'unknown error' ) . ')',
			], 200 );
		}
		// ── 4. Charge card (booking exists — safe to charge) ─────────────────
		$note = implode( ' + ', $item_names ) . ' — ' . gmdate( 'D M j, Y', strtotime( $start_at ) );
		if ( $deposit_percent < 100 ) {
			$note .= sprintf( ' (%d%% deposit)', $deposit_percent );
		}

		$money = new \Square\Models\Money();
		$money->setAmount( $charge_cents );
		$money->setCurrency( get_woocommerce_currency() ?: 'USD' );

		$payment_body = new \Square\Models\CreatePaymentRequest( $source_id, wp_generate_uuid4() );
		$payment_body->setAmountMoney( $money );
		$payment_body->setLocationId( $location_id );
		$payment_body->setNote( $note );
		$payment_body->setBuyerEmailAddress( $email );

		$pay_response = $sq_client->getPaymentsApi()->createPayment( $payment_body );

		if ( ! $pay_response->isSuccess() ) {
			// Payment failed — cancel the booking so the slot is freed.
			$cancel_req = new \Square\Models\CancelBookingRequest();
			$sq_client->getBookingsApi()->cancelBooking( $booking_id, $cancel_req );

			$errors = $pay_response->getErrors();
			$msg    = $errors ? $errors[0]->getDetail() : 'Payment failed.';
			return new WP_REST_Response( [ 'error' => $msg ], 200 );
		}

		$payment_id = $pay_response->getResult()->getPayment()->getId();

		// ── 5. Create WooCommerce order (for records) ─────────────────────────
		$order = wc_create_order();
		foreach ( $services_raw as $svc ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( sanitize_text_field( $svc['name'] ?? 'Service' ) );
			$fee->set_amount( (float) ( $svc['price'] ?? 0 ) );
			$fee->set_total( (float) ( $svc['price'] ?? 0 ) );
			$fee->set_tax_status( 'none' );
			$order->add_item( $fee );
		}
		$address = [ 'first_name' => $first_name, 'last_name' => $last_name, 'email' => $email, 'phone' => $phone ];
		$order->set_address( $address, 'billing' );
		$order->update_meta_data( '_shar_booking_start_at', $start_at );
		$order->update_meta_data( '_shar_square_payment_id', $payment_id );
		$order->update_meta_data( '_shar_square_booking_id', $booking_id );
		$order->update_meta_data( '_shar_deposit_percent', $deposit_percent );
		$order->update_meta_data( '_shar_deposit_cents', $charge_cents );
		$order->update_meta_data( '_shar_balance_cents', $balance_cents );
		$order->update_meta_data( '_shar_booking_services', wp_json_encode( $services_for_booking ) );

		if ( $deposit_percent < 100 ) {
			$order->add_order_note( sprintf(
				'Deposit charged: $%s (%d%%). Balance due at appointment: $%s.',
				number_format( $charge_cents / 100, 2 ),
				$deposit_percent,
				number_format( $balance_cents / 100, 2 )
			) );
		}
		$order->add_order_note( 'Square booking created: ' . $booking_id );
		$order->calculate_totals();
		$order->payment_complete( $payment_id );
		$order->save();

		// ── 5. Create Square Invoice for remaining balance ───────────────────
		$invoice_id  = null;
		$invoice_url = null;
		if ( $balance_cents > 0 && $customer_id ) {
			try {
				$invoice_id  = null;
				$invoice_url = null;
				$opts2       = get_option( 'shar_booking_settings', [] );
				$loc_id      = $opts2['location_id'] ?? $location_id;
				$sq_client   = $api->get_client();

				// Build a Square Order for the balance amount.
				$line_items = [];
				foreach ( $services_raw as $svc ) {
					$svc_price_cents = (int) round( (float) ( $svc['price'] ?? 0 ) * 100 );
					$balance_item_cents = (int) round( $svc_price_cents * ( 100 - $deposit_percent ) / 100 );
					if ( $balance_item_cents <= 0 ) continue;
					$li = new \Square\Models\OrderLineItem( '1' );
					$li->setName( sanitize_text_field( $svc['name'] ?? 'Service' ) . ' (balance due)' );
					$base = new \Square\Models\Money();
					$base->setAmount( $balance_item_cents );
					$base->setCurrency( get_woocommerce_currency() ?: 'USD' );
					$li->setBasePriceMoney( $base );
					$line_items[] = $li;
				}

				if ( ! empty( $line_items ) ) {
					$sq_order = new \Square\Models\Order( $loc_id );
					$sq_order->setLineItems( $line_items );
					$sq_order->setCustomerId( $customer_id );
					$order_req  = new \Square\Models\CreateOrderRequest();
					$order_req->setOrder( $sq_order );
					$order_req->setIdempotencyKey( wp_generate_uuid4() );
					$order_res  = $sq_client->getOrdersApi()->createOrder( $order_req );

					if ( $order_res->isSuccess() ) {
						$sq_order_id = $order_res->getResult()->getOrder()->getId();

						// Due date = appointment date.
						try {
							$appt_dt  = new DateTime( $start_at );
							$due_date = $appt_dt->format( 'Y-m-d' );
						} catch ( Exception $e ) {
							$due_date = gmdate( 'Y-m-d', strtotime( $start_at ) );
						}

						$payment_req = new \Square\Models\InvoicePaymentRequest();
						$payment_req->setRequestType( \Square\Models\InvoiceRequestType::BALANCE );
						$payment_req->setDueDate( $due_date );
						$payment_req->setAutomaticPaymentSource( \Square\Models\InvoiceAutomaticPaymentSource::NONE );

						$invoice = new \Square\Models\Invoice();
						$invoice->setLocationId( $loc_id );
						$invoice->setOrderId( $sq_order_id );
						$invoice->setPaymentRequests( [ $payment_req ] );
						$invoice->setDeliveryMethod( \Square\Models\InvoiceDeliveryMethod::EMAIL );
						$invoice->setTitle( implode( ' + ', $item_names ) . ' — Balance Due' );
						$recipient = new \Square\Models\InvoiceRecipient();
						$recipient->setCustomerId( $customer_id );
						$invoice->setPrimaryRecipient( $recipient );
						$accepted = new \Square\Models\InvoiceAcceptedPaymentMethods();
						$accepted->setCard( true );
						$accepted->setSquareGiftCard( false );
						$accepted->setBankAccount( false );
						$invoice->setAcceptedPaymentMethods( $accepted );

						$inv_req = new \Square\Models\CreateInvoiceRequest( $invoice );
						$inv_req->setIdempotencyKey( wp_generate_uuid4() );
						$inv_res = $sq_client->getInvoicesApi()->createInvoice( $inv_req );

						if ( $inv_res->isSuccess() ) {
							$created_invoice = $inv_res->getResult()->getInvoice();
							$invoice_id      = $created_invoice->getId();
							$invoice_version = $created_invoice->getVersion();

							// Publish so Square emails it to the client.
							$pub_req = new \Square\Models\PublishInvoiceRequest( $invoice_version );
							$pub_req->setIdempotencyKey( wp_generate_uuid4() );
							$pub_res = $sq_client->getInvoicesApi()->publishInvoice( $invoice_id, $pub_req );

							if ( $pub_res->isSuccess() ) {
								$invoice_url = $pub_res->getResult()->getInvoice()->getPublicUrl();
								$order->update_meta_data( '_shar_square_invoice_id', $invoice_id );
								$order->add_order_note( sprintf( 'Square invoice created for balance $%s: %s', number_format( $balance_cents / 100, 2 ), $invoice_url ?: $invoice_id ) );
							} else {
								$inv_errors = $pub_res->getErrors();
								error_log( 'Shar Booking: invoice publish failed — ' . ( $inv_errors ? $inv_errors[0]->getDetail() : 'unknown' ) );
							}
						} else {
							$inv_errors = $inv_res->getErrors();
							error_log( 'Shar Booking: invoice create failed — ' . ( $inv_errors ? $inv_errors[0]->getDetail() : 'unknown' ) );
						}
					} else {
						$ord_errors = $order_res->getErrors();
						error_log( 'Shar Booking: Square order for invoice failed — ' . ( $ord_errors ? $ord_errors[0]->getDetail() : 'unknown' ) );
					}
				}
				$order->save();
			} catch ( \Throwable $e ) {
				error_log( 'Shar Booking: invoice creation exception — ' . $e->getMessage() );
			}
		}

		// ── 6. Send booking confirmation email ───────────────────────────────
		try {
			self::send_confirmation_email( [
				'email'            => $email,
				'first_name'       => $first_name,
				'last_name'        => $last_name,
				'services'         => $item_names,
				'start_at'         => $start_at,
				'order_id'         => $order->get_id(),
				'total'            => $total_cents / 100,
				'deposit_percent'  => $deposit_percent,
				'deposit_paid'     => $charge_cents / 100,
				'balance_due'      => $balance_cents / 100,
			] );
		} catch ( \Throwable $e ) {
			error_log( 'Shar Booking: confirmation email failed — ' . $e->getMessage() );
		}

		return new WP_REST_Response( [
			'success'           => true,
			'payment_captured'  => true,
			'booking_id'        => $booking_id,
			'booking_created'   => ! empty( $booking_id ),
			'booking_error'     => $booking_error,
			'order_id'          => $order->get_id(),
			'deposit_percent'   => $deposit_percent,
			'deposit_paid'      => $charge_cents / 100,
			'balance_due'       => $balance_cents / 100,
		], 200 );
	}

	private static function send_confirmation_email( array $data ) {
		$email      = $data['email'];
		$first_name = $data['first_name'];
		$services   = implode( ' + ', $data['services'] );
		try {
			$tz_string = get_option( 'timezone_string' ) ?: 'UTC';
			$dt        = new DateTime( $data['start_at'], new DateTimeZone( 'UTC' ) );
			$dt->setTimezone( new DateTimeZone( $tz_string ) );
			$date_str  = $dt->format( 'l, F j, Y \a\t g:i A' );
		} catch ( \Exception $e ) {
			$date_str = $data['start_at'];
		}
		$order_id        = $data['order_id'];
		$total           = number_format( (float) $data['total'], 2 );
		$deposit_percent = (int) ( $data['deposit_percent'] ?? 100 );
		$is_deposit      = $deposit_percent < 100;
		$deposit_paid    = number_format( (float) ( $data['deposit_paid'] ?? $data['total'] ), 2 );
		$balance_due     = number_format( (float) ( $data['balance_due'] ?? 0 ), 2 );
		$site_name       = get_bloginfo( 'name' );
		$site_email      = get_option( 'admin_email' );

		$subject = 'Your appointment is confirmed — ' . $site_name;

		$message  = "Hi {$first_name},\n\n";
		$message .= "Your appointment has been confirmed. Here are your booking details:\n\n";
		$message .= "Service:     {$services}\n";
		$message .= "Date & time: {$date_str}\n";
		if ( $is_deposit ) {
			$message .= "Service total:     \${$total}\n";
			$message .= "Deposit paid now:  \${$deposit_paid} ({$deposit_percent}%)\n";
			$message .= "Balance due at appointment: \${$balance_due}\n";
		} else {
			$message .= "Total paid:  \${$total}\n";
		}
		$message .= "Order #:     {$order_id}\n\n";
		$message .= "If you need to cancel or reschedule, please contact us as soon as possible.\n\n";
		$message .= "Thank you,\n{$site_name}";

		$headers = [
			'Content-Type: text/plain; charset=UTF-8',
			'From: ' . $site_name . ' <' . $site_email . '>',
		];

		wp_mail( $email, $subject, $message, $headers );

		// Also notify the salon owner.
		$admin_message  = "New booking received!\n\n";
		$admin_message .= "Customer:    {$first_name} {$data['last_name']} <{$email}>\n";
		$admin_message .= "Service:     {$services}\n";
		$admin_message .= "Date & time: {$date_str}\n";
		if ( $is_deposit ) {
			$admin_message .= "Service total:     \${$total}\n";
			$admin_message .= "Deposit charged:   \${$deposit_paid} ({$deposit_percent}%)\n";
			$admin_message .= "Balance due at appointment: \${$balance_due}\n";
		} else {
			$admin_message .= "Total:       \${$total}\n";
		}
		$admin_message .= "Order #:     {$order_id}\n";

		wp_mail( $site_email, 'New booking — ' . $services, $admin_message, $headers );
	}
}
