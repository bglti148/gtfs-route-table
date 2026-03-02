/**
 * MATA GTFS Timetable — Frontend JavaScript
 *
 * Vanilla JS (no framework). Handles:
 * - Fetching routes from REST API and populating the dropdown
 * - Fetching schedule data on route/date change
 * - Rendering accessible timetable tables for each direction
 * - Branching route handling (null times → dash cells)
 * - Date picker bounds from API validity window
 *
 * Expects `mataGtfs.restUrl` and `mataGtfs.nonce` from wp_localize_script().
 */
(function () {
    'use strict';

    // Bail if localized data is missing.
    if (typeof mataGtfs === 'undefined' || !mataGtfs.restUrl) {
        return;
    }

    var REST_URL = mataGtfs.restUrl;
    var NONCE = mataGtfs.nonce;

    /**
     * Initialize all timetable block instances on the page.
     */
    function init() {
        var blocks = document.querySelectorAll('.mata-gtfs-timetable');
        for (var i = 0; i < blocks.length; i++) {
            initBlock(blocks[i]);
        }
    }

    /**
     * Initialize a single timetable block instance.
     *
     * @param {HTMLElement} block The block wrapper element.
     */
    function initBlock(block) {
        var routeSelect = block.querySelector('.mata-gtfs-timetable__route-select');
        var dateInput = block.querySelector('.mata-gtfs-timetable__date-input');
        var tablesContainer = block.querySelector('.mata-gtfs-timetable__tables');
        var messageEl = block.querySelector('.mata-gtfs-timetable__message');
        var defaultRoute = block.getAttribute('data-default-route') || '';

        if (!routeSelect || !dateInput || !tablesContainer) {
            return;
        }

        // Set date input to today.
        var today = new Date().toISOString().split('T')[0];
        dateInput.value = today;

        // Fetch routes and populate dropdown.
        fetchRoutes(routeSelect, defaultRoute, function () {
            // If a default route is set or a route is selected, fetch schedule.
            if (routeSelect.value) {
                fetchSchedule(routeSelect.value, dateInput.value, block);
            }
        });

        // Event listeners.
        routeSelect.addEventListener('change', function () {
            if (routeSelect.value && dateInput.value) {
                fetchSchedule(routeSelect.value, dateInput.value, block);
            }
        });

        dateInput.addEventListener('change', function () {
            if (routeSelect.value && dateInput.value) {
                fetchSchedule(routeSelect.value, dateInput.value, block);
            }
        });
    }

    /**
     * Fetch routes from the REST API and populate the select element.
     *
     * @param {HTMLSelectElement} selectEl    The route dropdown.
     * @param {string}           defaultRoute Route ID to pre-select.
     * @param {Function}         callback     Called after routes are loaded.
     */
    function fetchRoutes(selectEl, defaultRoute, callback) {
        fetch(REST_URL + 'routes', {
            method: 'GET',
            headers: {
                'X-WP-Nonce': NONCE,
            },
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Failed to load routes');
                }
                return response.json();
            })
            .then(function (routes) {
                // Clear loading option.
                selectEl.innerHTML = '';

                // Add placeholder.
                var placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = 'Select a route\u2026';
                selectEl.appendChild(placeholder);

                // Add route options.
                for (var i = 0; i < routes.length; i++) {
                    var route = routes[i];
                    var option = document.createElement('option');
                    option.value = route.route_id;
                    option.textContent = route.route_short_name + ' \u2014 ' + route.route_long_name;
                    selectEl.appendChild(option);
                }

                // Pre-select default route if specified.
                if (defaultRoute) {
                    selectEl.value = defaultRoute;
                }

                if (typeof callback === 'function') {
                    callback();
                }
            })
            .catch(function (err) {
                selectEl.innerHTML = '<option value="">Failed to load routes</option>';
                console.error('MATA GTFS:', err);
            });
    }

    /**
     * Fetch schedule data and render timetables.
     *
     * @param {string}      routeId Route ID.
     * @param {string}      date    Date in YYYY-MM-DD format.
     * @param {HTMLElement}  block   The block wrapper element.
     */
    function fetchSchedule(routeId, date, block) {
        var tablesContainer = block.querySelector('.mata-gtfs-timetable__tables');
        var messageEl = block.querySelector('.mata-gtfs-timetable__message');
        var dateInput = block.querySelector('.mata-gtfs-timetable__date-input');

        // Show loading state.
        block.classList.add('is-loading');
        tablesContainer.innerHTML = '';
        messageEl.style.display = 'none';

        fetch(REST_URL + 'schedule', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': NONCE,
            },
            body: JSON.stringify({
                route_id: routeId,
                date: date,
            }),
        })
            .then(function (response) {
                if (!response.ok) {
                    return response.json().then(function (data) {
                        var error = new Error(data.message || 'Request failed');
                        error.code = data.code || 'unknown';
                        throw error;
                    });
                }
                return response.json();
            })
            .then(function (data) {
                block.classList.remove('is-loading');

                // Update date picker bounds from validity window.
                if (data.validity) {
                    dateInput.min = data.validity.start_date;
                    dateInput.max = data.validity.end_date;
                }

                // Render timetables for each direction.
                if (data.directions && data.directions.length > 0) {
                    for (var i = 0; i < data.directions.length; i++) {
                        var table = renderTimetable(data.directions[i], data.route, data.service_type);
                        tablesContainer.appendChild(table);
                    }
                } else {
                    showMessage(messageEl, 'No schedule data available for this route and date.');
                }
            })
            .catch(function (err) {
                block.classList.remove('is-loading');

                if (err.code === 'no_service') {
                    showMessage(messageEl, 'No service on the selected date.');
                } else if (err.code === 'invalid_route') {
                    showMessage(messageEl, 'Route not found.');
                } else {
                    showMessage(messageEl, 'Unable to load schedule. Please try again.');
                    console.error('MATA GTFS:', err);
                }
            });
    }

    /**
     * Render a timetable for one direction.
     *
     * @param {Object} direction Direction data from API: { direction_id, headsign, stops, trips }
     * @param {Object} route     Route info: { route_short_name, route_long_name, route_color }
     * @param {string} serviceType "weekday", "saturday", or "sunday"
     * @return {HTMLElement} Wrapper div containing the table.
     */
    function renderTimetable(direction, route, serviceType) {
        var wrapper = document.createElement('div');
        wrapper.className = 'mata-gtfs-timetable__table-wrap';

        var table = document.createElement('table');
        table.className = 'mata-gtfs-timetable__table';

        // Caption with route name, direction label, headsign, and service day.
        var caption = document.createElement('caption');
        var dirLabel = direction.direction_id === 0 ? 'Outbound' : 'Inbound';
        var captionText =
            'Route ' +
            route.route_short_name +
            ' ' +
            route.route_long_name +
            ' \u2014 ' +
            dirLabel;
        if (direction.headsign) {
            captionText += ' to ' + direction.headsign;
        }
        captionText +=
            ' \u2014 ' +
            serviceType.charAt(0).toUpperCase() +
            serviceType.slice(1);
        caption.textContent = captionText;
        table.appendChild(caption);

        // Route color swatch bar.
        if (route.route_color) {
            table.style.borderTop = '4px solid #' + route.route_color;
        }

        // Table header: stop names.
        var thead = document.createElement('thead');
        var headerRow = document.createElement('tr');

        for (var s = 0; s < direction.stops.length; s++) {
            var th = document.createElement('th');
            th.scope = 'col';
            th.textContent = direction.stops[s].stop_name;
            headerRow.appendChild(th);
        }
        thead.appendChild(headerRow);
        table.appendChild(thead);

        // Table body: one row per trip.
        var tbody = document.createElement('tbody');

        for (var t = 0; t < direction.trips.length; t++) {
            var trip = direction.trips[t];
            var tr = document.createElement('tr');

            for (var c = 0; c < direction.stops.length; c++) {
                var td = document.createElement('td');
                var time = trip.times[c];

                if (time !== null && time !== undefined) {
                    td.textContent = time;
                } else {
                    td.className = 'no-service';
                    td.setAttribute('aria-label', 'No service at this stop');
                    td.textContent = '\u2014';
                }
                tr.appendChild(td);
            }

            tbody.appendChild(tr);
        }

        table.appendChild(tbody);
        wrapper.appendChild(table);

        return wrapper;
    }

    /**
     * Show a message in the message element.
     *
     * @param {HTMLElement} el      The message element.
     * @param {string}      message Text to display.
     */
    function showMessage(el, message) {
        el.textContent = message;
        el.style.display = 'block';
    }

    // Initialize when DOM is ready.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
