<?php
defined( 'ABSPATH' ) || exit;

class Shar_Booking_Admin_Settings {

	public function __construct() {
		add_action( 'admin_menu', [ $this, 'add_menu' ] );
		add_action( 'admin_init', [ $this, 'register_settings' ] );
		add_action( 'add_meta_boxes', [ $this, 'add_service_meta_box' ] );
		add_action( 'save_post_shar-service', [ $this, 'save_service_meta' ] );
		add_action( 'wp_ajax_shar_fetch_square_services', [ $this, 'ajax_fetch_square_services' ] );
		add_action( 'wp_ajax_shar_sync_services', [ $this, 'ajax_sync_services' ] );
		add_action( 'wp_ajax_shar_debug_availability', [ $this, 'ajax_debug_availability' ] );
	}

	public function add_menu() {
		add_options_page(
			'Shar Booking Settings',
			'Shar Booking',
			'manage_options',
			'shar-booking',
			[ $this, 'render_settings_page' ]
		);
	}

	public function register_settings() {
		register_setting( 'shar_booking', 'shar_booking_settings', [
			'sanitize_callback' => [ $this, 'sanitize_settings' ],
		] );

		add_settings_section( 'square', 'Square API', '__return_false', 'shar-booking' );

		add_settings_field( 'environment', 'Environment', function () {
			$opts = get_option( 'shar_booking_settings', [] );
			$val  = $opts['environment'] ?? 'sandbox';
			echo '<select name="shar_booking_settings[environment]">';
			echo '<option value="sandbox"' . selected( $val, 'sandbox', false ) . '>Sandbox (testing)</option>';
			echo '<option value="production"' . selected( $val, 'production', false ) . '>Production (live)</option>';
			echo '</select>';
		}, 'shar-booking', 'square' );

		add_settings_field( 'access_token', 'Access Token', function () {
			$opts = get_option( 'shar_booking_settings', [] );
			echo '<input type="password" name="shar_booking_settings[access_token]" value="' . esc_attr( $opts['access_token'] ?? '' ) . '" class="regular-text">';
			echo '<p class="description">Square Developer Dashboard → Applications → your app → Credentials → <strong>Access Token</strong>.</p>';
		}, 'shar-booking', 'square' );

		add_settings_field( 'location_id', 'Location ID', function () {
			$opts = get_option( 'shar_booking_settings', [] );
			echo '<input type="text" name="shar_booking_settings[location_id]" value="' . esc_attr( $opts['location_id'] ?? '' ) . '" class="regular-text">';
			echo '<p class="description">Square Dashboard → <strong>Settings → Locations</strong> → click your location name → copy the <em>Location ID</em> shown on that page (starts with L).</p>';
		}, 'shar-booking', 'square' );

		add_settings_field( 'webhook_secret', 'Webhook Signature Key', function () {
			$opts = get_option( 'shar_booking_settings', [] );
			$url  = rest_url( 'shar/v1/webhook' );
			echo '<input type="password" name="shar_booking_settings[webhook_secret]" value="' . esc_attr( $opts['webhook_secret'] ?? '' ) . '" class="regular-text">';
			echo '<p class="description">Square Developer Dashboard → your app → Webhooks → your webhook → <strong>Signature Key</strong>.</p>';
			echo '<p class="description">Your webhook URL to paste in Square: <code>' . esc_html( $url ) . '</code></p>';
		}, 'shar-booking', 'square' );

		add_settings_field( 'application_id', 'Application ID', function () {
			$opts = get_option( 'shar_booking_settings', [] );
			echo '<input type="text" name="shar_booking_settings[application_id]" value="' . esc_attr( $opts['application_id'] ?? '' ) . '" class="regular-text">';
			echo '<p class="description">Square Developer Dashboard → your app → <strong>Credentials</strong> → <em>Application ID</em> (starts with sq0idp-). Needed for the in-modal card payment form.</p>';
		}, 'shar-booking', 'square' );

		add_settings_field( 'deposit_percent', 'Deposit %', function () {
			$opts = get_option( 'shar_booking_settings', [] );
			$val  = $opts['deposit_percent'] ?? 100;
			echo '<input type="number" min="1" max="100" name="shar_booking_settings[deposit_percent]" value="' . esc_attr( $val ) . '" class="small-text"> %';
			echo '<p class="description">Percentage of the service price to charge online at booking time. The rest is collected in person at the appointment. Set to 100 to charge the full price online (default).</p>';
		}, 'shar-booking', 'square' );
	}

	public function sanitize_settings( array $input ): array {
		$deposit_percent = (int) ( $input['deposit_percent'] ?? 100 );
		if ( $deposit_percent < 1 || $deposit_percent > 100 ) {
			$deposit_percent = 100;
		}

		return [
			'environment'      => in_array( $input['environment'] ?? '', [ 'sandbox', 'production' ], true ) ? $input['environment'] : 'sandbox',
			'access_token'     => sanitize_text_field( $input['access_token'] ?? '' ),
			'location_id'      => sanitize_text_field( $input['location_id'] ?? '' ),
			'application_id'   => sanitize_text_field( $input['application_id'] ?? '' ),
			'webhook_secret'   => sanitize_text_field( $input['webhook_secret'] ?? '' ),
			'deposit_percent'  => $deposit_percent,
		];
	}

	public function render_settings_page() {
		echo '<div class="wrap"><h1>Shar Booking Settings</h1>';
		echo '<p>After saving your credentials, edit each <strong>Service</strong> post — you will see a <strong>Booking Settings</strong> box where you pick the matching Square service from a dropdown.</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'shar_booking' );
		do_settings_sections( 'shar-booking' );
		submit_button();
		echo '</form>';

		?>
		<hr>
		<h2>Test Connection</h2>
		<p>Click below to test your Square credentials and see exactly what is returned.</p>
		<button id="shar-test-btn" class="button button-secondary">Run Connection Test</button>
		<pre id="shar-test-output" style="background:#1e1e1e;color:#d4d4d4;padding:16px;margin-top:12px;max-height:400px;overflow:auto;display:none;white-space:pre-wrap;word-break:break-all;font-size:12px;border-radius:4px"></pre>
		<script>
		document.getElementById('shar-test-btn').addEventListener('click', function () {
			const out = document.getElementById('shar-test-output');
			out.style.display = 'block';
			out.textContent   = 'Calling AJAX endpoint…';

			const nonce = '<?php echo esc_js( wp_create_nonce( 'shar_admin_nonce' ) ); ?>';
			const url   = ajaxurl + '?action=shar_fetch_square_services&_wpnonce=' + nonce;

			out.textContent += '\nURL: ' + url;

			fetch(url)
				.then(function (r) {
					out.textContent += '\nHTTP status: ' + r.status;
					return r.text();
				})
				.then(function (text) {
					out.textContent += '\n\nRaw response:\n' + text;
					try {
						const json = JSON.parse(text);
						out.textContent += '\n\nParsed (' + (Array.isArray(json) ? json.length + ' services' : 'object') + '):\n' + JSON.stringify(json, null, 2);
					} catch(e) {
						out.textContent += '\n\n(Response is not valid JSON — this usually means a PHP error)';
					}
				})
				.catch(function (err) {
					out.textContent += '\n\nFetch error: ' + err;
				});
		});
		</script>

		<hr>
		<h2>Sync Services from Square</h2>
		<p>Pulls all your Square Appointments services and categories, and automatically creates/updates the Service posts on this site. Run this whenever you add or change services in Square.</p>
		<button id="shar-sync-btn" class="button button-primary">Sync Services Now</button>
		<pre id="shar-sync-output" style="background:#1e1e1e;color:#d4d4d4;padding:16px;margin-top:12px;max-height:300px;overflow:auto;display:none;white-space:pre-wrap;border-radius:4px;font-size:12px"></pre>
		<script>
		document.getElementById('shar-sync-btn').addEventListener('click', function () {
			const btn = this;
			const out = document.getElementById('shar-sync-output');
			btn.disabled    = true;
			btn.textContent = 'Syncing…';
			out.style.display = 'block';
			out.textContent   = 'Contacting Square…';

			fetch(ajaxurl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: 'action=shar_sync_services&_wpnonce=<?php echo esc_js( wp_create_nonce( 'shar_admin_nonce' ) ); ?>',
			})
			.then(function (r) { return r.json(); })
			.then(function (data) {
				if (data.error) {
					out.textContent = '✖ Error: ' + data.error;
				} else {
					out.textContent = '✔ Done!\n\n'
						+ 'Services created : ' + data.created + '\n'
						+ 'Services updated : ' + data.updated + '\n'
						+ 'Categories synced: ' + data.categories + '\n'
						+ (data.errors && data.errors.length ? '\nWarnings:\n' + data.errors.join('\n') : '');
				}
				btn.disabled    = false;
				btn.textContent = 'Sync Services Now';
			})
			.catch(function (err) {
				out.textContent   = '✖ Network error: ' + err;
				btn.disabled    = false;
				btn.textContent = 'Sync Services Now';
			});
		});
		</script>

		<hr>
		<h2>Debug Availability</h2>
		<p>Tests <code>searchAvailability</code> against Square for a specific service and date. Pick any service that is synced and a date in the future.</p>
		<table class="form-table" style="width:auto">
			<tr>
				<th><label for="dbg-var-id">Service Variation ID</label></th>
				<td><input type="text" id="dbg-var-id" class="regular-text" placeholder="paste variation ID"></td>
			</tr>
			<tr>
				<th><label for="dbg-date">Date</label></th>
				<td><input type="date" id="dbg-date"></td>
			</tr>
		</table>
		<button id="shar-avail-btn" class="button button-secondary">Test Availability</button>
		<pre id="shar-avail-output" style="background:#1e1e1e;color:#d4d4d4;padding:16px;margin-top:12px;max-height:500px;overflow:auto;display:none;white-space:pre-wrap;word-break:break-all;font-size:12px;border-radius:4px"></pre>
		<script>
		document.getElementById('shar-avail-btn').addEventListener('click', function () {
			const out    = document.getElementById('shar-avail-output');
			const varId  = document.getElementById('dbg-var-id').value.trim();
			const date   = document.getElementById('dbg-date').value;
			const nonce  = '<?php echo esc_js( wp_create_nonce( 'shar_admin_nonce' ) ); ?>';

			if (!varId || !date) { alert('Fill in both fields.'); return; }

			out.style.display = 'block';
			out.textContent   = 'Calling Square searchAvailability…';

			fetch(ajaxurl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: 'action=shar_debug_availability&_wpnonce=' + nonce + '&variation_id=' + encodeURIComponent(varId) + '&date=' + encodeURIComponent(date),
			})
			.then(function (r) { return r.text(); })
			.then(function (text) {
				try {
					const json = JSON.parse(text);
					out.textContent = JSON.stringify(json, null, 2);
				} catch(e) {
					out.textContent = text;
				}
			})
			.catch(function (err) { out.textContent = 'Fetch error: ' + err; });
		});
		</script>
		<?php
		echo '</div>';
	}

	// ── Service meta box ──────────────────────────────────────────────────────
	public function add_service_meta_box() {
		add_meta_box(
			'shar_service_booking',
			'Booking Settings',
			[ $this, 'render_service_meta_box' ],
			'shar-service',
			'side',
			'high'
		);
	}

	public function render_service_meta_box( WP_Post $post ) {
		wp_nonce_field( 'shar_service_booking_nonce', 'shar_service_booking_nonce' );

		$saved_variation_id   = get_post_meta( $post->ID, '_square_service_variation_id', true );
		$saved_variation_name = get_post_meta( $post->ID, '_square_service_variation_name', true );
		$saved_price          = get_post_meta( $post->ID, '_booking_price', true );

		$opts  = get_option( 'shar_booking_settings', [] );
		$token = $opts['access_token'] ?? '';

		echo '<p><strong>Square Service</strong></p>';

		if ( ! $token ) {
			echo '<p style="color:#c00;">⚠ Add your Square Access Token in <a href="' . esc_url( admin_url( 'options-general.php?page=shar-booking' ) ) . '">Settings → Shar Booking</a> first.</p>';
		} else {
			echo '<select id="shar-square-service-select" name="square_service_variation_id" style="width:100%">';
			echo '<option value="">— Loading… —</option>';
			if ( $saved_variation_id ) {
				echo '<option value="' . esc_attr( $saved_variation_id ) . '" selected>' . esc_html( $saved_variation_name ?: $saved_variation_id ) . '</option>';
			}
			echo '</select>';
			echo '<input type="hidden" id="shar-square-variation-name" name="square_service_variation_name" value="' . esc_attr( $saved_variation_name ) . '">';
			// Hidden field updated by JS when a service is selected — stores the price from Square.
			echo '<input type="hidden" id="shar-square-price" name="booking_price" value="' . esc_attr( $saved_price ) . '">';
			echo '<p id="shar-service-meta" class="description" style="margin-top:6px">';
			if ( $saved_price ) {
				echo 'Price: <strong>$' . esc_html( number_format( (float) $saved_price, 2 ) ) . '</strong>';
				if ( $saved_variation_name ) echo ' &nbsp;·&nbsp; ' . esc_html( $saved_variation_name );
			}
			echo '</p>';
			echo '<p id="shar-service-error" class="description" style="color:#c00;display:none"></p>';
			?>
			<script>
			(function () {
				document.addEventListener('DOMContentLoaded', function () {
					const select    = document.getElementById('shar-square-service-select');
					const nameInput = document.getElementById('shar-square-variation-name');
					const priceInput= document.getElementById('shar-square-price');
					const metaP     = document.getElementById('shar-service-meta');
					const errorP    = document.getElementById('shar-service-error');
					const saved     = <?php echo wp_json_encode( $saved_variation_id ); ?>;
					let allServices = [];

					fetch(ajaxurl + '?action=shar_fetch_square_services&_wpnonce=<?php echo esc_js( wp_create_nonce( 'shar_admin_nonce' ) ); ?>')
						.then(function (r) { return r.json(); })
						.then(function (data) {
							if (!data || data.error) {
								select.innerHTML = '<option value="">⚠ ' + (data && data.error ? data.error : 'Could not load services') + '</option>';
								errorP.textContent = 'Could not load Square services. Check your Access Token and Location ID in Settings → Shar Booking.';
								errorP.style.display = '';
								return;
							}
							allServices = data;
							select.innerHTML = '<option value="">— Select a service —</option>';
							data.forEach(function (svc) {
								const opt = document.createElement('option');
								opt.value = svc.variation_id;
								opt.textContent = svc.name + (svc.duration ? ' (' + svc.duration + ' min)' : '') + (svc.price ? ' — $' + parseFloat(svc.price).toFixed(2) : '');
								if (svc.variation_id === saved) opt.selected = true;
								select.appendChild(opt);
							});
						})
						.catch(function (err) {
							select.innerHTML = '<option value="">Network error — try reloading</option>';
							errorP.textContent = 'Network error fetching Square services.';
							errorP.style.display = '';
						});

					select.addEventListener('change', function () {
						const id  = select.value;
						const svc = allServices.find(function (s) { return s.variation_id === id; });
						if (svc) {
							nameInput.value  = svc.name;
							priceInput.value = svc.price || '';
							metaP.innerHTML  = 'Price: <strong>$' + parseFloat(svc.price || 0).toFixed(2) + '</strong>';
							errorP.style.display = 'none';
						} else {
							nameInput.value  = '';
							priceInput.value = '';
							metaP.innerHTML  = '';
						}
					});
				});
			})();
			</script>
			<?php
		}
	}

	public function save_service_meta( int $post_id ) {
		if ( ! isset( $_POST['shar_service_booking_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['shar_service_booking_nonce'] ) ), 'shar_service_booking_nonce' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		update_post_meta( $post_id, '_square_service_variation_id', sanitize_text_field( $_POST['square_service_variation_id'] ?? '' ) );
		update_post_meta( $post_id, '_square_service_variation_name', sanitize_text_field( $_POST['square_service_variation_name'] ?? '' ) );
		// Price comes from Square via the hidden field — stored as a decimal string.
		$price = filter_var( $_POST['booking_price'] ?? '', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION );
		update_post_meta( $post_id, '_booking_price', $price ?: '' );
	}

	// ── AJAX: sync Square services into CPT posts ────────────────────────────
	public function ajax_sync_services() {
		check_ajax_referer( 'shar_admin_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json( [ 'error' => 'Unauthorized.' ] );
		}
		if ( ! class_exists( '\Square\SquareClient' ) ) {
			wp_send_json( [ 'error' => 'Square SDK not loaded. Make sure WooCommerce Square is active.' ] );
		}

		$api    = new Shar_Booking_Square_API();
		$result = $api->sync_services_to_cpt();

		wp_send_json( $result );
	}

	// ── AJAX: debug availability ──────────────────────────────────────────────
	public function ajax_debug_availability() {
		check_ajax_referer( 'shar_admin_nonce' );
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized' );

		$variation_id = sanitize_text_field( $_POST['variation_id'] ?? '' );
		$date         = sanitize_text_field( $_POST['date'] ?? '' );
		$opts         = get_option( 'shar_booking_settings', [] );
		$location_id  = $opts['location_id'] ?? '';
		$environment  = $opts['environment'] ?? 'sandbox';
		$token        = $opts['access_token'] ?? '';

		$debug = [
			'request' => [
				'variation_id' => $variation_id,
				'date'         => $date,
				'location_id'  => $location_id,
				'environment'  => $environment,
				'token_prefix' => $token ? substr( $token, 0, 8 ) . '…' : '(empty)',
			],
		];

		if ( ! class_exists( '\Square\SquareClient' ) ) {
			$debug['error'] = 'Square SDK not loaded.';
			wp_send_json( $debug );
		}

		// Call Square directly here so we can capture the raw response.
		$env_const = $environment === 'production' ? \Square\Environment::PRODUCTION : \Square\Environment::SANDBOX;
		$client    = new \Square\SquareClient( [ 'accessToken' => $token, 'environment' => $env_const ] );

		try {
			$tz       = new DateTimeZone( wp_timezone_string() );
			$start_dt = new DateTime( $date . ' 00:00:00', $tz );
			$end_dt   = new DateTime( $date . ' 23:59:59', $tz );
			$start_at = $start_dt->format( DateTime::RFC3339 );
			$end_at   = $end_dt->format( DateTime::RFC3339 );
		} catch ( Exception $e ) {
			$start_at = $date . 'T00:00:00Z';
			$end_at   = $date . 'T23:59:59Z';
		}

		$debug['request']['start_at'] = $start_at;
		$debug['request']['end_at']   = $end_at;

		$time_range = new \Square\Models\TimeRange();
		$time_range->setStartAt( $start_at );
		$time_range->setEndAt( $end_at );

		$segment = new \Square\Models\SegmentFilter( $variation_id );
		$filter  = new \Square\Models\SearchAvailabilityFilter( $time_range );
		$filter->setLocationId( $location_id );
		$filter->setSegmentFilters( [ $segment ] );

		$query   = new \Square\Models\SearchAvailabilityQuery( $filter );
		$request = new \Square\Models\SearchAvailabilityRequest( $query );

		$response = $client->getBookingsApi()->searchAvailability( $request );

		if ( $response->isSuccess() ) {
			$availabilities = $response->getResult()->getAvailabilities() ?? [];
			$debug['success']      = true;
			$debug['slots_count']  = count( $availabilities );
			$debug['slots']        = array_map( function ( $a ) {
				return [
					'start_at' => $a->getStartAt(),
					'segments' => array_map( function ( $s ) {
						return [
							'team_member_id'   => $s->getTeamMemberId(),
							'service_variation_id' => $s->getServiceVariationId(),
						];
					}, $a->getAppointmentSegments() ?? [] ),
				];
			}, $availabilities );

			if ( empty( $availabilities ) ) {
				$debug['hint'] = 'Square returned 0 slots. Common reasons: (1) No staff have working hours set in Square Appointments → Staff. (2) The service is not assigned to any staff member. (3) All slots are already booked. (4) The date is outside staff working hours.';
			}
		} else {
			$errors        = $response->getErrors() ?? [];
			$debug['success'] = false;
			$debug['errors']  = array_map( function ( $e ) {
				return [
					'category' => $e->getCategory(),
					'code'     => $e->getCode(),
					'detail'   => $e->getDetail(),
					'field'    => $e->getField(),
				];
			}, $errors );
		}

		wp_send_json( $debug );
	}

	// ── AJAX: fetch Square Appointments services ──────────────────────────────
	public function ajax_fetch_square_services() {
		check_ajax_referer( 'shar_admin_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json( [ 'error' => 'Unauthorized.' ] );
		}

		$opts  = get_option( 'shar_booking_settings', [] );
		$token = $opts['access_token'] ?? '';
		$loc   = $opts['location_id'] ?? '';
		$env   = $opts['environment'] ?? 'sandbox';

		if ( ! $token ) {
			wp_send_json( [ 'error' => 'No Access Token saved. Go to Settings → Shar Booking and save your token first.' ] );
		}
		if ( ! $loc ) {
			wp_send_json( [ 'error' => 'No Location ID saved. Go to Settings → Shar Booking and save your Location ID first.' ] );
		}

		if ( ! class_exists( '\Square\SquareClient' ) ) {
			wp_send_json( [ 'error' => 'Square SDK not loaded. Make sure WooCommerce Square plugin is active.' ] );
		}

		$api      = new Shar_Booking_Square_API();
		$services = $api->list_appointment_services();

		if ( is_wp_error( $services ) ) {
			wp_send_json( [ 'error' => $services->get_error_message(), 'env' => $env, 'location_id' => $loc ] );
		}

		if ( empty( $services ) ) {
			wp_send_json( [ 'error' => 'Square returned 0 services. Make sure you have services set up in Square Appointments (Square Dashboard → Appointments → Services). Using environment: ' . $env ] );
		}

		wp_send_json( $services );
	}
}
