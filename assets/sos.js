/**
 * SOS.JS - Emergency SOS Confirmation Dialog, Live GPS Telemetry & Status Poller
 *
 * Purpose:
 * Powers both states of `sos.php` for general campus users:
 * 1. Pre-Alert State (`#sosbtn`): Enables the SOS trigger button once a map pin
 *    coordinate is set (`pinset` event) and manages the `<dialog id="confirm">`
 *    confirmation modal.
 * 2. Active-Alert State (`#sosstatus`): Continuously streams high-accuracy GPS
 *    telemetry (`a=loc`) to `sos.php` while throttling stationary updates,
 *    requests a Screen Wake Lock so mobile devices stay awake, and polls
 *    `sos.php?status=1` every 2 seconds to update responder status or reload
 *    when the alert is resolved/cancelled.
 */
(function () {
  'use strict';

  // -------------------------------------------------------------------------
  // 1. Pre-Alert Confirmation Modal Controller (`#sosbtn`)
  // -------------------------------------------------------------------------
  const triggerBtn = document.getElementById('sosbtn');

  if (triggerBtn) {
    const latInput      = document.getElementById('lat');
    const confirmDialog = document.getElementById('confirm');
    const cancelBtn     = document.getElementById('no');

    const syncTriggerState = () => {
      triggerBtn.disabled = !latInput.value;
    };

    document.addEventListener('pinset', syncTriggerState);
    triggerBtn.addEventListener('click', () => confirmDialog.showModal());
    cancelBtn.addEventListener('click', () => confirmDialog.close());

    syncTriggerState();
  }

  // -------------------------------------------------------------------------
  // 2. Active SOS Live Telemetry, Wake Lock & Status Polling (`#sosstatus`)
  // -------------------------------------------------------------------------
  const statusBanner = document.getElementById('sosstatus');

  if (statusBanner) {
    const csrfToken       = (document.querySelector('.sosbox input[name="t"]') || {}).value;
    const liveStateEl     = document.getElementById('livestate');

    const MIN_SEND_MS     = 5000;  // Minimum interval between GPS transmissions (5s)
    const HEARTBEAT_MS    = 20000; // Force heartbeat update even if stationary (20s)
    const MIN_MOVE_METERS = 3;     // Minimum movement distance to trigger an update (3m)
    const MAX_ACCURACY_M  = 1000;  // Discard coarse IP/cell fixes worse than 1000m
    const STATUS_POLL_MS  = 2000;  // Server status check interval (2s)

    let lastSentCoords    = null;
    let lastSentTimestamp = 0;
    let wakeLockSentinel  = null;

    /**
     * Formats the human-readable status message based on responder count.
     *
     * @param {{status: string, count: number, responder?: string}} payload
     * @returns {string}
     */
    const formatStatusMessage = (payload) => {
      if (payload.status === 'Active') {
        return 'Alert sent. Responders have been notified.';
      }
      if (payload.count > 1) {
        return 'Multiple responders are on the way.';
      }
      return 'A responder is on the way.' + (payload.responder ? ' (' + payload.responder + ')' : '');
    };

    /**
     * Calculates Haversine distance in meters between two [lat, lng] tuples.
     *
     * @param {[number, number]} pointA
     * @param {[number, number]} pointB
     * @returns {number}
     */
    const haversineMeters = (pointA, pointB) => {
      const toRad        = Math.PI / 180;
      const earthRadiusM = 6371000;
      const dLat         = (pointB[0] - pointA[0]) * toRad;
      const dLng         = (pointB[1] - pointA[1]) * toRad;

      const a =
        Math.sin(dLat / 2) ** 2 +
        Math.cos(pointA[0] * toRad) * Math.cos(pointB[0] * toRad) * Math.sin(dLng / 2) ** 2;

      return 2 * earthRadiusM * Math.asin(Math.sqrt(a));
    };

    /**
     * Posts updated GPS coordinates and accuracy to `sos.php`.
     *
     * @param {[number, number]} coords   [latitude, longitude]
     * @param {number}           accuracy GPS accuracy in meters
     */
    const transmitLiveLocation = (coords, accuracy) => {
      const roundedAcc = Math.round(accuracy);

      fetch('sos.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body:
          't=' + encodeURIComponent(csrfToken) +
          '&a=loc' +
          '&lat=' + coords[0] +
          '&lng=' + coords[1] +
          '&acc=' + roundedAcc,
      })
        .then((response) => response.json())
        .then((result) => {
          if (liveStateEl && result.ok) {
            liveStateEl.textContent =
              'Sharing your live location with responders (accurate to about ' +
              roundedAcc +
              ' m). Keep this page open.';
          }
        })
        .catch(() => {
          if (liveStateEl) {
            liveStateEl.textContent = 'Could not send your location. Check your connection.';
          }
        });
    };

    // Stream high-accuracy GPS position updates while the alert remains active
    if (navigator.geolocation && csrfToken) {
      navigator.geolocation.watchPosition(
        (position) => {
          const coords   = [position.coords.latitude, position.coords.longitude];
          const accuracy = position.coords.accuracy;
          const now      = Date.now();

          if (accuracy > MAX_ACCURACY_M) {
            if (liveStateEl) {
              liveStateEl.textContent = 'Your device cannot get a precise location right now.';
            }
            return;
          }

          const distanceMoved = lastSentCoords ? haversineMeters(lastSentCoords, coords) : Infinity;
          const elapsedMs     = now - lastSentTimestamp;

          if (elapsedMs >= MIN_SEND_MS && (distanceMoved >= MIN_MOVE_METERS || elapsedMs >= HEARTBEAT_MS)) {
            lastSentTimestamp = now;
            lastSentCoords    = coords;
            transmitLiveLocation(coords, accuracy);
          }
        },
        () => {
          if (liveStateEl) {
            liveStateEl.textContent = 'Live location is off. Allow location to share it with responders.';
          }
        },
        { enableHighAccuracy: true, maximumAge: 0, timeout: 20000 }
      );
    }

    /**
     * Requests a Screen Wake Lock so mobile browsers keep streaming GPS updates.
     */
    const requestScreenWakeLock = async () => {
      try {
        if ('wakeLock' in navigator && !document.hidden) {
          wakeLockSentinel = await navigator.wakeLock.request('screen');
        }
      } catch (err) {
        // Wake Lock may be unavailable or denied by battery-saver settings
      }
    };

    requestScreenWakeLock();
    document.addEventListener('visibilitychange', requestScreenWakeLock);

    // Poll alert lifecycle status every 2 seconds while tab is visible
    setInterval(async () => {
      if (document.hidden) return;

      try {
        const response = await fetch('sos.php?status=1', {
          credentials: 'same-origin',
          cache: 'no-store',
        });
        const payload = await response.json();

        if (payload.status === 'Active' || payload.status === 'Responding') {
          statusBanner.textContent = formatStatusMessage(payload);
          statusBanner.className   = 'sosstate ' + payload.status.toLowerCase();
        } else {
          location.reload();
        }
      } catch (err) {
        // Ignore transient network errors; next interval will retry
      }
    }, STATUS_POLL_MS);
  }
})();