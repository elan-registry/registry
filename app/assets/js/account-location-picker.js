/**
 * Account Settings Location Picker
 *
 * Starts the LocationPicker on the account settings page and fills it with the
 * owner's saved location. The page passes its data as JSON in the `data-picker`
 * attribute of `#location-picker-settings`: csrfToken, urlRoot, city, state,
 * country, lat and lon. Load location-picker.min.js before this script.
 *
 * @package ElanRegistry
 * @since 2.36.0
 * @link https://github.com/elan-registry/registry/issues/2891
 */
(function () {
    'use strict';

    $(document).ready(function () {
        const pickerId = 'location-picker-settings';
        const container = document.getElementById(pickerId);
        if (!container) {
            return;
        }
        const data = JSON.parse(container.getAttribute('data-picker'));

        new LocationPicker({
            containerId: pickerId,
            csrfToken: data.csrfToken,
            urlRoot: data.urlRoot,
            showGPS: true,
            required: true
        });

        const current = {
            city: data.city,
            state: data.state,
            country: data.country,
            lat: data.lat,
            lon: data.lon
        };
        if (!current.city || !current.country) {
            return;
        }
        const displayText = [current.city, current.state, current.country].filter(Boolean).join(', ');
        document.getElementById(pickerId + '-input').value = displayText;
        if (!current.lat || !current.lon) {
            return;
        }
        Object.keys(current).forEach(function (field) {
            document.getElementById(pickerId + '-' + field).value = current[field];
        });
        document.getElementById(pickerId + '-selected-text').textContent = displayText;
        document.getElementById(pickerId + '-coords').textContent = current.lat + ', ' + current.lon;
        document.getElementById(pickerId + '-selected').classList.remove('d-none');
    });
})();
