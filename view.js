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
        var dropdown = block.querySelector('.mata-gtfs-timetable__dropdown');
        var dateInput = block.querySelector('.mata-gtfs-timetable__date-input');
        var tablesContainer = block.querySelector('.mata-gtfs-timetable__tables');
        var messageEl = block.querySelector('.mata-gtfs-timetable__message');
        var defaultRoute = block.getAttribute('data-default-route') || '';
        var filterAgency = block.getAttribute('data-filter-agency') || '';

        if (!dropdown || !dateInput || !tablesContainer) {
            return;
        }

        // Dropdown state.
        var state = { value: '', routes: [] };

        // Set date input to today.
        var today = new Date().toISOString().split('T')[0];
        dateInput.value = today;

        // Fetch routes and populate dropdown.
        fetchRoutes(dropdown, state, defaultRoute, filterAgency, function () {
            if (state.value) {
                fetchSchedule(state.value, dateInput.value, block);
            }
        });

        // Set up dropdown interaction.
        initDropdown(dropdown, state, function (routeId) {
            if (routeId && dateInput.value) {
                fetchSchedule(routeId, dateInput.value, block);
            }
        });

        dateInput.addEventListener('change', function () {
            if (state.value && dateInput.value) {
                fetchSchedule(state.value, dateInput.value, block);
            }
        });
    }

    /**
     * Initialize the custom dropdown's open/close and keyboard behavior.
     *
     * @param {HTMLElement} dropdown The .mata-gtfs-timetable__dropdown element.
     * @param {Object}      state    Shared state object with `value` and `routes`.
     * @param {Function}    onChange Called with the new route_id when selection changes.
     */
    function initDropdown(dropdown, state, onChange) {
        var trigger = dropdown.querySelector('.mata-gtfs-timetable__dropdown-trigger');
        var list = dropdown.querySelector('.mata-gtfs-timetable__dropdown-list');
        var activeIndex = -1;

        function open() {
            dropdown.setAttribute('aria-expanded', 'true');
            list.style.display = 'block';

            // Scroll to active option.
            var active = list.querySelector('[aria-selected="true"]');
            if (active) {
                active.scrollIntoView({ block: 'nearest' });
                activeIndex = getOptionIndex(active);
            }
        }

        function close() {
            dropdown.setAttribute('aria-expanded', 'false');
            list.style.display = 'none';
            activeIndex = -1;
            clearHighlight();
        }

        function isOpen() {
            return dropdown.getAttribute('aria-expanded') === 'true';
        }

        function getOptions() {
            return list.querySelectorAll('[role="option"]');
        }

        function getOptionIndex(el) {
            var options = getOptions();
            for (var i = 0; i < options.length; i++) {
                if (options[i] === el) return i;
            }
            return -1;
        }

        function clearHighlight() {
            var options = getOptions();
            for (var i = 0; i < options.length; i++) {
                options[i].classList.remove('is-highlighted');
            }
        }

        function highlightIndex(idx) {
            var options = getOptions();
            if (idx < 0 || idx >= options.length) return;
            clearHighlight();
            activeIndex = idx;
            options[idx].classList.add('is-highlighted');
            options[idx].scrollIntoView({ block: 'nearest' });
        }

        function selectOption(optionEl) {
            var options = getOptions();
            for (var i = 0; i < options.length; i++) {
                options[i].setAttribute('aria-selected', 'false');
            }
            optionEl.setAttribute('aria-selected', 'true');

            var routeId = optionEl.getAttribute('data-value');
            state.value = routeId;

            // Update trigger label.
            var label = dropdown.querySelector('.mata-gtfs-timetable__dropdown-label');
            label.innerHTML = optionEl.innerHTML;

            close();
            trigger.focus();

            if (typeof onChange === 'function') {
                onChange(routeId);
            }
        }

        // Toggle on click.
        trigger.addEventListener('click', function (e) {
            e.preventDefault();
            if (isOpen()) {
                close();
            } else {
                open();
            }
        });

        // Select on option click.
        list.addEventListener('click', function (e) {
            var option = e.target.closest('[role="option"]');
            if (option) {
                selectOption(option);
            }
        });

        // Close on outside click.
        document.addEventListener('click', function (e) {
            if (isOpen() && !dropdown.contains(e.target)) {
                close();
            }
        });

        // Keyboard navigation.
        trigger.addEventListener('keydown', function (e) {
            var key = e.key;
            if (key === 'ArrowDown' || key === 'ArrowUp') {
                e.preventDefault();
                if (!isOpen()) {
                    open();
                } else {
                    var options = getOptions();
                    if (key === 'ArrowDown') {
                        highlightIndex(Math.min(activeIndex + 1, options.length - 1));
                    } else {
                        highlightIndex(Math.max(activeIndex - 1, 0));
                    }
                }
            } else if (key === 'Enter' || key === ' ') {
                e.preventDefault();
                if (isOpen() && activeIndex >= 0) {
                    selectOption(getOptions()[activeIndex]);
                } else if (!isOpen()) {
                    open();
                }
            } else if (key === 'Escape') {
                if (isOpen()) {
                    e.preventDefault();
                    close();
                }
            }
        });

        // Store reference for fetchRoutes to access.
        dropdown._selectOption = selectOption;
    }

    /**
     * Fetch routes from the REST API and populate the custom dropdown.
     *
     * @param {HTMLElement} dropdown     The dropdown container element.
     * @param {Object}      state        Shared state object.
     * @param {string}      defaultRoute Route ID to pre-select.
     * @param {string}      filterAgency Agency ID to filter by (empty = all).
     * @param {Function}    callback     Called after routes are loaded.
     */
    function fetchRoutes(dropdown, state, defaultRoute, filterAgency, callback) {
        var list = dropdown.querySelector('.mata-gtfs-timetable__dropdown-list');
        var label = dropdown.querySelector('.mata-gtfs-timetable__dropdown-label');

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
                // Filter by agency if specified.
                if (filterAgency) {
                    routes = routes.filter(function (route) {
                        return route.agency_id === filterAgency;
                    });
                }

                state.routes = routes;
                list.innerHTML = '';

                // Build route options with colored icons.
                var defaultOption = null;
                for (var i = 0; i < routes.length; i++) {
                    var route = routes[i];
                    var li = document.createElement('li');
                    li.setAttribute('role', 'option');
                    li.setAttribute('aria-selected', 'false');
                    li.setAttribute('data-value', route.route_id);
                    li.className = 'mata-gtfs-timetable__dropdown-option';

                    var icon = document.createElement('span');
                    icon.className = 'mata-gtfs-timetable__route-icon';
                    if (route.route_color) {
                        icon.style.backgroundColor = '#' + route.route_color;
                    }
                    li.appendChild(icon);

                    var text = document.createTextNode(
                        route.route_short_name + ' \u2014 ' + route.route_long_name
                    );
                    li.appendChild(text);

                    list.appendChild(li);

                    if (defaultRoute && route.route_id === defaultRoute) {
                        defaultOption = li;
                    }
                }

                // Update label to placeholder state.
                label.textContent = 'Select a route\u2026';

                // Pre-select default route if specified.
                if (defaultOption && dropdown._selectOption) {
                    dropdown._selectOption(defaultOption);
                }

                if (typeof callback === 'function') {
                    callback();
                }
            })
            .catch(function (err) {
                label.textContent = 'Failed to load routes';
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

        // Add route icon before caption text.
        var captionIcon = document.createElement('span');
        captionIcon.className = 'mata-gtfs-timetable__route-icon';
        if (route.route_color) {
            captionIcon.style.backgroundColor = '#' + route.route_color;
        }
        caption.appendChild(captionIcon);
        caption.appendChild(document.createTextNode(captionText));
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
