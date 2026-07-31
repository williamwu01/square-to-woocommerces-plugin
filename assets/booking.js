(function () {
	'use strict';

	const { restUrl } = window.sharBooking;

	// ── Basket state ──────────────────────────────────────────────────────────
	// Each item: { postId, variationId, name, price, duration }
	let basket = [];

	// ── Booking state (set when modal opens) ─────────────────────────────────
	let selectedSlot = null; // { start_at, team_member_ids[] }

	// ── Basket bar ────────────────────────────────────────────────────────────
	function buildBasketBar() {
		const bar = document.createElement('div');
		bar.id = 'shar-basket-bar';
		bar.innerHTML = `
			<div id="shar-basket-summary">
				<span id="shar-basket-count"></span>
				<span id="shar-basket-total"></span>
			</div>
			<div id="shar-basket-chips"></div>
			<button id="shar-basket-book" class="shar-btn shar-btn-primary">Book appointment &rarr;</button>
		`;
		document.body.appendChild(bar);

		document.getElementById('shar-basket-book').addEventListener('click', () => openModal());
	}

	function updateBasketBar() {
		const bar   = document.getElementById('shar-basket-bar');
		const count = basket.length;

		bar.classList.toggle('is-visible', count > 0);

		document.getElementById('shar-basket-count').textContent =
			count + ' service' + (count !== 1 ? 's' : '') + ' selected';

		const total = basket.reduce((s, i) => s + (parseFloat(i.price) || 0), 0);
		document.getElementById('shar-basket-total').textContent =
			total > 0 ? '· $' + total.toFixed(2) : '';

		const chips = document.getElementById('shar-basket-chips');
		chips.innerHTML = '';
		basket.forEach(item => {
			const chip = document.createElement('span');
			chip.className = 'shar-chip';

			const label = document.createTextNode(item.name + ' ');
			const removeBtn = document.createElement('button');
			removeBtn.setAttribute('aria-label', 'Remove ' + item.name);
			removeBtn.textContent = '×';
			removeBtn.addEventListener('click', () => removeFromBasket(item.postId));

			chip.appendChild(label);
			chip.appendChild(removeBtn);
			chips.appendChild(chip);
		});

		// Update all Book Now buttons to reflect selected state.
		document.querySelectorAll('[data-shar-book]').forEach(btn => {
			const inBasket = basket.some(i => i.postId === btn.dataset.servicePostId);
			btn.textContent = inBasket ? '✓ Added' : (btn.dataset.defaultLabel || 'Book Now');
			btn.classList.toggle('is-added', inBasket);
		});
	}

	function addToBasket(btn) {
		const postId      = btn.dataset.servicePostId;
		const variationId = btn.dataset.serviceVariationId;
		const name        = btn.dataset.serviceName;
		const price       = btn.dataset.servicePrice || '0';
		const duration    = parseInt(btn.dataset.serviceDuration || '60', 10);

		if ( !variationId ) {
			alert('This service is not yet set up for online booking.');
			return;
		}

		if (basket.some(i => i.postId === postId)) {
			removeFromBasket(postId);
			return;
		}

		basket.push({ postId, variationId, name, price, duration });
		updateBasketBar();
	}

	function removeFromBasket(postId) {
		basket = basket.filter(i => i.postId !== postId);
		updateBasketBar();
	}

	function esc(str) {
		return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
	}

	// ── Modal ─────────────────────────────────────────────────────────────────
	function buildModal() {
		const el = document.createElement('div');
		el.id        = 'shar-modal-overlay';
		el.innerHTML = `
			<div id="shar-modal" role="dialog" aria-modal="true" aria-label="Book appointment">
				<button id="shar-modal-close" aria-label="Close">&times;</button>

				<div class="shar-steps-nav">
					<span class="shar-step-dot active" data-step="1">1</span>
					<span class="shar-step-line"></span>
					<span class="shar-step-dot" data-step="2">2</span>
					<span class="shar-step-line"></span>
					<span class="shar-step-dot" data-step="3">3</span>
					<span class="shar-step-line"></span>
					<span class="shar-step-dot" data-step="4">4</span>
				</div>

				<!-- Step 1: Date & time -->
				<div class="shar-modal-step" id="shar-step-1">
					<h2 class="shar-modal-title">Pick a Date & Time</h2>
					<div id="shar-modal-services-list" class="shar-services-list"></div>
					<div id="shar-availability-error" class="shar-error-msg" hidden></div>

					<div id="shar-calendar">
						<div class="shar-cal-header">
							<button type="button" id="shar-cal-prev" class="shar-cal-nav shar-cal-prev-btn" aria-label="Previous month"></button>
							<span id="shar-cal-title"></span>
							<button type="button" id="shar-cal-next" class="shar-cal-nav shar-cal-next-btn" aria-label="Next month"></button>
						</div>
						<div class="shar-cal-days-header">
							<span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
						</div>
						<div id="shar-cal-grid" class="shar-cal-grid"></div>
						<div id="shar-cal-loading" class="shar-cal-loading" hidden>Checking availability…</div>
					</div>

					<div id="shar-slots-wrap" hidden>
						<p class="shar-slots-label">Available times</p>
						<p id="shar-slots-loading" class="shar-hint">Checking availability with Square…</p>
						<p id="shar-slots-none" class="shar-hint" hidden></p>
						<div id="shar-slots-grid"></div>
					</div>

					<div class="shar-modal-actions">
						<button type="button" id="shar-to-step2" class="shar-btn shar-btn-primary" disabled>Next &rarr;</button>
					</div>
				</div>

				<!-- Step 2: Details -->
				<div class="shar-modal-step" id="shar-step-2" hidden>
					<h2 class="shar-modal-title">Your Details</h2>
					<div class="shar-summary-pill">
						<span id="shar-summary-services"></span>
						<span class="shar-dot">&bull;</span>
						<span id="shar-summary-datetime"></span>
					</div>

					<form id="shar-booking-form" novalidate>
						<div class="shar-form-row">
							<div class="shar-field">
								<label class="shar-label" for="shar-first-name">First name *</label>
								<input class="shar-input" type="text" id="shar-first-name" autocomplete="given-name" required>
							</div>
							<div class="shar-field">
								<label class="shar-label" for="shar-last-name">Last name *</label>
								<input class="shar-input" type="text" id="shar-last-name" autocomplete="family-name" required>
							</div>
						</div>
						<div class="shar-field">
							<label class="shar-label" for="shar-email">Email *</label>
							<input class="shar-input" type="email" id="shar-email" autocomplete="email" required>
						</div>
						<div class="shar-field">
							<label class="shar-label" for="shar-phone">Phone (optional)</label>
							<input class="shar-input" type="tel" id="shar-phone" autocomplete="tel">
						</div>
						<div class="shar-modal-actions">
							<button type="button" id="shar-back-to-step1" class="shar-btn shar-btn-ghost">&larr; Back</button>
							<button type="button" id="shar-to-step3" class="shar-btn shar-btn-primary">Continue to Payment &rarr;</button>
						</div>
					</form>
				</div>

				<!-- Step 3: Payment -->
				<div class="shar-modal-step" id="shar-step-3" hidden>
					<h2 class="shar-modal-title">Payment</h2>
					<div class="shar-summary-pill" id="shar-pay-summary"></div>
					<div id="shar-pay-error" class="shar-error-msg" hidden></div>
					<div id="shar-card-container"></div>
					<div class="shar-modal-actions" style="margin-top:1rem">
						<button type="button" id="shar-back-to-step2" class="shar-btn shar-btn-ghost">&larr; Back</button>
						<button type="button" id="shar-pay-btn" class="shar-btn shar-btn-primary">Pay &amp; Confirm Booking</button>
					</div>
				</div>

				<!-- Step 4: Processing / Success -->
				<div class="shar-modal-step" id="shar-step-4" hidden>
					<div class="shar-processing" id="shar-processing-state">
						<div class="shar-spinner"></div>
						<p>Processing payment…</p>
					</div>
					<div class="shar-success" id="shar-success-state" hidden>
						<div class="shar-success-icon">&#10003;</div>
						<h2>Booking confirmed!</h2>
						<p id="shar-success-detail"></p>
						<button type="button" id="shar-done-btn" class="shar-btn shar-btn-primary" style="margin-top:1rem">Done</button>
					</div>
				</div>
			</div>
		`;
		document.body.appendChild(el);
	}

	function showStep(n) {
		document.querySelectorAll('.shar-modal-step').forEach(el => el.hidden = true);
		document.getElementById('shar-step-' + n).hidden = false;
		document.querySelectorAll('.shar-step-dot').forEach(dot => {
			dot.classList.toggle('active', parseInt(dot.dataset.step) <= n);
		});
	}

	function openModal() {
		if (!basket.length) return;

		selectedSlot = null;

		// Destroy previous Square card instance so no stale form remains.
		if (squareCard) {
			squareCard.destroy().catch(() => {});
			squareCard = null;
		}
		document.getElementById('shar-card-container').innerHTML = '';

		// Show selected services in modal.
		const list = document.getElementById('shar-modal-services-list');
		list.innerHTML = basket.map(i =>
			'<span class="shar-modal-chip">' + esc(i.name) + (i.price > 0 ? ' — $' + parseFloat(i.price).toFixed(2) : '') + '</span>'
		).join('');

		// Reset step 1 — slots.
		document.getElementById('shar-slots-wrap').hidden       = true;
		document.getElementById('shar-slots-grid').innerHTML    = '';
		document.getElementById('shar-slots-none').hidden       = true;
		document.getElementById('shar-to-step2').disabled       = true;
		document.getElementById('shar-availability-error').hidden = true;

		// Reset step 2 — form.
		document.getElementById('shar-booking-form').reset();

		// Reset step 3 — payment.
		document.getElementById('shar-pay-error').hidden        = true;
		document.getElementById('shar-pay-summary').innerHTML   = '';
		const payBtn = document.getElementById('shar-pay-btn');
		payBtn.disabled    = false;
		payBtn.textContent = 'Pay & Confirm Booking';

		// Reset step 4 — processing/success back to spinner state.
		document.getElementById('shar-processing-state').hidden = false;
		document.getElementById('shar-success-state').hidden    = true;

		showStep(1);
		document.getElementById('shar-modal-overlay').classList.add('is-open');
		document.body.style.overflow = 'hidden';
		openCalendar();
	}

	function closeModal() {
		document.getElementById('shar-modal-overlay').classList.remove('is-open');
		document.body.style.overflow = '';
	}

	// ── Calendar ─────────────────────────────────────────────────────────────
	let calYear, calMonth;           // currently displayed month
	let availableDates    = new Set(); // dates with slots for current month (Y-m-d strings)
	let monthCacheKey     = '';        // prevents duplicate fetches
	let selectedDate      = null;      // currently selected Y-m-d

	const MONTHS = ['January','February','March','April','May','June',
	                'July','August','September','October','November','December'];

	function calToday() {
		const d = new Date();
		return { y: d.getFullYear(), m: d.getMonth() };
	}

	async function fetchMonthAvailability(year, month) {
		const key = year + '-' + month;
		if (key === monthCacheKey) return; // already loaded
		monthCacheKey = key;

		const loadingEl = document.getElementById('shar-cal-loading');
		loadingEl.hidden = false;
		availableDates = new Set();

		const ids = basket.map(i => i.variationId).join(',');
		const url = restUrl + 'month-availability?service_variation_ids=' + encodeURIComponent(ids)
		          + '&year=' + year + '&month=' + (month + 1);

		try {
			const res  = await fetch(url, { credentials: 'omit' });
			const data = await res.json();
			(data.available_dates || []).forEach(d => availableDates.add(d));
		} catch(e) {
			// On error leave availableDates empty — all dates greyed out
		}

		loadingEl.hidden = true;
		renderCalendarGrid();
	}

	function renderCalendarGrid() {
		const grid     = document.getElementById('shar-cal-grid');
		const titleEl  = document.getElementById('shar-cal-title');
		const prevBtn  = document.getElementById('shar-cal-prev');
		const today    = calToday();

		titleEl.textContent = MONTHS[calMonth] + ' ' + calYear;
		prevBtn.disabled = (calYear === today.y && calMonth === today.m);

		grid.innerHTML = '';

		const firstDay  = new Date(calYear, calMonth, 1).getDay(); // 0=Sun
		const daysInMonth = new Date(calYear, calMonth + 1, 0).getDate();
		const todayStr  = new Date().toISOString().split('T')[0];

		// Empty cells before first day
		for (let i = 0; i < firstDay; i++) {
			const empty = document.createElement('span');
			empty.className = 'shar-cal-cell shar-cal-empty';
			grid.appendChild(empty);
		}

		for (let d = 1; d <= daysInMonth; d++) {
			const dateStr = calYear + '-'
			              + String(calMonth + 1).padStart(2, '0') + '-'
			              + String(d).padStart(2, '0');
			const isPast      = dateStr < todayStr;
			const isAvailable = availableDates.has(dateStr);
			const isSelected  = dateStr === selectedDate;

			const cell = document.createElement('button');
			cell.type      = 'button';
			cell.className = 'shar-cal-cell'
			               + (isPast || !isAvailable ? ' shar-cal-disabled' : ' shar-cal-available')
			               + (isSelected ? ' shar-cal-selected' : '');
			cell.textContent = d;
			cell.disabled    = isPast || !isAvailable;

			if (!isPast && isAvailable) {
				cell.addEventListener('click', () => onDateSelect(dateStr));
			}

			grid.appendChild(cell);
		}
	}

	function onDateSelect(dateStr) {
		selectedDate = dateStr;
		renderCalendarGrid(); // re-render to show selected state

		const slotsWrap  = document.getElementById('shar-slots-wrap');
		const slotsGrid  = document.getElementById('shar-slots-grid');
		const loadingMsg = document.getElementById('shar-slots-loading');
		const noSlotsMsg = document.getElementById('shar-slots-none');
		const nextBtn    = document.getElementById('shar-to-step2');
		const errorBox   = document.getElementById('shar-availability-error');

		selectedSlot        = null;
		nextBtn.disabled    = true;
		slotsWrap.hidden    = false;
		slotsGrid.innerHTML = '';
		loadingMsg.hidden   = false;
		noSlotsMsg.hidden   = true;
		errorBox.hidden     = true;

		const ids = basket.map(i => i.variationId).join(',');
		const url = restUrl + 'availability?service_variation_ids=' + encodeURIComponent(ids) + '&date=' + encodeURIComponent(dateStr);

		fetch(url, { credentials: 'omit' })
			.then(res => res.json())
			.then(data => {
				loadingMsg.hidden = true;
				if (data.error) {
					errorBox.textContent = data.error;
					errorBox.hidden = false;
					return;
				}
				const slots = data.slots || [];
				if (!slots.length) {
					noSlotsMsg.textContent = 'No availability on this date — try another day.';
					noSlotsMsg.hidden = false;
					return;
				}
				slots.forEach(slot => {
					const btn = document.createElement('button');
					btn.type        = 'button';
					btn.className   = 'shar-slot-btn';
					btn.textContent = formatTime(slot.start_at);
					btn.addEventListener('click', () => {
						document.querySelectorAll('.shar-slot-btn').forEach(b => b.classList.remove('selected'));
						btn.classList.add('selected');
						selectedSlot     = slot;
						nextBtn.disabled = false;
					});
					slotsGrid.appendChild(btn);
				});
			})
			.catch(() => {
				loadingMsg.hidden    = true;
				errorBox.textContent = 'Network error checking availability. Please try again.';
				errorBox.hidden      = false;
			});
	}

	function initDateStep() {
		const { y, m } = calToday();
		calYear  = y;
		calMonth = m;

		document.getElementById('shar-cal-prev').addEventListener('click', () => {
			if (calMonth === 0) { calMonth = 11; calYear--; } else { calMonth--; }
			monthCacheKey = ''; // force re-fetch
			selectedDate  = null;
			document.getElementById('shar-slots-wrap').hidden = true;
			document.getElementById('shar-to-step2').disabled = true;
			renderCalendarGrid();
			fetchMonthAvailability(calYear, calMonth);
		});

		document.getElementById('shar-cal-next').addEventListener('click', () => {
			if (calMonth === 11) { calMonth = 0; calYear++; } else { calMonth++; }
			monthCacheKey = '';
			selectedDate  = null;
			document.getElementById('shar-slots-wrap').hidden = true;
			document.getElementById('shar-to-step2').disabled = true;
			renderCalendarGrid();
			fetchMonthAvailability(calYear, calMonth);
		});

		document.getElementById('shar-to-step2').addEventListener('click', () => {
			if (!selectedSlot) return;
			const dt = new Date(selectedSlot.start_at);
			document.getElementById('shar-summary-services').textContent =
				basket.map(i => i.name).join(', ');
			document.getElementById('shar-summary-datetime').textContent =
				dt.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' }) +
				' at ' + dt.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
			showStep(2);
		});

		document.getElementById('shar-back-to-step1').addEventListener('click', () => showStep(1));
	}

	function openCalendar() {
		// Reset calendar state each time modal opens
		const { y, m } = calToday();
		calYear      = y;
		calMonth     = m;
		monthCacheKey = '';
		selectedDate  = null;
		availableDates = new Set();
		document.getElementById('shar-slots-wrap').hidden = true;
		document.getElementById('shar-to-step2').disabled = true;
		renderCalendarGrid();
		fetchMonthAvailability(calYear, calMonth);
	}

	function formatTime(iso) {
		return new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
	}

	// ── Payment step ──────────────────────────────────────────────────────────
	let squareCard = null;

	async function initPaymentStep() {
		const { applicationId, locationId } = window.sharBooking;

		if ( !applicationId ) {
			document.getElementById('shar-pay-error').textContent = 'Square Application ID not set. Go to Settings → Shar Booking.';
			document.getElementById('shar-pay-error').hidden = false;
			return;
		}

		try {
			const payments = Square.payments( applicationId, locationId );
			squareCard     = await payments.card({
				style: {
					input: { fontSize: '16px', fontFamily: 'inherit' },
					'.input-container': { borderRadius: '8px', borderColor: '#e0e0e0' },
					'.input-container.is-focus': { borderColor: '#1a1a1a' },
				},
			});
			await squareCard.attach( '#shar-card-container' );
		} catch (e) {
			document.getElementById('shar-pay-error').textContent = 'Could not load payment form: ' + e.message;
			document.getElementById('shar-pay-error').hidden = false;
		}
	}

	function initDetailsStep() {
		document.getElementById('shar-to-step3').addEventListener('click', async () => {
			const first_name = document.getElementById('shar-first-name').value.trim();
			const last_name  = document.getElementById('shar-last-name').value.trim();
			const email      = document.getElementById('shar-email').value.trim();

			if (!first_name || !last_name || !email) {
				alert('Please fill in your first name, last name, and email.');
				return;
			}

			// Build payment summary.
			const total          = basket.reduce((s, i) => s + (parseFloat(i.price) || 0), 0);
			const depositPercent = window.sharBooking.depositPercent || 100;
			const dueToday       = depositPercent < 100 ? total * depositPercent / 100 : total;
			const dt             = new Date(selectedSlot.start_at);

			let priceHtml = '';
			if (total > 0 && depositPercent < 100) {
				priceHtml = '<span class="shar-dot">&bull;</span><strong>$' + dueToday.toFixed(2) + ' due today</strong>'
					+ ' (' + depositPercent + '% deposit, total $' + total.toFixed(2) + ')';
			} else if (total > 0) {
				priceHtml = '<span class="shar-dot">&bull;</span><strong>$' + total.toFixed(2) + '</strong>';
			}

			document.getElementById('shar-pay-summary').innerHTML =
				'<strong>' + basket.map(i => esc(i.name)).join(' + ') + '</strong>' +
				'<span class="shar-dot">&bull;</span>' +
				dt.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' }) + ' at ' +
				dt.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) +
				priceHtml;

			const payBtn = document.getElementById('shar-pay-btn');
			payBtn.textContent = total > 0
				? 'Pay $' + dueToday.toFixed(2) + ' & Confirm Booking'
				: 'Pay & Confirm Booking';

			showStep(3);

			// Initialise Square card form once.
			if (!squareCard) await initPaymentStep();
		});

		document.getElementById('shar-back-to-step2').addEventListener('click', () => showStep(2));

		document.getElementById('shar-pay-btn').addEventListener('click', async () => {
			const payBtn  = document.getElementById('shar-pay-btn');
			const errBox  = document.getElementById('shar-pay-error');
			const total          = basket.reduce((s, i) => s + (parseFloat(i.price) || 0), 0);
			const depositPercent = window.sharBooking.depositPercent || 100;
			const dueToday       = depositPercent < 100 ? total * depositPercent / 100 : total;
			const payLabel       = total > 0 ? 'Pay $' + dueToday.toFixed(2) + ' & Confirm Booking' : 'Pay & Confirm Booking';
			errBox.hidden = true;
			payBtn.disabled = true;
			payBtn.textContent = 'Processing…';

			let tokenResult;
			try {
				tokenResult = await squareCard.tokenize();
			} catch (e) {
				errBox.textContent = 'Card error: ' + e.message;
				errBox.hidden = false;
				payBtn.disabled = false;
				payBtn.textContent = payLabel;
				return;
			}

			if (tokenResult.status !== 'OK') {
				const msgs = (tokenResult.errors || []).map(e => e.message).join(', ');
				errBox.textContent = msgs || 'Card validation failed. Please check your details.';
				errBox.hidden = false;
				payBtn.disabled = false;
				payBtn.textContent = payLabel;
				return;
			}

			showStep(4);

			const first_name = document.getElementById('shar-first-name').value.trim();
			const last_name  = document.getElementById('shar-last-name').value.trim();
			const email      = document.getElementById('shar-email').value.trim();
			const phone      = document.getElementById('shar-phone').value.trim();

			const services = basket.map((item, idx) => ({
				post_id:        item.postId,
				variation_id:   item.variationId,
				name:           item.name,
				price:          item.price,
				duration:       item.duration,
				team_member_id: (selectedSlot.team_member_ids || [])[idx] || (selectedSlot.team_member_ids || [])[0] || '',
			}));

			try {
				const res  = await fetch(restUrl + 'charge-and-book', {
					method: 'POST',
					// Same reasoning as the availability request: no X-WP-Nonce header,
					// so a stale nonce can never turn a real payment attempt into a 403.
					headers: { 'Content-Type': 'application/json' },
					credentials: 'omit',
					body: JSON.stringify({
						source_id: tokenResult.token,
						services,
						start_at:   selectedSlot.start_at,
						first_name, last_name, email, phone,
					}),
				});

				let data;
				const rawText = await res.text();
				try {
					data = JSON.parse(rawText);
				} catch(parseErr) {
					// PHP returned non-JSON — show raw output for debugging.
					document.getElementById('shar-processing-state').hidden = true;
					showStep(3);
					errBox.textContent = 'Server error (non-JSON response): ' + rawText.substring(0, 300);
					errBox.hidden = false;
					payBtn.disabled = false;
					payBtn.textContent = payLabel;
					return;
				}

				if (!res.ok || data.error) {
					document.getElementById('shar-processing-state').hidden = true;
					showStep(3);
					errBox.textContent = data.error || 'Payment failed. Please try again.';
					errBox.hidden = false;
					payBtn.disabled = false;
					payBtn.textContent = payLabel;
					return;
				}

				// Success — payment captured.
				const dt          = new Date(selectedSlot.start_at);
				const dateStr     = dt.toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric' });
				const timeStr     = dt.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
				const serviceNames = basket.map(i => i.name).join(' + ');

				let detail = 'Your payment for ' + serviceNames + ' on ' + dateStr + ' at ' + timeStr + ' has been received.';

				if ( data.booking_created ) {
					detail += ' Your appointment is confirmed and has been added to our calendar.';
				} else {
					detail += ' We\'ve received your payment and will confirm your appointment shortly via email.';
				}

				document.getElementById('shar-success-detail').textContent = detail;
				document.getElementById('shar-processing-state').hidden = true;
				document.getElementById('shar-success-state').hidden    = false;

				basket = [];
				updateBasketBar();
			} catch {
				showStep(3);
				errBox.textContent = 'Network error. Please try again.';
				errBox.hidden = false;
				payBtn.disabled = false;
				payBtn.textContent = payLabel;
			}
		});

		document.getElementById('shar-done-btn').addEventListener('click', () => {
			closeModal();
			document.getElementById('shar-processing-state').hidden = false;
			document.getElementById('shar-success-state').hidden    = true;
		});
	}

	// ── Wire Book Now buttons ─────────────────────────────────────────────────
	function bindBookButtons() {
		document.querySelectorAll('[data-shar-book]').forEach(btn => {
			btn.dataset.defaultLabel = btn.textContent.trim();
			btn.addEventListener('click', (e) => {
				e.preventDefault();
				addToBasket(btn);
			});
		});
	}

	// ── Boot ──────────────────────────────────────────────────────────────────
	document.addEventListener('DOMContentLoaded', () => {
		buildBasketBar();
		buildModal();
		initDateStep();
		initDetailsStep();
		bindBookButtons();

		document.getElementById('shar-modal-overlay').addEventListener('click', e => {
			if (e.target.id === 'shar-modal-overlay') closeModal();
		});
		document.getElementById('shar-modal-close').addEventListener('click', closeModal);
		document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal(); });
	});
})();
