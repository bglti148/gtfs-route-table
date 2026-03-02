/**
 * MATA GTFS Timetable — Gutenberg Block (Editor)
 *
 * Registers the mata/timetable-viewer block with a static mockup preview
 * in the editor. The block is dynamic (rendered by PHP on the frontend),
 * so save() returns null.
 */
(function () {
    var el = wp.element.createElement;
    var registerBlockType = wp.blocks.registerBlockType;
    var InspectorControls = wp.blockEditor.InspectorControls;
    var PanelBody = wp.components.PanelBody;
    var TextControl = wp.components.TextControl;
    var SelectControl = wp.components.SelectControl;
    var Disabled = wp.components.Disabled;

    registerBlockType('mata/timetable-viewer', {
        title: 'GTFS Timetable Viewer',
        description: 'Displays an interactive timetable with route selector and date picker powered by GTFS feed data.',
        category: 'widgets',
        icon: 'list-view',
        supports: {
            html: false,
            multiple: true,
        },
        attributes: {
            defaultRoute: {
                type: 'string',
                default: '',
            },
            filterAgency: {
                type: 'string',
                default: '',
            },
        },

        edit: function (props) {
            var defaultRoute = props.attributes.defaultRoute;
            var filterAgency = props.attributes.filterAgency;

            return el(
                wp.element.Fragment,
                null,
                // Inspector controls (sidebar).
                el(
                    InspectorControls,
                    null,
                    el(
                        PanelBody,
                        { title: 'Timetable Settings', initialOpen: true },
                        el(SelectControl, {
                            label: 'Route Category',
                            help: 'Filter routes by transit type. Leave on "All Routes" to show everything.',
                            value: filterAgency,
                            options: [
                                { label: 'All Routes', value: '' },
                                { label: 'Bus', value: '1' },
                                { label: 'Trolley', value: '2' },
                            ],
                            onChange: function (value) {
                                props.setAttributes({ filterAgency: value });
                            },
                        }),
                        el(TextControl, {
                            label: 'Default Route ID',
                            help: 'Pre-select a route when the block loads (e.g., "42" for Crosstown). Leave blank for no default.',
                            value: defaultRoute,
                            onChange: function (value) {
                                props.setAttributes({ defaultRoute: value });
                            },
                        })
                    )
                ),
                // Block preview (disabled mockup).
                el(
                    Disabled,
                    null,
                    el(
                        'div',
                        { className: 'mata-gtfs-timetable mata-gtfs-timetable--editor' },
                        el(
                            'div',
                            { className: 'mata-gtfs-timetable__controls' },
                            el(
                                'div',
                                { className: 'mata-gtfs-timetable__dropdown' },
                                el(
                                    'button',
                                    { className: 'mata-gtfs-timetable__dropdown-trigger', type: 'button' },
                                    el('span', { className: 'mata-gtfs-timetable__route-icon', style: { backgroundColor: '#0000FF' } }),
                                    el('span', { className: 'mata-gtfs-timetable__dropdown-label' },
                                        defaultRoute ? 'Route ' + defaultRoute : 'Select a route\u2026'
                                    ),
                                    el('span', { className: 'mata-gtfs-timetable__dropdown-arrow' }, '\u25BE')
                                )
                            ),
                            el('input', {
                                type: 'date',
                                className: 'mata-gtfs-timetable__date-input',
                                value: new Date().toISOString().split('T')[0],
                                readOnly: true,
                            })
                        ),
                        el(
                            'div',
                            { className: 'mata-gtfs-timetable__tables' },
                            el(
                                'table',
                                { className: 'mata-gtfs-timetable__table' },
                                el(
                                    'caption',
                                    null,
                                    (defaultRoute ? 'Route ' + defaultRoute + ' — Outbound' : 'Select route to view schedule')
                                ),
                                el(
                                    'thead',
                                    null,
                                    el(
                                        'tr',
                                        null,
                                        el('th', { scope: 'col' }, 'Stop A'),
                                        el('th', { scope: 'col' }, 'Stop B'),
                                        el('th', { scope: 'col' }, 'Stop C'),
                                        el('th', { scope: 'col' }, 'Stop D'),
                                        el('th', { scope: 'col' }, 'Stop E')
                                    )
                                ),
                                el(
                                    'tbody',
                                    null,
                                    el(
                                        'tr',
                                        null,
                                        el('td', null, '6:00am'),
                                        el('td', null, '6:12am'),
                                        el('td', null, '6:25am'),
                                        el('td', { className: 'no-service' }, '\u2014'),
                                        el('td', null, '6:45am')
                                    ),
                                    el(
                                        'tr',
                                        null,
                                        el('td', null, '6:30am'),
                                        el('td', null, '6:42am'),
                                        el('td', { className: 'no-service' }, '\u2014'),
                                        el('td', null, '7:05am'),
                                        el('td', null, '7:15am')
                                    ),
                                    el(
                                        'tr',
                                        null,
                                        el('td', null, '7:00am'),
                                        el('td', null, '7:12am'),
                                        el('td', null, '7:25am'),
                                        el('td', { className: 'no-service' }, '\u2014'),
                                        el('td', null, '7:45am')
                                    )
                                )
                            )
                        )
                    )
                )
            );
        },

        save: function () {
            // Dynamic block — rendered by PHP render_callback.
            return null;
        },
    });
})();
