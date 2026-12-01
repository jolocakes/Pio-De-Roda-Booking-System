<?php
require_once __DIR__ . '/auth_check.php';
pdrRequirePageCapability('view');
$canManageBlackouts = pdrCan('manage_blackouts');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Calendar & Availability - Pio De Roda</title>
    <link rel="icon" href="../favicon.png" type="image/png">
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,wght@0,9..144,600;0,9..144,700;1,9..144,600&family=Work+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo pdrAsset('calendar.css'); ?>" />
        <link rel="stylesheet" href="<?php echo pdrAsset('admin-base.css'); ?>">
    <link rel="stylesheet" href="<?php echo pdrAsset('admin-alert.css'); ?>" />
    <link rel="stylesheet" href="<?php echo pdrAsset('responsive.css'); ?>" />

    
</head>
<body>

    <!-- Sidebar Navigation -->
    <!-- Shared sidebar: admin/_sidebar.php (T-60) -->
    <?php $activeNav = 'calendar'; require __DIR__ . '/_sidebar.php'; ?>

    <div class="main-wrapper">
        <header class="top-navbar">
            <div class="header-title-section">
                <h1>Calendar &amp; Availability Schedule</h1>
            </div>
            <div class="user-profile">
                <div class="user-avatar"><i class="fa-solid fa-user"></i></div>
                <div class="user-info">
                    <p><?php echo pdrAdminDisplayName(); ?></p>
                    <span><?php echo pdrAdminDisplayRole(); ?></span>
                </div>
            </div>
        </header>

        <div class="content-body">
            <div class="calendar-layout">
                
                

                <!-- Main Calendar Section -->
<div class="card">
    <div class="calendar-header">
        <!-- Dynamic Month & Year Header -->
        <h2 id="monthYearHeader">September 2026</h2>
        <div>
            <!-- Button controls -->
            <button class="calendar-nav-btn" onclick="changeMonth(-1)"><i class="fa-solid fa-chevron-left"></i> Prev</button>
            <button class="calendar-nav-btn" onclick="changeMonth(1)">Next <i class="fa-solid fa-chevron-right"></i></button>
        </div>
    </div>

    <!-- Calendar Grid -->
    <div class="calendar-legend" aria-label="Reservation status legend">
        <span class="legend-item"><span class="legend-dot confirmed"></span> Confirmed</span>
        <span class="legend-item"><span class="legend-dot pending"></span> Pending</span>
        <span class="legend-item"><span class="legend-dot cancelled"></span> Cancelled</span>
        <span class="legend-item"><span class="legend-dot completed"></span> Completed</span>
    </div>

    <div class="calendar-grid" id="calendarDaysGrid">
        <!-- I-ge-generate ito ng JavaScript -->
    </div>
</div>

                    

                <!-- Right Side Information Panel -->
                <div class="calendar-side-panels">
                    <!-- Venue Availability Tracker -->
                    <!-- Filled by updateSidePanels() from the SAME availability
                         rules the customer calendars use. Placeholder only. -->
                    <div class="card" id="venueAvailabilityCard" style="margin-bottom: 20px;">
                        <div class="panel-section-title">
                            <span>Availability</span>
                            <span id="availDateLabel" style="font-size: 11px; color: var(--text-muted);">—</span>
                        </div>
                        <div id="availabilityPanel">
                            <p style="font-size: 12px; color: #718096; padding: 10px 0;">Loading availability…</p>
                        </div>
                    </div>

                    <!-- Events & Pending List -->
                    <!-- Filled by updateSidePanels() with this date's real bookings. -->
                    <div class="card" id="scheduleDetailsCard">
                        <div class="panel-section-title">
                            <span>Schedule Details</span>
                        </div>
                        <div id="scheduleDetailsPanel">
                            <p style="font-size: 12px; color: #718096; padding: 10px 0;">Loading bookings…</p>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
    <script>
let eventsData = [];

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, function (ch) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[ch];
    });
}

function getBadgeInfo(status) {
    const s = (status || '').toLowerCase();
    if (s === 'confirmed') return { cls: 'chip-confirmed', label: 'Confirmed Event' };
    if (s === 'pending') return { cls: 'chip-pending', label: 'Pending Reservation' };
    if (s === 'cancelled') return { cls: 'chip-cancelled', label: 'Cancelled' };
    if (s === 'completed') return { cls: 'chip-completed', label: 'Completed' };
    return { cls: 'chip-pending', label: status || 'Pending' };
}



let currentDate = new Date();
// T-24: use the browser's LOCAL date. toISOString() converts to UTC, which
// can select "yesterday" or "tomorrow" near midnight in Asia/Manila.
function todayLocalDateStr() {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
let selectedDateStr = todayLocalDateStr();
const PDR_CSRF_TOKEN = <?php echo json_encode(pdrCsrfToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

let fetchSequence = 0;

/* ------------------------------------------------------------------
   AVAILABILITY — the SAME endpoint the customer landing page and the
   booking section use (api/availability.php -> api/capacity.php).
   Reading one shared source is what keeps the admin calendar in sync:
   per-service daily caps, per-service duration/concurrency, and staff
   blackouts. A venue booking no longer closes the date for the booths.
   ------------------------------------------------------------------ */
let avail = { dates: [], times: {}, meta: {}, services: {}, timeSlots: [], rules: null };

function isAvailTaken(dateStr) {
    return avail.dates.indexOf(dateStr) !== -1;
}

// Reason a date is closed, or how full it is, in plain words.
function availHint(dateStr) {
    const m = avail.meta[dateStr];
    if (!m) return '';
    if (m.blackout) return 'Closed by staff' + (m.blackoutReason ? ' — ' + m.blackoutReason : '');
    if (m.taken) return 'All services full — date closed';
    if (m.hasVenue) return 'Venue booked — other services still available';
    if (m.count > 0) return `${m.count} booking${m.count === 1 ? '' : 's'} on this date`;
    return '';
}

async function fetchAvailability() {
    const y = currentDate.getFullYear();
    const m = currentDate.getMonth() + 1;
    try {
        const res = await fetch(`../api/availability.php?year=${y}&month=${m}`, { cache: 'no-store' });
        if (!res.ok) throw new Error('availability request failed');
        const data = await res.json();
        avail = {
            dates: data.dates || [],
            times: data.times || {},
            meta: data.meta || {},
            services: data.services || {},
            timeSlots: data.timeSlots || [],
            rules: data.rules || null
        };
    } catch (e) {
        // keep the last known picture rather than blanking the calendar
    }
    renderCalendar();
}

async function fetchAdminReservations() {
    const currentSeq = ++fetchSequence;
    try {
        const res = await fetch('../api/admin/reservations.php', { cache: 'no-store' });
        if (!res.ok) throw new Error('Network response was not ok');
        const rows = await res.json();
        
        if (currentSeq !== fetchSequence) return;

        eventsData = (rows || []).map(r => ({
            id: r.id,
            date: r.eventDate,
            title: r.service || 'Reservation',
            time: r.eventTime || 'All Day',
            venue: r.service || 'Events Place',
            status: (r.status || 'Pending').toLowerCase(),
            rawStatus: r.status || 'Pending',
            customer: r.customerName,
            contactNumber: r.contactNumber || 'Not provided',
            email: r.email || 'Not provided',
            address: r.address || '',
            eventType: r.eventType || 'Not provided',
            guests: r.guests || 0,
            selectedPackage: r.selectedPackage || 'Not provided',
            additionalServices: r.additionalServices || []
        }));
        renderCalendar();
    } catch (e) {
        if (eventsData.length === 0) {
            renderCalendar();
        }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    fetchAdminReservations();
    fetchAvailability();
});

window.addEventListener('pageshow', (event) => {
    fetchAdminReservations();
    fetchAvailability();
});

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        fetchAdminReservations();
        fetchAvailability();
    }
});


function renderCalendar() {
    const year = currentDate.getFullYear();
    const month = currentDate.getMonth();

    const monthNames = ["January", "February", "March", "April", "May", "June", 
                        "July", "August", "September", "October", "November", "December"];
    document.getElementById('monthYearHeader').innerText = `${monthNames[month]} ${year}`;

    const grid = document.getElementById('calendarDaysGrid');
    grid.innerHTML = '';

    // Day Headers
    ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].forEach(day => {
        const dh = document.createElement('div');
        dh.className = 'day-name';
        dh.innerText = day;
        grid.appendChild(dh);
    });

    const firstDayIndex = new Date(year, month, 1).getDay();
    const lastDay = new Date(year, month + 1, 0).getDate();
    const prevLastDay = new Date(year, month, 0).getDate();

    // Previous Month Days
    for (let x = firstDayIndex; x > 0; x--) {
        const cell = document.createElement('div');
        cell.className = 'day-cell other-month';
        cell.innerHTML = `<div class="day-number">${prevLastDay - x + 1}</div>`;
        grid.appendChild(cell);
    }

    // Current Month Days
    for (let i = 1; i <= lastDay; i++) {
        const cell = document.createElement('div');
        cell.className = 'day-cell';
        
        const formattedMonth = String(month + 1).padStart(2, '0');
        const formattedDay = String(i).padStart(2, '0');
        const dateString = `${year}-${formattedMonth}-${formattedDay}`;

        let eventsHTML = `<div class="day-number">${i}</div>`;
        // Show every status here. Availability still uses the separate
        // capacity endpoint, which only counts Confirmed bookings — Pending
        // requests do not hold a slot.
        const dayEvents = eventsData.filter(e => e.date === dateString);

        // Same rules as the customer calendars: a date is CLOSED only when
        // every service is full (or staff blocked it). A venue booking alone
        // leaves the date open to the booths.
        const taken = isAvailTaken(dateString);
        const hint = availHint(dateString);

        // Dagdag styling kapag napili ang araw.
        // NOTE: the selected-day background must NEVER touch a closed date —
        // an inline style would beat the .day-taken gray and make a closed
        // day look open. The border still marks it as selected.
        if (dateString === selectedDateStr) {
            cell.style.border = '2px solid #500a18';
            if (!taken) cell.style.backgroundColor = '#fff5f7';
        }

        if (taken) {
            cell.classList.add('day-taken');
            cell.title = hint || 'Fully booked';
        } else if (hint) {
            cell.title = hint;
        }

        dayEvents.forEach(evt => {
            const badge = getBadgeInfo(evt.rawStatus);
            const customer = evt.customer || 'Unknown customer';
            const service = evt.title || 'Reservation';
            const chipTitle = `${customer} — ${service} (${evt.time || 'All Day'}) · ${evt.rawStatus || 'Pending'}`;
            eventsHTML += `<span class="event-chip ${badge.cls}" title="${escapeHtml(chipTitle)}">` +
                `<span class="chip-customer">${escapeHtml(customer)}</span> — ${escapeHtml(service)}` +
                `</span>`;
        });

        if (taken) {
            eventsHTML += `<span class="closed-tag">Date closed</span>`;
        } else if (hint) {
            eventsHTML += `<span class="slots-tag">${hint}</span>`;
        }

        cell.innerHTML = eventsHTML;
        
        // CLICK EVENT: Para mag-update ang venue availability & schedule details sa gilid!
        cell.onclick = () => selectDate(dateString);
        grid.appendChild(cell);
    }

    // Next Month Days
    const totalCells = firstDayIndex + lastDay;
    const nextDays = (7 - (totalCells % 7)) % 7;
    for (let j = 1; j <= nextDays; j++) {
        const cell = document.createElement('div');
        cell.className = 'day-cell other-month';
        cell.innerHTML = `<div class="day-number">${j}</div>`;
        grid.appendChild(cell);
    }

    // I-update din ang Side Panels para sa napiling araw
    updateSidePanels(selectedDateStr);
}

function selectDate(dateStr) {
    selectedDateStr = dateStr;
    renderCalendar();
}

function changeMonth(direction) {
    currentDate.setMonth(currentDate.getMonth() + direction);
    // Kusa ring pipiliin ang unang araw ng bagong buwan
    const year = currentDate.getFullYear();
    const month = String(currentDate.getMonth() + 1).padStart(2, '0');
    selectedDateStr = `${year}-${month}-01`;
    renderCalendar(); // draw immediately with what we know...
    fetchAvailability(); // ...then refresh with the new month's real rules
}

// Function para mag-update ang Venue Availability at Schedule Details sa Side Panels
function updateSidePanels(dateStr) {
    const d = new Date(dateStr + 'T00:00:00');
    const options = { month: 'short', day: 'numeric', year: 'numeric' };
    const formattedDate = window.PDRFormat
        ? PDRFormat.format(dateStr)
        : d.toLocaleDateString('en-US', options);

    // 1. Header date on the availability card
    const availDateLabel = document.getElementById('availDateLabel');
    if (availDateLabel) availDateLabel.innerText = formattedDate;

    // 2. Show every booking on the selected day. The availability panel
    //    below still counts only Confirmed bookings via api/availability.php.
    const dayEvents = eventsData.filter(e => e.date === dateStr);

    // Update Schedule Details Container (by id — no fragile card indexing)
    const scheduleCard = document.getElementById('scheduleDetailsCard');
    if (scheduleCard) {
        let detailsHTML = `<div class="panel-section-title"><span>Schedule Details (${formattedDate})</span></div>`;

        if (dayEvents.length === 0) {
            detailsHTML += `<p style="font-size: 12px; color: #718096; padding: 10px 0;">No bookings or events for this date.</p>`;
        } else {
            dayEvents.forEach(evt => {
                const badge = getBadgeInfo(evt.rawStatus);
                const customer = evt.customer || 'Unknown customer';
                const service = evt.title || 'Reservation';
                const guests = Number(evt.guests) || 0;

                detailsHTML += `
                    <div class="event-detail-item">
                        <div class="event-title">${escapeHtml(customer)}</div>
                        <div class="event-meta"><i class="fa-solid fa-concierge-bell"></i> ${escapeHtml(service)}${evt.eventType ? ' · ' + escapeHtml(evt.eventType) : ''}</div>
                        <div class="event-meta"><i class="fa-solid fa-calendar"></i> ${formattedDate}</div>
                        <div class="event-meta"><i class="fa-solid fa-clock"></i> ${escapeHtml(evt.time || 'All Day')}</div>
                        <div class="event-meta"><i class="fa-solid fa-users"></i> ${guests} guests</div>
                        <div class="event-meta"><i class="fa-solid fa-phone"></i> ${escapeHtml(evt.contactNumber || 'Not provided')}</div>
                        <div class="event-meta"><i class="fa-solid fa-envelope"></i> ${escapeHtml(evt.email || 'Not provided')}</div>
                        <div class="event-meta"><i class="fa-solid fa-box"></i> ${escapeHtml(evt.selectedPackage || 'Not provided')}</div>
                        ${evt.address ? `<div class="event-meta"><i class="fa-solid fa-house"></i> ${escapeHtml(evt.address)}</div>` : ""}
                        <span class="event-chip ${badge.cls}" style="display:inline-block; margin-top:5px;">${escapeHtml(badge.label)}</span>
                    </div>
                `;
            });
        }
        scheduleCard.innerHTML = detailsHTML;
    }

    // 3. Availability panel — per-service rules, read from the same payload
    //    the customer side uses. A date closes once 2 bookings are Confirmed
    //    (Pending requests are not counted).
    const availCard = document.getElementById('venueAvailabilityCard');
    if (availCard) {
        const meta = avail.meta[dateStr] || { count: 0, hasVenue: false, taken: false };
        const serviceList = Object.values(avail.services || {});

        let html = `
            <div class="panel-section-title">
                <span>Availability</span>
                <span style="font-size: 11px; color: var(--text-muted);">${formattedDate}</span>
            </div>`;

        // Date status
        if (meta.blackout) {
            html += `
            <div class="availability-card">
                <div class="venue-name">Date status</div>
                <div class="venue-status text-booked">Closed by staff${meta.blackoutReason ? ' — ' + escapeHtml(meta.blackoutReason) : ''}</div>
                <div class="time-slot">No service can be booked on this date</div>
            </div>`;
        } else if (meta.taken) {
            html += `
            <div class="availability-card">
                <div class="venue-name">Date status</div>
                <div class="venue-status text-booked">Closed — all services full</div>
                <div class="time-slot">${meta.count} active booking${meta.count === 1 ? '' : 's'} on this date</div>
            </div>`;
        } else {
            html += `
            <div class="availability-card">
                <div class="venue-name">Date status</div>
                <div class="venue-status text-available">Open</div>
                <div class="time-slot">${meta.count} active booking${meta.count === 1 ? '' : 's'} on this date${meta.hasVenue ? ' — venue booked, other services still available' : ''}</div>
            </div>`;
        }

        // Per-service capacity
        serviceList.forEach((svc) => {
            const entry = (svc.dates && svc.dates[dateStr]) || null;
            const count = entry ? entry.count : 0;
            const cap = svc.maxPerDay;
            const taken = !!(entry && entry.taken);
            const blocked = (entry && entry.blockedTimes) || [];
            const duration = svc.durationMinutes ? `${svc.durationMinutes} min` : 'exact start only';
            const concurrent = svc.maxConcurrent ? ` · up to ${svc.maxConcurrent} at once` : '';
            const capText = cap === null || cap === undefined
                ? `${count} booked — no daily cap`
                : `${count} / ${cap} booked`;
            html += `
            <div class="availability-card">
                <div class="venue-name">${escapeHtml(svc.name || 'Service')}</div>
                <div class="venue-status ${taken ? 'text-booked' : 'text-available'}">${taken ? 'Full' : 'Available'}</div>
                <div class="time-slot">${capText} · ${duration}${concurrent}</div>
                ${blocked.length ? `<div class="time-slot">Blocked starts: ${blocked.join(', ')}</div>` : ''}
            </div>`;
        });

        // Taken time slots (per-service — a slot blocks only its own service)
        const slots = avail.times[dateStr];
        const slotKeys = slots ? Object.keys(slots).sort() : [];
        html += `
            <div class="availability-card">
                <div class="venue-name">Booked time slots</div>`;
        if (slotKeys.length === 0) {
            html += `<div class="venue-status text-available">None</div>
                     <div class="time-slot">Every time is open for all services</div>`;
        } else {
            html += `<div class="venue-status text-booked">${slotKeys.length} booked</div>`;
            slotKeys.forEach(t => {
                html += `<div class="time-slot">${t} — ${(slots[t] || []).join(', ')}</div>`;
            });
        }
        html += `</div>`;

        // T-24: staff blackout control for the selected date.
        if (meta.blackout) {
            html += `
            <div class="availability-card">
                <div class="venue-name">Staff blackout</div>
                <div class="venue-status text-booked">Closed${meta.blackoutReason ? ' — ' + escapeHtml(meta.blackoutReason) : ''}</div>
                <?php if ($canManageBlackouts): ?>
                <button type="button" onclick="toggleBlackout('${dateStr}')"
                    style="margin-top:8px;padding:7px 11px;border:1px solid #cbd5e1;background:#fff;border-radius:6px;cursor:pointer;">
                    Re-open this date
                </button>
                <?php endif; ?>
            </div>`;
        } else {
            html += `
            <div class="availability-card">
                <div class="venue-name">Staff blackout</div>
                <div class="venue-status text-available">Date is open</div>
                <?php if ($canManageBlackouts): ?>
                <button type="button" onclick="toggleBlackout('${dateStr}')"
                    style="margin-top:8px;padding:7px 11px;border:1px solid #cbd5e1;background:#fff;border-radius:6px;cursor:pointer;">
                    Block this date
                </button>
                <?php endif; ?>
            </div>`;
        }

        availCard.innerHTML = html;
    }
}

// T-24: block/unblock the selected date. The availability endpoint is the
// single source of truth, so the calendar refreshes itself afterwards.
async function toggleBlackout(dateStr) {
    const meta = avail.meta[dateStr] || {};
    const isBlocked = !!meta.blackout;

    let reason = '';
    if (isBlocked) {
        if (!(await pdrConfirm('Re-open ' + dateStr + ' for bookings?', { title: 'Re-open Date', confirmText: 'Re-open' }))) return;
    } else {
        const answer = prompt('Reason for closing ' + dateStr + ' (optional):', '');
        if (answer === null) return; // cancelled
        reason = answer;
    }

    try {
        const res = await fetch('../api/admin/blackout_dates.php', {
            method: isBlocked ? 'DELETE' : 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': PDR_CSRF_TOKEN
            },
            body: JSON.stringify(isBlocked ? { date: dateStr } : { date: dateStr, reason: reason })
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.ok) {
            throw new Error(data.reason || ('HTTP ' + res.status));
        }
        await fetchAvailability();
    } catch (err) {
        alert('Could not update the blackout: ' + err.message);
    }
}

document.addEventListener('DOMContentLoaded', renderCalendar);
</script>

<?php require __DIR__ . '/_page_alert_modal.php'; ?>
<script src="<?php echo pdrAsset('admin-alert.js'); ?>"></script>
<script src="<?php echo pdrAsset('date-format.js'); ?>"></script>
<script src="<?php echo pdrAsset('responsive.js'); ?>"></script>
<script src="<?php echo pdrAsset('a11y.js'); ?>"></script>
</body>
</html>