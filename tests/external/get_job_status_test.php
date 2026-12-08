<?php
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

namespace local_autoupdate\external;

use core_external\external_api;
use local_autoupdate\local\updater;

/**
 * Access control of the progress web service.
 *
 * @package    local_autoupdate
 * @category   test
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_autoupdate\external\get_job_status
 */
final class get_job_status_test extends \advanced_testcase {
    /**
     * Administrators get the status.
     */
    public function test_admin(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $result = get_job_status::execute('20261207-120000-test', '');
        $result = external_api::clean_returnvalue(get_job_status::execute_returns(), $result);
        $status = json_decode($result['status'], true);
        $this->assertSame('unknown', $status['state']);
        $this->assertTrue($result['loggedin']);
    }

    /**
     * Without login the view token of the job is required.
     */
    public function test_token(): void {
        $this->resetAfterTest();
        $id = '20261207-120000-test';
        $result = get_job_status::execute($id, updater::view_token($id));
        $this->assertFalse($result['loggedin']);

        $this->expectException(\require_login_exception::class);
        get_job_status::execute($id, 'wrongtoken');
    }

    /**
     * Logged-in users without the capability are refused.
     */
    public function test_no_capability(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        get_job_status::execute('20261207-120000-test', '');
    }
}
