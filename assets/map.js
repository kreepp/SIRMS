/**
 * MAP.JS - Shared Leaflet Map Controller, Geolocation & Hotspot Clustering
 *
 * Purpose:
 * Initializes all `.pinmap` containers across SIRMS and supports four modes:
 * 1. Read-Only Saved Pin (`data-lat`/`data-lng` set, no `data-edit`): Displays a
 *    saved incident location with a re-center control.
 * 2. Interactive Pin Picker (`data-edit="1"`): Acquires progressive GPS fixes via
 *    `watchPosition`, displays an accuracy circle, allows click/drag placement,
 *    populates `#lat`/`#lng` hidden inputs, and dispatches `pinset`.
 * 3. Home Hotspot Map (`data-hot="1"`): Fetches active incident coordinates from
 *    `hotspots.php`, clusters points into zoom-adaptive 50px grid bubbles, and
 *    shows a blue "You are here" marker for the current user.
 * 4. Blank Base Map (e.g., `alerts.php`): Exposes `el._map` for external layers.
 */
(function () {
  'use strict';

  // -------------------------------------------------------------------------
  // 1. Custom SVG Markers, Formatting & Progressive GPS Helpers
  // -------------------------------------------------------------------------

  /**
   * Builds an inline SVG Leaflet DivIcon teardrop pin so no external image is needed.
   *
   * @param {string} [color='#d9261c'] Fill hex color for the pin.
   * @returns {L.DivIcon}
   */
  const createSvgPin = (color) =>
    L.divIcon({
      className: '',
      iconSize: [30, 40],
      iconAnchor: [15, 40],
      html:
        '<svg viewBox="0 0 24 32" width="30" height="40">' +
        '<path d="M12 0C5.4 0 0 5.4 0 12c0 9 12 20 12 20s12-11 12-20C24 5.4 18.6 0 12 0z" fill="' +
        (color || '#d9261c') +
        '" stroke="#fff" stroke-width="1.5"/>' +
        '<circle cx="12" cy="12" r="4.5" fill="#fff"/>' +
        '</svg>',
    });

  /**
   * Formats a distance in meters into rounded meters or kilometers.
   *
   * @param {number} meters
   * @returns {string}
   */
  const formatDistance = (meters) =>
    meters >= 1000 ? (meters / 1000).toFixed(1) + ' km' : Math.round(meters) + ' m';

  /**
   * Watches device geolocation for up to `maxDurationMs` and invokes `onProgress`
   * each time a more accurate fix arrives, stopping early once accuracy <= 30m.
   *
   * @param {function([number, number], number): void} onProgress Called with ([lat, lng], accuracyM).
   * @param {function(): void}                         onError    Called if no fix arrives in time or permission fails.
   * @param {number}                                   maxDurationMs Maximum watch window in ms.
   * @returns {function(): void} Cancellation function to abort the active watch.
   */
  function watchBestGeolocation(onProgress, onError, maxDurationMs) {
    if (!navigator.geolocation) {
      onError();
      return () => {};
    }

    let bestAccuracy = null;
    let watchId      = null;
    let isFinished   = false;
    let timeoutId    = null;

    const stopWatching = () => {
      isFinished = true;
      if (watchId !== null) {
        navigator.geolocation.clearWatch(watchId);
      }
      clearTimeout(timeoutId);
    };

    timeoutId = setTimeout(() => {
      if (isFinished) return;
      stopWatching();
      if (bestAccuracy === null) {
        onError();
      }
    }, maxDurationMs);

    watchId = navigator.geolocation.watchPosition(
      (position) => {
        if (isFinished) return;

        const accuracy = position.coords.accuracy;
        const coords   = [position.coords.latitude, position.coords.longitude];

        if (bestAccuracy === null || accuracy < bestAccuracy) {
          bestAccuracy = accuracy;
          onProgress(coords, accuracy);
        }

        if (accuracy <= 30) {
          stopWatching();
        }
      },
      () => {
        if (isFinished) return;
        stopWatching();
        if (bestAccuracy === null) {
          onError();
        }
      },
      { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 }
    );

    return stopWatching;
  }

  /**
   * Adds a custom top-left Leaflet control button to re-center the map.
   *
   * @param {L.Map}            map     Target Leaflet map instance.
   * @param {function(): void} onClick Handler triggered when clicked.
   */
  function addRecenterControl(map, onClick) {
    const RecenterControl = L.Control.extend({
      options: { position: 'topleft' },
      onAdd() {
        const container = L.DomUtil.create('div', 'leaflet-bar');
        const link      = L.DomUtil.create('a', 'recenter', container);

        link.href  = '#';
        link.title = 'Re-center on my location';
        link.setAttribute('role', 'button');
        link.setAttribute('aria-label', 'Re-center on my location');
        link.innerHTML =
          '<svg viewBox="0 0 24 24" aria-hidden="true">' +
          '<circle cx="12" cy="12" r="3"/>' +
          '<path d="M12 2v4M12 18v4M2 12h4M18 12h4"/>' +
          '<circle cx="12" cy="12" r="8"/>' +
          '</svg>';

        L.DomEvent.disableClickPropagation(container);
        L.DomEvent.on(link, 'click', (e) => {
          L.DomEvent.preventDefault(e);
          onClick();
        });

        return container;
      },
    });

    new RecenterControl().addTo(map);
  }

  // -------------------------------------------------------------------------
  // 2. Campus Incident Hotspot Clustering Layer (`data-hot="1"`)
  // -------------------------------------------------------------------------

  /**
   * Fetches active pinned reports from `hotspots.php` and renders screen-space
   * 50px grid clusters with severity tiers and a bottom-left legend.
   *
   * @param {L.Map} map
   */
  async function initHotspotsLayer(map) {
    let points  = [];
    let isStaff = false;

    try {
      const response = await fetch('hotspots.php', { credentials: 'same-origin' });
      const payload  = await response.json();
      points  = payload.points;
      isStaff = payload.staff;
    } catch (err) {
      return;
    }

    const clusterLayer   = L.layerGroup().addTo(map);
    const buildReportUrl = (pt) =>
      '<a href="manage.php?id=' + pt[2] + '">RPT-' + String(pt[2]).padStart(3, '0') + '</a>';

    const renderClusters = () => {
      clusterLayer.clearLayers();
      const gridCells = {};

      // Group points into 50x50px viewport grid buckets
      points.forEach((pt) => {
        const pixelPt = map.latLngToContainerPoint([pt[0], pt[1]]);
        const cellKey = Math.floor(pixelPt.x / 50) + ':' + Math.floor(pixelPt.y / 50);
        (gridCells[cellKey] = gridCells[cellKey] || []).push(pt);
      });

      Object.values(gridCells).forEach((group) => {
        const count     = group.length;
        const avgLat    = group.reduce((sum, pt) => sum + pt[0], 0) / count;
        const avgLng    = group.reduce((sum, pt) => sum + pt[1], 0) / count;
        const diameter  = 34 + Math.min(count * 2, 26);
        const tierClass = count > 10 ? 'hot3' : count > 5 ? 'hot2' : 'hot1';

        const clusterIcon = L.divIcon({
          className: '',
          iconSize: [diameter, diameter],
          html:
            '<div class="hot ' +
            tierClass +
            '" style="width:' +
            diameter +
            'px;height:' +
            diameter +
            'px;line-height:' +
            diameter +
            'px">' +
            count +
            '</div>',
        });

        L.marker([avgLat, avgLng], { icon: clusterIcon })
          .addTo(clusterLayer)
          .on('click', () => {
            const bounds = L.latLngBounds(group.map((pt) => [pt[0], pt[1]]));
            if (count > 1 && map.getZoom() < 19 && !bounds.getNorthEast().equals(bounds.getSouthWest())) {
              map.fitBounds(bounds, { maxZoom: 19, padding: [40, 40] });
            } else if (isStaff) {
              L.popup()
                .setLatLng([avgLat, avgLng])
                .setContent(group.slice(0, 10).map(buildReportUrl).join('<br>'))
                .openOn(map);
            }
          });
      });
    };

    renderClusters();
    map.on('zoomend', renderClusters);

    // Add bottom-left hotspot density legend
    const legendControl = L.control({ position: 'bottomleft' });
    legendControl.onAdd = () => {
      const div = L.DomUtil.create('div', 'hotlegend');
      div.innerHTML =
        'Active incidents<br><i class="hot1"></i>1-5 <i class="hot2"></i>6-10 <i class="hot3"></i>11+';
      return div;
    };
    legendControl.addTo(map);
  }

  // -------------------------------------------------------------------------
  // 3. Initialize Every `.pinmap` Container on the Page
  // -------------------------------------------------------------------------
  document.querySelectorAll('.pinmap').forEach((container) => {
    const data          = container.dataset;
    const hasSavedPin   = data.lat !== '';
    const initialCenter = hasSavedPin ? [+data.lat, +data.lng] : [+data.clat, +data.clng];

    const map = L.map(container, {
      center: initialCenter,
      zoom: hasSavedPin ? 18 : +data.zoom,
      maxZoom: 19,
    });
    container._map = map;

    // Base map layers (OpenStreetMap + Esri World Imagery Satellite)
    const osmLayer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map);

    const satelliteLayer = L.tileLayer(
      'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
      {
        maxZoom: 19,
        attribution: 'Tiles &copy; Esri',
      }
    );

    L.control.layers({ Map: osmLayer, Satellite: satelliteLayer }).addTo(map);

    // Mode A: Home Hotspot Map (`data-hot="1"`)
    if (data.hot) {
      initHotspotsLayer(map);

      let userMarker   = null;
      let stopHomeFix  = null;

      const onHomeFix = (coords, accuracy) => {
        if (accuracy > 1000) return; // Ignore coarse IP/network guesses
        if (userMarker) {
          userMarker.setLatLng(coords);
        } else {
          userMarker = L.marker(coords, { icon: createSvgPin('#1a73e8') })
            .addTo(map)
            .bindTooltip('You are here');
        }
        map.setView(coords, 17);
      };

      const locateHomeUser = () => {
        if (stopHomeFix) stopHomeFix();
        stopHomeFix = watchBestGeolocation(
          onHomeFix,
          () => map.setView(initialCenter, +data.zoom),
          12000
        );
      };

      addRecenterControl(map, locateHomeUser);
      locateHomeUser();
    }

    // Shared marker placement helper for saved pins and editable pickers
    let pinMarker = null;
    const placePinMarker = (coords) => {
      if (pinMarker) {
        pinMarker.setLatLng(coords);
        return;
      }
      pinMarker = L.marker(coords, {
        draggable: !!data.edit,
        icon: createSvgPin(),
      }).addTo(map);

      if (data.edit) {
        pinMarker.on('dragend', () => {
          const pos = pinMarker.getLatLng();
          applySelectedCoords([pos.lat, pos.lng], false);
        });
      }
    };

    if (hasSavedPin) {
      placePinMarker(initialCenter);
    }

    // Mode B: Read-only saved pin view
    if (hasSavedPin && !data.edit) {
      addRecenterControl(map, () => map.setView(initialCenter, 18));
    }

    // Stop here unless this map is an editable coordinate picker (`data-edit="1"`)
    if (!data.edit) return;

    // Mode C: Interactive Pin Picker (`submit.php` / `sos.php`)
    const latInput      = document.getElementById('lat');
    const lngInput      = document.getElementById('lng');
    const statusLabel   = document.getElementById('pinstat');

    let isManualPin     = false;
    let accuracyCircle  = null;
    let stopPickerFix   = null;

    function applySelectedCoords(coords, isAutoFix) {
      if (!isAutoFix) {
        isManualPin = true;
        if (accuracyCircle) {
          accuracyCircle.remove();
          accuracyCircle = null;
        }
      }

      placePinMarker(coords);
      latInput.value = coords[0].toFixed(7);
      lngInput.value = coords[1].toFixed(7);

      statusLabel.textContent = 'Pin placed. Tap the map or drag the pin to move it.';
      document.dispatchEvent(new Event('pinset'));
    }

    map.on('click', (e) => applySelectedCoords([e.latlng.lat, e.latlng.lng], false));

    const onPickerFix = (coords, accuracy) => {
      if (isManualPin) return;

      if (accuracyCircle) {
        accuracyCircle.remove();
      }
      accuracyCircle = L.circle(coords, {
        radius: accuracy,
        color: '#1a73e8',
        weight: 1,
        fillOpacity: 0.1,
      }).addTo(map);

      if (accuracy <= 1000) {
        applySelectedCoords(coords, true);
        map.setView(coords, accuracy <= 100 ? 18 : 16);
        statusLabel.textContent =
          accuracy <= 100
            ? 'Using your current location (accurate to about ' +
              formatDistance(accuracy) +
              '). Tap the map to move the pin.'
            : 'Your device only estimated your location (within about ' +
              formatDistance(accuracy) +
              '). Check the pin and tap the map to correct it.';
      } else {
        map.fitBounds(accuracyCircle.getBounds());
        statusLabel.textContent =
          'Your device can only guess your location very roughly (within ' +
          formatDistance(accuracy) +
          '). Tap the map where you are.';
      }
    };

    const onPickerFixError = () => {
      if (!isManualPin) {
        statusLabel.textContent = latInput.value
          ? 'Could not get your location. Your pin was not changed.'
          : 'Could not get your location. Tap the map to place the pin.';
      }
    };

    const locatePickerUser = () => {
      if (stopPickerFix) stopPickerFix();
      isManualPin = false;
      statusLabel.textContent = 'Getting your location...';
      stopPickerFix = watchBestGeolocation(onPickerFix, onPickerFixError, 15000);
    };

    addRecenterControl(map, locatePickerUser);

    if (latInput.value && lngInput.value) {
      const existingCoords = [+latInput.value, +lngInput.value];
      applySelectedCoords(existingCoords, true);
      map.setView(existingCoords, 18);
      isManualPin = true;
    } else {
      locatePickerUser();
    }
  });
})();