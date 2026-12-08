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
 * Progress page of an update, rollback or backup job.
 *
 * The status comes from the external function local_autoupdate_get_job_status. While the job
 * runs, Moodle itself can be unavailable for a while:
 * - after a database restore the session is gone: the function is called again without login,
 *   with the job's view token;
 * - in maintenance mode every request is answered with the maintenance page, which embeds the
 *   progress data (<script type="application/json" id="local-autoupdate-progress">);
 * - while the code is being replaced, requests may fail completely: the page just retries.
 *
 * @module     local_autoupdate/progress
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

const FINALSTATES = ['success', 'rolledback', 'rollbackfailed', 'failed', 'aborted', 'noupdates'];
const ALERTS = {
    success: 'alert-success', rolledback: 'alert-warning', rollbackfailed: 'alert-danger',
    failed: 'alert-danger', aborted: 'alert-secondary', noupdates: 'alert-secondary',
};
const INTERVAL = 3000;

/**
 * Progress page controller.
 */
class Progress {
    /**
     * @param {HTMLElement} root
     * @param {object} config {jobid, token, statusurl, status, log, strings}
     */
    constructor(root, config) {
        this.root = root;
        this.config = config;
        this.str = config.strings;
        this.last = config.status;
    }

    /**
     * Element of a region.
     *
     * @param {string} name
     * @returns {HTMLElement}
     */
    region(name) {
        return this.root.querySelector(`[data-region="${name}"]`);
    }

    /**
     * Show a status.
     *
     * @param {object} status
     * @param {string|null} log
     * @param {string} note
     * @returns {boolean} whether the job has finished
     */
    render(status, log, note) {
        const str = this.str;
        this.last = status;
        const steps = status.steps || [];
        const done = status.stepsdone || [];
        const pos = steps.indexOf(status.step);
        const final = FINALSTATES.includes(status.state);
        let percent = (pos >= 0 && steps.length > 1) ? Math.round(100 * pos / (steps.length - 1)) : 0;
        if (final) {
            percent = 100;
        }

        const bar = this.region('bar');
        bar.style.width = percent + '%';
        bar.setAttribute('aria-valuenow', percent);
        bar.textContent = percent + ' %';
        bar.className = 'progress-bar' + (final ? '' : ' progress-bar-striped progress-bar-animated')
            + (status.state === 'success' ? ' bg-success' : '')
            + (status.state === 'rolledback' ? ' bg-warning' : '')
            + (['rollbackfailed', 'failed'].includes(status.state) ? ' bg-danger' : '');

        let text = str['state_' + status.state] || status.state;
        if (status.state === 'queued') {
            text = str.progress_queued;
        } else if (!final && status.step) {
            text = (str['step_' + status.step] || status.step) + ' …';
        }
        if (final && status.message) {
            text += ' – ' + status.message;
        }
        if (note) {
            text += ' ' + note;
        }
        const state = this.region('state');
        state.textContent = text;
        state.className = 'alert ' + (ALERTS[status.state] || 'alert-info');

        const list = this.region('steps');
        list.replaceChildren();
        steps.forEach((step) => {
            const li = document.createElement('li');
            const isdone = done.includes(step) || (final && step === 'done');
            const current = step === status.step && !final;
            li.className = 'list-group-item' + (current ? ' active' : '') + (isdone ? ' text-success' : '')
                + (!isdone && !current ? ' text-muted' : '');
            li.textContent = (isdone ? '✓ ' : (current ? '▶ ' : '')) + (str['step_' + step] || step);
            list.appendChild(li);
        });

        if (status.started) {
            const end = status.finished || Math.floor(Date.now() / 1000);
            const secs = Math.max(0, end - status.started);
            this.region('elapsed').textContent = (final ? str.progress_finished : str.progress_elapsed) + ' '
                + Math.floor(secs / 60) + ':' + ('0' + (secs % 60)).slice(-2) + ' min';
        }
        if (typeof log === 'string') {
            const pre = this.region('log');
            pre.textContent = log || '-';
            pre.scrollTop = pre.scrollHeight;
        }
        return final;
    }

    /**
     * Ask the external function (with session first, then with the view token only).
     *
     * @returns {Promise<object>}
     */
    async fetchStatus() {
        const request = (loginrequired) => Ajax.call([{
            methodname: 'local_autoupdate_get_job_status',
            args: {jobid: this.config.jobid, token: this.config.token},
        }], true, loginrequired, true)[0];
        try {
            return await request(true);
        } catch (e) {
            // Session lost (database restored) or not available: the view token suffices.
            return await request(false);
        }
    }

    /**
     * Progress data embedded in Moodle's maintenance page.
     *
     * @returns {Promise<object|null>}
     */
    async fetchMaintenance() {
        const response = await fetch(this.config.statusurl, {credentials: 'same-origin', cache: 'no-store'});
        const html = await response.text();
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const data = doc.getElementById('local-autoupdate-progress');
        return data ? JSON.parse(data.textContent) : null;
    }

    /**
     * One polling round.
     */
    async poll() {
        let final = false;
        try {
            const result = await this.fetchStatus();
            final = this.render(JSON.parse(result.status), result.log, '');
            if (final && !result.loggedin) {
                this.showRelogin();
            }
        } catch (e) {
            try {
                const embedded = await this.fetchMaintenance();
                this.render(embedded ? Object.assign({}, this.last, embedded) : this.last, null, this.str.progress_maintenance);
            } catch (e2) {
                // While the code is being replaced the server cannot answer for a moment.
                this.render(this.last, null, this.str.progress_offline);
            }
        }
        if (!final) {
            window.setTimeout(() => this.poll(), INTERVAL);
        }
    }

    /**
     * Hint to log in again (the session ended with the database restore).
     */
    showRelogin() {
        if (this.root.querySelector('.local-autoupdate-relogin')) {
            return;
        }
        const note = document.createElement('div');
        note.className = 'alert alert-info mt-2 local-autoupdate-relogin';
        note.textContent = this.str.progress_relogin;
        this.region('state').after(note);
    }

    /**
     * Start.
     */
    start() {
        if (!this.render(this.last, this.config.log, '')) {
            window.setTimeout(() => this.poll(), INTERVAL);
        }
    }
}

/**
 * Initialise the progress page.
 *
 * @param {string} rootId id of the element that carries the configuration in data-config
 */
export const init = (rootId) => {
    const root = document.getElementById(rootId);
    if (!root) {
        return;
    }
    new Progress(root, JSON.parse(root.dataset.config)).start();
};
