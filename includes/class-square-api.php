<?php
defined( 'ABSPATH' ) || exit;

class Shar_Booking_Square_API {

	private $client;

	public function get_client() { return $this->client; }

	public function __construct() {
		$options     = get_option( 'shar_booking_settings', [] );
		$token       = $options['access_token'] ?? '';
		$environment = ( $options['environment'] ?? 'sandbox' ) === 'production'
			? \Square\Environment::PRODUCTION
			: \Square\Environment::SANDBOX;

		$this->client = new \Square\SquareClient( [
			'accessToken' => $token,
			'environment' => $environment,
		] );
	}

	/**
	 * Returns available time slots for a given service variation and date.
	 *
	 * @param string $service_variation_id Square catalog item variation ID.
	 * @param string $date                 Date in Y-m-d format.
	 * @return array List of slots: [ 'start_at' => ISO8601, 'team_member_id' => string ]
	 */
	/**
	 * Returns available time slots for one or more service variation IDs on a given date.
	 * Returns array of slots or WP_Error on failure.
	 *
	 * @param string|array $service_variation_ids One or more Square variation IDs.
	 * @param string       $date                  Date in Y-m-d format (local date).
	 */
	public function get_availability( $service_variation_ids, string $date, string $end_date = '' ) {
		$options     = get_option( 'shar_booking_settings', [] );
		$location_id = $options['location_id'] ?? '';
		$timezone    = wp_timezone_string();

		// Build RFC3339 timestamps — supports single date or date range.
		try {
			$tz       = new DateTimeZone( $timezone );
			$start_dt = new DateTime( $date . ' 00:00:00', $tz );
			$end_dt   = new DateTime( ( $end_date ?: $date ) . ' 23:59:59', $tz );
			$start_at = $start_dt->format( DateTime::RFC3339 );
			$end_at   = $end_dt->format( DateTime::RFC3339 );
		} catch ( Exception $e ) {
			$start_at = $date . 'T00:00:00Z';
			$end_at   = ( $end_date ?: $date ) . 'T23:59:59Z';
		}

		$ids = (array) $service_variation_ids;

		// One SegmentFilter per service — Square chains them sequentially.
		$segment_filters = array_map( function ( $id ) {
			return new \Square\Models\SegmentFilter( $id );
		}, $ids );

		$time_range = new \Square\Models\TimeRange();
		$time_range->setStartAt( $start_at );
		$time_range->setEndAt( $end_at );

		$filter = new \Square\Models\SearchAvailabilityFilter( $time_range );
		$filter->setLocationId( $location_id );
		$filter->setSegmentFilters( $segment_filters );

		$query = new \Square\Models\SearchAvailabilityQuery( $filter );
		$request = new \Square\Models\SearchAvailabilityRequest( $query );

		$response = $this->client->getBookingsApi()->searchAvailability( $request );

		if ( ! $response->isSuccess() ) {
			$errors = $response->getErrors();
			$msg    = $errors ? $errors[0]->getDetail() : 'Square availability check failed.';
			return new WP_Error( 'square_availability', $msg );
		}

		$slots = [];
		foreach ( $response->getResult()->getAvailabilities() ?? [] as $avail ) {
			$team_member_ids = [];
			foreach ( $avail->getAppointmentSegments() ?? [] as $seg ) {
				$team_member_ids[] = $seg->getTeamMemberId();
			}
			$slots[] = [
				'start_at'        => $avail->getStartAt(),
				'team_member_ids' => $team_member_ids,
			];
		}

		return $slots;
	}

	/**
	 * Creates a booking in Square Appointments.
	 */
	public function create_booking( array $data, &$error_message = null ): ?string {
		$options     = get_option( 'shar_booking_settings', [] );
		$location_id = $options['location_id'] ?? '';

		// Support multiple services: $data['services'] = [ [variation_id, team_member_id, duration], ... ]
		// Falls back to single-service legacy format.
		$services_input = $data['services'] ?? [ [
			'variation_id'   => $data['service_variation_id'],
			'team_member_id' => $data['team_member_id'],
			'duration'       => $data['duration'] ?? 60,
		] ];

		$segments = [];
		foreach ( $services_input as $svc ) {
			$team_member_id = ! empty( $svc['team_member_id'] ) ? (string) $svc['team_member_id'] : '';

			$seg = new \Square\Models\AppointmentSegment( $team_member_id );
			$seg->setDurationMinutes( (int) ( $svc['duration'] ?? 60 ) );
			$seg->setServiceVariationId( $svc['variation_id'] );

			if ( $team_member_id ) {
				$seg->setTeamMemberId( $team_member_id );
			} else {
				$seg->setAnyTeamMember( true );
			}

			// service_variation_version is required by Square Bookings API.
			$version = ! empty( $svc['variation_version'] )
				? (int) $svc['variation_version']
				: $this->get_variation_version( $svc['variation_id'] );
			if ( $version ) {
				$seg->setServiceVariationVersion( $version );
			}

			$segments[] = $seg;
		}

		if ( empty( $location_id ) ) {
			$error_message = 'Location ID not configured in Shar Booking settings.';
			error_log( 'Shar Booking: createBooking aborted — ' . $error_message );
			return null;
		}

		$booking = new \Square\Models\Booking();
		$booking->setStartAt( $data['start_at'] );
		$booking->setLocationId( $location_id );
		$booking->setAppointmentSegments( $segments );
		$booking->setCustomerNote( $data['customer_note'] ?? '' );

		// Attach customer if we have details.
		if ( ! empty( $data['customer_id'] ) ) {
			$booking->setCustomerId( $data['customer_id'] );
		}

		$request = new \Square\Models\CreateBookingRequest( $booking );
		$request->setIdempotencyKey( wp_generate_uuid4() );

		$response = $this->client->getBookingsApi()->createBooking( $request );

		if ( ! $response->isSuccess() ) {
			$errors        = $response->getErrors();
			$error_message = $errors ? $errors[0]->getCode() . ': ' . $errors[0]->getDetail() : 'Unknown error';
			error_log( 'Shar Booking: createBooking failed — ' . $error_message );
			return null;
		}

		return $response->getResult()->getBooking()->getId();
	}

	/**
	 * Fetches the current catalog version of a service variation — required by the
	 * Bookings API's service_variation_version field. Must be looked up server-side;
	 * the client never has an authoritative value.
	 */
	private function get_variation_version( string $variation_id ): ?int {
		if ( empty( $variation_id ) ) {
			return null;
		}

		$response = $this->client->getCatalogApi()->retrieveCatalogObject( $variation_id );

		if ( ! $response->isSuccess() ) {
			$errors = $response->getErrors();
			error_log( 'Shar Booking: get_variation_version failed for ' . $variation_id . ' — ' . ( $errors ? $errors[0]->getDetail() : 'unknown error' ) );
			return null;
		}

		return $response->getResult()->getObject()->getVersion();
	}

	/**
	 * Lists all services from Square Appointments (via Catalog API).
	 * Returns array of [ 'name', 'variation_id', 'duration', 'price' ] or WP_Error.
	 */
	public function list_appointment_services() {
		$response = $this->client->getCatalogApi()->listCatalog( null, 'ITEM' );

		if ( ! $response->isSuccess() ) {
			$errors = $response->getErrors();
			$msg    = $errors ? $errors[0]->getDetail() : 'Unknown error from Square API.';
			return new WP_Error( 'square_api', $msg );
		}

		$services = [];
		$objects  = $response->getResult()->getObjects() ?? [];

		foreach ( $objects as $item ) {
			$item_data = $item->getItemData();
			if ( ! $item_data ) {
				continue;
			}

			// Only include Appointments services — filter out regular retail products.
			$product_type = $item_data->getProductType();
			if ( $product_type && $product_type !== 'APPOINTMENTS_SERVICE' ) {
				continue;
			}

			$name       = $item_data->getName() ?? 'Unnamed';
			$variations = $item_data->getVariations() ?? [];

			foreach ( $variations as $var ) {
				$var_data = $var->getItemVariationData();
				if ( ! $var_data ) {
					continue;
				}

				// Duration (stored in milliseconds in Square).
				$duration = null;
				$ms       = method_exists( $var_data, 'getServiceDuration' ) ? $var_data->getServiceDuration() : null;
				if ( $ms ) {
					$duration = (int) ( $ms / 60000 );
				}

				// Price in cents → dollars.
				$price      = null;
				$price_money = $var_data->getPriceMoney();
				if ( $price_money ) {
					$price = $price_money->getAmount() / 100;
				}

				$var_name   = $var_data->getName();
				$label      = ( $var_name && $var_name !== 'Regular' ) ? $name . ' — ' . $var_name : $name;

				$services[] = [
					'name'         => $label,
					'variation_id' => $var->getId(),
					'duration'     => $duration,
					'price'        => $price,
				];
			}
		}

		// If no APPOINTMENTS_SERVICE items found, fall back to ALL items
		// (some accounts set up Appointments using REGULAR catalog items).
		if ( empty( $services ) ) {
			foreach ( $objects as $item ) {
				$item_data = $item->getItemData();
				if ( ! $item_data ) continue;

				$name       = $item_data->getName() ?? 'Unnamed';
				$variations = $item_data->getVariations() ?? [];

				foreach ( $variations as $var ) {
					$var_data = $var->getItemVariationData();
					if ( ! $var_data ) continue;

					$duration    = null;
					$ms          = method_exists( $var_data, 'getServiceDuration' ) ? $var_data->getServiceDuration() : null;
					if ( $ms ) $duration = (int) ( $ms / 60000 );

					$price       = null;
					$price_money = $var_data->getPriceMoney();
					if ( $price_money ) $price = $price_money->getAmount() / 100;

					$var_name   = $var_data->getName();
					$label      = ( $var_name && $var_name !== 'Regular' ) ? $name . ' — ' . $var_name : $name;

					$services[] = [
						'name'         => $label,
						'variation_id' => $var->getId(),
						'duration'     => $duration,
						'price'        => $price,
					];
				}
			}
		}

		return $services;
	}

	/**
	 * Creates or retrieves a Square Customer and returns their ID.
	 */
	public function upsert_customer( string $given_name, string $family_name, string $email, string $phone = '' ): ?string {
		$body = new \Square\Models\SearchCustomersRequest();
		$filter = new \Square\Models\CustomerFilter();
		$email_filter = new \Square\Models\CustomerTextFilter();
		$email_filter->setExact( $email );
		$filter->setEmailAddress( $email_filter );
		$query = new \Square\Models\CustomerQuery();
		$query->setFilter( $filter );
		$body->setQuery( $query );

		$search = $this->client->getCustomersApi()->searchCustomers( $body );

		if ( $search->isSuccess() ) {
			$customers = $search->getResult()->getCustomers();
			if ( ! empty( $customers ) ) {
				return $customers[0]->getId();
			}
		}

		// Create new customer.
		$new = new \Square\Models\CreateCustomerRequest();
		$new->setGivenName( $given_name );
		$new->setFamilyName( $family_name );
		$new->setEmailAddress( $email );
		if ( $phone ) {
			$new->setPhoneNumber( $phone );
		}
		$new->setIdempotencyKey( wp_generate_uuid4() );

		$create = $this->client->getCustomersApi()->createCustomer( $new );
		if ( $create->isSuccess() ) {
			return $create->getResult()->getCustomer()->getId();
		}

		return null;
	}

	/**
	 * Syncs Square Appointments services (and their categories) into WordPress CPT posts.
	 * Creates new posts, updates existing ones, assigns category taxonomy terms.
	 *
	 * @return array { created: int, updated: int, categories: int, errors: string[] }
	 */
	public function sync_services_to_cpt(): array {
		$result = [ 'created' => 0, 'updated' => 0, 'categories' => 0, 'errors' => [] ];

		// ── 1. Fetch all catalog objects (categories + items + images) ─────────
		$response = $this->client->getCatalogApi()->listCatalog( null, 'CATEGORY,ITEM,IMAGE' );
		if ( ! $response->isSuccess() ) {
			$errors = $response->getErrors();
			$result['errors'][] = $errors ? $errors[0]->getDetail() : 'Square API error fetching catalog.';
			return $result;
		}

		$objects = $response->getResult()->getObjects() ?? [];

		// ── 2. Build image map: Square image ID → image URL ──────────────────
		$image_map = []; // square_image_id => url

		foreach ( $objects as $obj ) {
			if ( $obj->getType() !== 'IMAGE' ) continue;
			$img_data = $obj->getImageData();
			if ( $img_data && $img_data->getUrl() ) {
				$image_map[ $obj->getId() ] = $img_data->getUrl();
			}
		}

		// ── 3. Build category map: Square category ID → WP term ID ───────────
		$category_map = []; // square_category_id => wp_term_id

		foreach ( $objects as $obj ) {
			if ( $obj->getType() !== 'CATEGORY' ) continue;

			$cat_data = $obj->getCategoryData();
			if ( ! $cat_data ) continue;

			$name       = $cat_data->getName() ?? 'Uncategorised';
			$square_id  = $obj->getId();
			$slug       = 'sq-cat-' . sanitize_title( $name );

			// Check if term already exists (by Square ID stored in term meta).
			$existing = get_terms( [
				'taxonomy'   => 'shar-service-category',
				'hide_empty' => false,
				'meta_key'   => '_square_category_id',
				'meta_value' => $square_id,
			] );

			if ( ! empty( $existing ) && ! is_wp_error( $existing ) ) {
				$term_id = $existing[0]->term_id;
				wp_update_term( $term_id, 'shar-service-category', [ 'name' => $name ] );
			} else {
				$term = wp_insert_term( $name, 'shar-service-category', [ 'slug' => $slug ] );
				if ( is_wp_error( $term ) ) {
					// Term may already exist by name — fetch it.
					$found = get_term_by( 'name', $name, 'shar-service-category' );
					$term_id = $found ? $found->term_id : null;
				} else {
					$term_id = $term['term_id'];
					$result['categories']++;
				}
				if ( $term_id ) {
					update_term_meta( $term_id, '_square_category_id', $square_id );
				}
			}

			if ( $term_id ) {
				$category_map[ $square_id ] = $term_id;
			}
		}

		// ── 4. Sync each service item into a CPT post ────────────────────────
		foreach ( $objects as $obj ) {
			if ( $obj->getType() !== 'ITEM' ) continue;

			$item_data = $obj->getItemData();
			if ( ! $item_data ) continue;

			// Only sync Appointments services.
			$product_type = $item_data->getProductType();
			if ( $product_type && $product_type !== 'APPOINTMENTS_SERVICE' ) continue;

			$name        = $item_data->getName() ?? 'Unnamed Service';
			$description = $item_data->getDescription() ?? '';
			$square_item_id = $obj->getId();

			// Find category term IDs for this item.
			$term_ids      = [];
			$category_id   = method_exists( $item_data, 'getCategoryId' ) ? $item_data->getCategoryId() : null;
			// Also check categories array (newer Square API).
			$categories    = method_exists( $item_data, 'getCategories' ) ? ( $item_data->getCategories() ?? [] ) : [];
			if ( $category_id && isset( $category_map[ $category_id ] ) ) {
				$term_ids[] = $category_map[ $category_id ];
			}
			foreach ( $categories as $cat_ref ) {
				$cid = method_exists( $cat_ref, 'getId' ) ? $cat_ref->getId() : null;
				if ( $cid && isset( $category_map[ $cid ] ) ) {
					$term_ids[] = $category_map[ $cid ];
				}
			}
			$term_ids = array_unique( $term_ids );

			// Get the first variation for price/duration (most services have one).
			$variations   = $item_data->getVariations() ?? [];
			$variation_id = null;
			$price        = null;
			$duration     = null;

			foreach ( $variations as $var ) {
				$var_data = $var->getItemVariationData();
				if ( ! $var_data ) continue;
				$variation_id = $var->getId();
				$price_money  = $var_data->getPriceMoney();
				if ( $price_money ) $price = $price_money->getAmount() / 100;
				$ms = method_exists( $var_data, 'getServiceDuration' ) ? $var_data->getServiceDuration() : null;
				if ( $ms ) $duration = (int) ( $ms / 60000 );
				break;
			}

			// Resolve image URL from Square image IDs on this item.
			$image_ids  = method_exists( $item_data, 'getImageIds' ) ? ( $item_data->getImageIds() ?? [] ) : [];
			$image_url  = null;
			foreach ( $image_ids as $img_id ) {
				if ( isset( $image_map[ $img_id ] ) ) {
					$image_url = $image_map[ $img_id ];
					break;
				}
			}

			// Look for an existing CPT post with this Square item ID.
			$existing_posts = get_posts( [
				'post_type'   => 'shar-service',
				'post_status' => 'any',
				'meta_key'    => '_square_item_id',
				'meta_value'  => $square_item_id,
				'numberposts' => 1,
			] );

			$is_update = ! empty( $existing_posts );
			$post_id   = $is_update ? $existing_posts[0]->ID : null;

			// Sideload image into WP media library (skip if already done for this post).
			$attachment_id = $post_id ? (int) get_post_meta( $post_id, '_square_image_attachment_id', true ) : 0;
			$image_src     = '';

			if ( $image_url ) {
				$cached_url = $post_id ? get_post_meta( $post_id, '_square_image_url', true ) : '';

				// Only re-sideload if the Square image URL changed or no attachment yet.
				if ( ! $attachment_id || $cached_url !== $image_url ) {
					require_once ABSPATH . 'wp-admin/includes/media.php';
					require_once ABSPATH . 'wp-admin/includes/file.php';
					require_once ABSPATH . 'wp-admin/includes/image.php';

					// We need a post ID before sideloading — create/update the post first without content.
					if ( ! $post_id ) {
						$post_id = wp_insert_post( [
							'post_type'   => 'shar-service',
							'post_title'  => $name,
							'post_name'   => sanitize_title( $name ),
							'post_status' => 'publish',
						] );
					}

					if ( ! is_wp_error( $post_id ) ) {
						$new_attachment_id = media_sideload_image( $image_url, $post_id, $name, 'id' );
						if ( ! is_wp_error( $new_attachment_id ) ) {
							$attachment_id = $new_attachment_id;
							update_post_meta( $post_id, '_square_image_attachment_id', $attachment_id );
							update_post_meta( $post_id, '_square_image_url', $image_url );
						} else {
							$result['errors'][] = 'Image sideload failed for "' . $name . '": ' . $new_attachment_id->get_error_message();
						}
					}
				}

				if ( $attachment_id ) {
					$image_src = wp_get_attachment_image_url( $attachment_id, 'large' );
				}
			}

			// Build block content — description only; Book Now button is rendered by the theme.
			if ( $image_src && $attachment_id ) {
				$image_block = '<!-- wp:image {"id":' . $attachment_id . '} -->'
					. '<figure class="wp-block-image"><img src="' . esc_url( $image_src ) . '" alt="' . esc_attr( $name ) . '" class="wp-image-' . $attachment_id . '"/></figure>'
					. '<!-- /wp:image -->' . "\n";
			} else {
				$image_block = '<!-- wp:image --><figure class="wp-block-image"><img alt=""/></figure><!-- /wp:image -->' . "\n";
			}

			$block_content = $image_block
				. '<!-- wp:paragraph --><p>' . wp_kses_post( $description ) . '</p><!-- /wp:paragraph -->';

			if ( $is_update ) {
				wp_update_post( [
					'ID'           => $post_id,
					'post_title'   => $name,
					'post_content' => $block_content,
					'post_status'  => 'publish',
				] );
				$result['updated']++;
			} elseif ( $post_id && ! is_wp_error( $post_id ) ) {
				// Post was already created above for image sideloading — just update content.
				wp_update_post( [
					'ID'           => $post_id,
					'post_content' => $block_content,
				] );
				$result['created']++;
			} else {
				$post_id = wp_insert_post( [
					'post_type'    => 'shar-service',
					'post_title'   => $name,
					'post_name'    => sanitize_title( $name ),
					'post_content' => $block_content,
					'post_status'  => 'publish',
				] );
				$result['created']++;
			}

			if ( is_wp_error( $post_id ) ) {
				$result['errors'][] = 'Failed to save post for: ' . $name;
				continue;
			}

			// Save meta.
			update_post_meta( $post_id, '_square_item_id', $square_item_id );
			update_post_meta( $post_id, '_square_service_variation_id', $variation_id );
			update_post_meta( $post_id, '_square_service_variation_name', $name );
			update_post_meta( $post_id, '_booking_price', $price );
			if ( $duration ) update_post_meta( $post_id, '_booking_duration', $duration );

			// Assign category terms.
			if ( $term_ids ) {
				wp_set_object_terms( $post_id, $term_ids, 'shar-service-category' );
			}
		}

		return $result;
	}
}
