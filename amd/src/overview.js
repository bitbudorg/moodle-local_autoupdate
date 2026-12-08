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
 * Overview page: checks for updates in the background and refreshes the status regions.
 *
 * @module     local_autoupdate/overview
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {getString} from 'core/str';
import Templates from 'core/templates';

let running = false;

/**
 * Run the update check and replace the status box and the list of updates.
 *
 * @param {HTMLElement} root
 */
const check = async(root) => {
    if (running) {
        return;
    }
    running = true;
    const state = root.querySelector('[data-region="checkstate"]');
    try {
        if (state) {
            const [icon, text] = await Promise.all([
                Templates.renderPix('i/loading', 'core'),
                getString('checking', 'local_autoupdate'),
            ]);
            state.innerHTML = icon + ' ' + text;
        }
        const result = await Ajax.call([{methodname: 'local_autoupdate_check_updates', args: {}}])[0];
        // Rendered by the server from the templates local_autoupdate/hero and local_autoupdate/updates.
        root.querySelector('[data-region="hero"]').innerHTML = result.hero;
        root.querySelector('[data-region="updates"]').innerHTML = result.updates;
    } catch (e) {
        const current = root.querySelector('[data-region="checkstate"]');
        if (current) {
            current.textContent = await getString('checkfailed', 'local_autoupdate');
        }
    } finally {
        running = false;
    }
};

/**
 * Initialise the overview page.
 *
 * @param {string} rootId id of the page's root element
 */
export const init = (rootId) => {
    const root = document.getElementById(rootId);
    if (!root) {
        return;
    }
    root.addEventListener('click', (e) => {
        if (e.target.closest('[data-action="local-autoupdate-check"]')) {
            e.preventDefault();
            check(root);
        }
    });
    if (root.dataset.checking === '1') {
        check(root);
    }
};
