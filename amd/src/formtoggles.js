// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Show and hide form parts: an element with data-show-if="name=value" (or data-hide-if) follows
 * the current value of the radio buttons, checkbox or select with that name.
 *
 * @module     local_autoupdate/formtoggles
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Current value of a form field.
 *
 * @param {HTMLFormElement} form
 * @param {string} name
 * @returns {string}
 */
const value = (form, name) => {
    const checked = form.querySelector(`input[name="${name}"]:checked`);
    if (checked) {
        return checked.value;
    }
    const select = form.querySelector(`select[name="${name}"]`);
    return select ? select.value : '';
};

/**
 * Apply all rules of the form.
 *
 * @param {HTMLFormElement} form
 */
const update = (form) => {
    form.querySelectorAll('[data-show-if], [data-hide-if]').forEach((el) => {
        const rule = el.getAttribute('data-show-if') || el.getAttribute('data-hide-if');
        const [name, expected] = rule.split('=');
        const match = value(form, name) === expected;
        el.hidden = el.hasAttribute('data-show-if') ? !match : match;
    });
};

/**
 * Initialise the toggles of a form.
 *
 * @param {string} formId
 */
export const init = (formId) => {
    const form = document.getElementById(formId);
    if (!form) {
        return;
    }
    form.addEventListener('change', () => update(form));
    update(form);
};
