/**
 * ALERTS.JS - Real-Time Emergency SOS Monitoring, Live Tracking & Responder Controls
 *
 * Purpose:
 * Loaded globally for 'School Authority' users on every authenticated page:
 * 1. Background Notification Mode (all pages except alerts.php): Polls `alerts_feed.php`
 *    continuously (2s visible, 5s hidden), flashes the browser tab title, plays a
 *    Web Audio API chime + device vibration on new alerts, and prepends a sticky
 *    top `.sosbanner` link.
 * 2. Full Responder Dashboard Mode (`alerts.php`, where `#alertlist` exists):
 *    - Clusters nearby alerts within 40 meters using the Haversine formula.
 *    - Renders initial alert pins alongside live moving sender positions (`.livepin`
 *      markers connected by dashed polylines when >= 15m from the origin pin).
 *    - Builds grouped responder cards with live distance/accuracy readouts and
 *      dispatches `respond`, `resolve`, and `release` POST actions to `alerts.php`.
 */
(function () {
  'use strict';

  // -------------------------------------------------------------------------
  // 1. Configuration Constants & Module State
  // -------------------------------------------------------------------------
  const HIDDEN_POLL_MS   = 5000; // Polling interval when tab is backgrounded (never pause completely)
  const VISIBLE_POLL_MS  = 2000; // Polling interval when tab is active
  const GROUP_RADIUS_M   = 40;   // Alerts within 40 meters are clustered as one incident
  const LIVE_MOVE_MIN_M  = 15;   // Minimum displacement (m) to draw a separate live-tracking pin
  const LIVE_STALE_SEC   = 30;   // Live GPS update age (s) after which the marker appears stale

  const alertListEl   = document.getElementById('alertlist');
  const isFullPage    = !!alertListEl;
  const map           = isFullPage ? (document.querySelector('.pinmap') || {})._map : null;
  const markerLayer   = map ? L.layerGroup().addTo(map) : null;

  const knownStatuses = new Map(); // Tracks alert_id -> last known status to detect fresh arrivals
  let isInitialPoll   = true;
  let hasAutoZoomed   = false;
  let currentGroups   = [];

  // Create a global top emergency banner on non-alerts pages
  let globalBanner = null;
  if (!isFullPage) {
    globalBanner           = document.createElement('a');
    globalBanner.className = 'sosbanner';
    globalBanner.href      = 'alerts.php';
    globalBanner.hidden    = true;
    document.body.prepend(globalBanner);
  }

  // -------------------------------------------------------------------------
  // 2. Formatting, Audio/Vibration & Tab Title Notification Helpers
  // -------------------------------------------------------------------------

  /**
   * Escapes HTML special characters to prevent XSS in dynamic card/tooltip templates.
   *
   * @param {*} value
   * @returns {string}
   */
  const escapeHtml = (value) =>
    String(value == null ? '' : value).replace(/[&<>"']/g, (char) => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;',
    }[char]));

  /**
   * Converts elapsed seconds into a compact relative time label.
   *
   * @param {number} seconds
   * @returns {string}
   */
  const formatTimeAgo = (seconds) => {
    if (seconds < 60) return 'just now';
    if (seconds < 3600) return Math.floor(seconds / 60) + ' min ago';
    return Math.floor(seconds / 3600) + ' h ago';
  };

  // Alternates the browser tab title while unacknowledged ('Active') alerts exist
  const originalTitle  = document.title;
  let titleFlashTimer  = null;
  let activeAlertCount = 0;

  /**
   * Starts or stops flashing the document title with the current active alert count.
   *
   * @param {number} count Number of unacknowledged 'Active' alerts.
   */
  function updateTitleFlash(count) {
    activeAlertCount = count;

    if (count > 0 && !titleFlashTimer) {
      let showWarning = false;
      titleFlashTimer = setInterval(() => {
        showWarning    = !showWarning;
        document.title = showWarning ? 'EMERGENCY (' + activeAlertCount + ') - SIRMS' : originalTitle;
      }, 1000);
    } else if (count === 0 && titleFlashTimer) {
      clearInterval(titleFlashTimer);
      titleFlashTimer = null;
      document.title  = originalTitle;
    }
  }

  /**
   * Synthesizes a three-pulse 880Hz Web Audio alert tone and triggers device vibration.
   */
  function playAlertTone() {
    try {
      const AudioCtx = window.AudioContext || window.webkitAudioContext;
      const ctx      = new AudioCtx();

      [0, 0.3, 0.6].forEach((offset) => {
        const osc  = ctx.createOscillator();
        const gain = ctx.createGain();

        osc.frequency.value = 880;
        gain.gain.value     = 0.25;

        osc.connect(gain);
        gain.connect(ctx.destination);

        osc.start(ctx.currentTime + offset);
        osc.stop(ctx.currentTime + offset + 0.18);
      });
    } catch (err) {
      // Audio playback may be blocked until the user interacts with the page
    }

    if (navigator.vibrate) {
      navigator.vibrate([300, 150, 300, 150, 300]);
    }
  }

  // -------------------------------------------------------------------------
  // 3. Geospatial Proximity Grouping (Haversine Clustering)
  // -------------------------------------------------------------------------

  /**
   * Calculates the Haversine distance in meters between two {lat, lng} objects.
   *
   * @param {{lat: number, lng: number}} pointA
   * @param {{lat: number, lng: number}} pointB
   * @returns {number} Distance in meters.
   */
  const haversineMeters = (pointA, pointB) => {
    const earthRadiusM = 6371000;
    const toRad        = Math.PI / 180;
    const dLat         = (pointB.lat - pointA.lat) * toRad;
    const dLng         = (pointB.lng - pointA.lng) * toRad;

    const a =
      Math.sin(dLat / 2) ** 2 +
      Math.cos(pointA.lat * toRad) * Math.cos(pointB.lat * toRad) * Math.sin(dLng / 2) ** 2;

    return 2 * earthRadiusM * Math.asin(Math.sqrt(a));
  };

  /**
   * Clusters alerts within GROUP_RADIUS_M (40m) of each other and sorts groups so
   * locations with unacknowledged ('Active') alerts appear first, then newest first.
   *
   * @param {Array<Object>} alerts
   * @returns {Array<Object>}
   */
  function clusterNearbyAlerts(alerts) {
    const groups = [];

    alerts
      .slice()
      .sort((a, b) => a.id - b.id)
      .forEach((alert) => {
        let group = groups.find((existing) => haversineMeters(existing.anchor, alert) <= GROUP_RADIUS_M);
        if (!group) {
          group = { key: alert.id, anchor: alert, items: [] };
          groups.push(group);
        }
        group.items.push(alert);
      });

    groups.forEach((group) => {
      group.lat    = group.items.reduce((sum, item) => sum + item.lat, 0) / group.items.length;
      group.lng    = group.items.reduce((sum, item) => sum + item.lng, 0) / group.items.length;
      group.active = group.items.filter((item) => item.status === 'Active');
      group.newest = Math.min(...group.items.map((item) => item.ago));
    });

    return groups.sort(
      (a, b) => (b.active.length > 0) - (a.active.length > 0) || a.newest - b.newest
    );
  }

  // -------------------------------------------------------------------------
  // 4. Alert Card & Leaflet Map Rendering (Full Responder Dashboard Only)
  // -------------------------------------------------------------------------

  /**
   * Builds the live-location status line shown inside each sender's alert item.
   *
   * @param {Object} alert
   * @returns {string} HTML string.
   */
  const buildLiveLocationHtml = (alert) => {
    if (!alert.live) {
      return '<div class="muted">No live location yet</div>';
    }

    const driftMeters = haversineMeters(alert, alert.live);
    const movementText =
      driftMeters < LIVE_MOVE_MIN_M
        ? 'staying near the pin'
        : 'moved about ' + Math.round(driftMeters) + ' m from the pin';

    return (
      '<div class="muted">Live location: ' +
      movementText +
      ' (updated ' +
      formatTimeAgo(alert.live.age) +
      ', accurate to about ' +
      alert.live.acc +
      ' m)</div>'
    );
  };

  /**
   * Scrolls to and briefly highlights the alert card corresponding to a clicked map pin.
   *
   * @param {number|string} groupKey
   */
  function highlightAlertCard(groupKey) {
    const cardEl = alertListEl.querySelector('[data-g="' + groupKey + '"]');
    if (!cardEl) return;

    cardEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    cardEl.classList.add('flash');
    setTimeout(() => cardEl.classList.remove('flash'), 1800);
  }

  /**
   * Builds the HTML markup for a single or clustered emergency alert card.
   *
   * @param {Object} group Clustered alert group object.
   * @returns {string} HTML string.
   */
  function buildAlertCardHtml(group) {
    const count      = group.items.length;
    const hasNew     = group.active.length > 0;
    const typeCounts = {};

    group.items.forEach((item) => {
      typeCounts[item.type] = (typeCounts[item.type] || 0) + 1;
    });

    // Partition alerts in this cluster into ones the current user is responding to vs. others
    const myItems         = group.items.filter((item) => item.mine);
    const myIds           = myItems.map((item) => item.id).join(',');
    const joinItems       = group.items.filter((item) => !item.mine);
    const joinIds         = joinItems.map((item) => item.id).join(',');
    const hasCoResponders = myItems.some((item) => item.responders.length > 1) ? 1 : 0;

    const headingTitle = count > 1
      ? count + ' alerts at this location'
      : escapeHtml(group.items[0].type);

    const statusBadge =
      '<span class="badge ' + (hasNew ? 'under-review' : 'submitted') + '">' +
      (hasNew ? 'NEW' : 'Responding') +
      '</span>';

    const typeBreakdownHtml = count > 1
      ? '<p class="muted">' +
        Object.keys(typeCounts).map((t) => escapeHtml(t) + ' x' + typeCounts[t]).join(', ') +
        '</p>'
      : '';

    const itemsListHtml = group.items
      .map((item) => {
        const responderListHtml = item.responders.length
          ? '<div class="muted">Responding:<br>' +
            item.responders.map((r) => escapeHtml(r.name) + (r.you ? ' (you)' : '')).join('<br>') +
            '</div>'
          : '';

        return (
          '<li><b>' +
          escapeHtml(item.name) +
          '</b>' +
          (count > 1 ? ' - ' + escapeHtml(item.type) : '') +
          ' <span class="muted">' +
          formatTimeAgo(item.ago) +
          '</span>' +
          (item.note ? '<br>' + escapeHtml(item.note) : '') +
          '<br><a href="mailto:' +
          escapeHtml(item.email) +
          '">' +
          escapeHtml(item.email) +
          '</a>' +
          buildLiveLocationHtml(item) +
          responderListHtml +
          '</li>'
        );
      })
      .join('');

    const respondButtonHtml = joinIds
      ? '<button data-act="respond" data-ids="' +
        joinIds +
        '">' +
        (group.active.length ? 'I am responding' : 'Join response') +
        (joinItems.length > 1 ? ' (' + joinItems.length + ')' : '') +
        '</button>'
      : '';

    const myActionsHtml = myIds
      ? '<button class="ghost" data-act="resolve" data-ids="' +
        myIds +
        '" data-n="' +
        myItems.length +
        '" data-shared="' +
        hasCoResponders +
        '">Mark ' +
        (myItems.length > 1 ? 'all yours ' : '') +
        'resolved</button>' +
        '<button class="ghost" data-act="release" data-ids="' +
        myIds +
        '">Stop responding</button>'
      : '';

    return (
      '<div class="card alertcard ' +
      (hasNew ? 'new' : '') +
      '" data-g="' +
      group.key +
      '">' +
      '<h2>' +
      headingTitle +
      ' ' +
      statusBadge +
      '</h2>' +
      typeBreakdownHtml +
      '<ul>' +
      itemsListHtml +
      '</ul>' +
      '<div class="row wrap">' +
      '<button class="ghost" data-act="show" data-key="' +
      group.key +
      '">Show on map</button>' +
      respondButtonHtml +
      myActionsHtml +
      '</div>' +
      '<p><a target="_blank" rel="noopener" href="https://www.google.com/maps?q=' +
      group.lat +
      ',' +
      group.lng +
      '">Open in Google Maps</a></p>' +
      '</div>'
    );
  }

  /**
   * Re-renders map pins, live sender trails, and alert cards whenever the feed updates.
   *
   * @param {Array<Object>} alerts      Full list of active/responding alerts.
   * @param {Array<Object>} freshAlerts Newly arrived 'Active' alerts since the last poll.
   */
  function renderDashboard(alerts, freshAlerts) {
    markerLayer.clearLayers();
    currentGroups = clusterNearbyAlerts(alerts);

    // Plot clustered origin SOS pins
    currentGroups.forEach((group) => {
      const count   = group.items.length;
      const hasNew  = group.active.length > 0;
      const pinSize = count > 1 ? 34 : 28;

      const pinIcon = L.divIcon({
        className: '',
        iconSize: [pinSize, pinSize],
        html:
          '<div class="sospin' +
          (count > 1 ? ' grp' : '') +
          (hasNew ? '' : ' resp') +
          '">' +
          (count > 1 ? count : '') +
          '</div>',
      });

      const tooltipText =
        count > 1
          ? count + ' alerts here'
          : escapeHtml(group.items[0].type) + ' - ' + escapeHtml(group.items[0].name);

      L.marker([group.lat, group.lng], { icon: pinIcon })
        .addTo(markerLayer)
        .bindTooltip(tooltipText)
        .on('click', () => highlightAlertCard(group.key));
    });

    // Plot moving sender positions connected by a dashed line to the origin pin
    alerts.forEach((alert) => {
      if (!alert.live) return;

      const driftMeters = haversineMeters(alert, alert.live);
      if (driftMeters < LIVE_MOVE_MIN_M) return;

      const isStale = alert.live.age > LIVE_STALE_SEC;

      L.polyline(
        [
          [alert.lat, alert.lng],
          [alert.live.lat, alert.live.lng],
        ],
        {
          color: '#1a73e8',
          weight: 3,
          dashArray: '6 8',
          opacity: isStale ? 0.4 : 0.8,
        }
      ).addTo(markerLayer);

      const liveIcon = L.divIcon({
        className: '',
        iconSize: [26, 26],
        html: '<div class="livepin' + (isStale ? ' stale' : '') + '"></div>',
      });

      const liveTooltip =
        escapeHtml(alert.name) +
        ' - ' +
        formatTimeAgo(alert.live.age) +
        ' (about ' +
        Math.round(driftMeters) +
        ' m from where the alert was sent)';

      L.marker([alert.live.lat, alert.live.lng], { icon: liveIcon })
        .addTo(markerLayer)
        .bindTooltip(liveTooltip);
    });

    // Fit map bounds on initial load or whenever a brand-new alert arrives
    if (currentGroups.length && (!hasAutoZoomed || freshAlerts.length)) {
      const bounds = L.latLngBounds(currentGroups.map((g) => [g.lat, g.lng]));
      map.fitBounds(bounds, { maxZoom: 18, padding: [60, 60] });
      hasAutoZoomed = true;
    }

    const groupsWithNew = currentGroups.filter((g) => g.active.length).length;

    alertListEl.innerHTML = currentGroups.length
      ? '<p class="muted">' +
        alerts.length +
        ' alert' +
        (alerts.length > 1 ? 's' : '') +
        ' at ' +
        currentGroups.length +
        ' location' +
        (currentGroups.length > 1 ? 's' : '') +
        ' &middot; ' +
        groupsWithNew +
        ' with new alerts</p>' +
        currentGroups.map(buildAlertCardHtml).join('')
      : '<p class="card">No active emergency alerts.</p>';
  }

  // -------------------------------------------------------------------------
  // 5. Feed Polling & Responder Action Event Delegation
  // -------------------------------------------------------------------------

  /**
   * Fetches the latest alert feed, updates global banners/tab flashes, plays audio
   * on newly detected active alerts, and refreshes the dashboard UI if open.
   */
  async function pollAlertsFeed() {
    let payload;
    try {
      const response = await fetch('alerts_feed.php', {
        credentials: 'same-origin',
        cache: 'no-store',
      });
      if (!response.ok) return;
      payload = await response.json();
    } catch (err) {
      return;
    }

    // Identify alerts that transitioned to 'Active' since the previous poll
    const freshAlerts = payload.alerts.filter(
      (alert) => alert.status === 'Active' && knownStatuses.get(alert.id) !== 'Active'
    );
    payload.alerts.forEach((alert) => knownStatuses.set(alert.id, alert.status));

    const totalActive = payload.alerts.filter((alert) => alert.status === 'Active').length;
    updateTitleFlash(totalActive);

    if (globalBanner) {
      globalBanner.hidden      = totalActive === 0;
      globalBanner.textContent =
        'EMERGENCY: ' +
        totalActive +
        ' active alert' +
        (totalActive > 1 ? 's' : '') +
        '. Tap to respond.';
    }

    if (freshAlerts.length && !isInitialPoll) {
      playAlertTone();
    }
    isInitialPoll = false;

    if (isFullPage && map) {
      renderDashboard(payload.alerts, freshAlerts);
    }
  }

  // Delegate button clicks on alert cards ('show', 'respond', 'resolve', 'release')
  if (isFullPage) {
    alertListEl.addEventListener('click', async (e) => {
      const button = e.target.closest('button[data-act]');
      if (!button) return;

      const action = button.dataset.act;

      if (action === 'show') {
        const targetGroup = currentGroups.find((g) => String(g.key) === button.dataset.key);
        if (targetGroup) {
          // Include both the clustered origin pin and any live sender coordinates in view
          const focusPoints = [[targetGroup.lat, targetGroup.lng]];
          targetGroup.items.forEach((item) => {
            if (item.live) {
              focusPoints.push([item.live.lat, item.live.lng]);
            }
          });

          if (focusPoints.length > 1) {
            map.fitBounds(L.latLngBounds(focusPoints), { maxZoom: 19, padding: [60, 60] });
          } else {
            map.flyTo([targetGroup.lat, targetGroup.lng], 19);
          }

          window.scrollTo({ top: 0, behavior: 'smooth' });
        }
        return;
      }

      if (action === 'resolve') {
        const confirmText = +button.dataset.shared
          ? 'Other responders are also on this alert. Mark it resolved for everyone?'
          : +button.dataset.n > 1
            ? 'Mark all ' + button.dataset.n + ' alerts at this location as resolved?'
            : 'Mark this emergency as resolved?';

        if (!confirm(confirmText)) return;
      }

      if (action === 'release') {
        if (!confirm('Stop responding? If nobody else is responding, the alert goes back to NEW.')) {
          return;
        }
      }

      button.disabled = true;

      try {
        const response = await fetch('alerts.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body:
            't=' +
            encodeURIComponent(window.SIRMS_T) +
            '&a=' +
            encodeURIComponent(action) +
            '&ids=' +
            encodeURIComponent(button.dataset.ids),
        });
        const result = await response.json();
        if (result.error) {
          alert(result.error);
        }
      } catch (err) {
        // Ignore transient network errors; next poll will reflect server state
      }

      pollAlertsFeed();
    });
  }

  // Self-scheduling polling loop (2s when visible, 5s when backgrounded)
  async function startPollingLoop() {
    await pollAlertsFeed();
    setTimeout(startPollingLoop, document.hidden ? HIDDEN_POLL_MS : VISIBLE_POLL_MS);
  }

  // Immediately check for alerts when the user switches back to this tab
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      pollAlertsFeed();
    }
  });

  startPollingLoop();
})();