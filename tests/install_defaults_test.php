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

namespace local_autoupdate;

use local_autoupdate\local\defaults;
use local_autoupdate\local\schedule;

/**
 * A fresh installation must not change the site on its own.
 *
 * @package    local_autoupdate
 * @category   test
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_autoupdate\local\defaults
 * @covers     \local_autoupdate\local\schedule
 */
final class install_defaults_test extends \advanced_testcase {
    /**
     * After installation the plugin is in manual mode and its scheduled task is disabled.
     */
    public function test_fresh_install_is_manual(): void {
        $this->resetAfterTest();
        $this->assertSame('manual', defaults::VALUES['updatemode']);
        $this->assertSame('manual', get_config('local_autoupdate', 'updatemode'));
        $this->assertEmpty(get_config('local_autoupdate', 'backupauto'));
        $this->assertFalse(schedule::is_auto());
        $this->assertFalse(schedule::uses_task());

        $task = \core\task\manager::get_scheduled_task(task\scheduled_update::class);
        $this->assertTrue((bool) $task->get_disabled());
    }

    /**
     * Switching automatic updates on enables the task; switching them off disables it again.
     */
    public function test_task_follows_update_mode(): void {
        $this->resetAfterTest();
        set_config('updatemode', 'auto', 'local_autoupdate');
        set_config('trigger', 'task', 'local_autoupdate');
        schedule::sync();
        $task = \core\task\manager::get_scheduled_task(task\scheduled_update::class);
        $this->assertFalse((bool) $task->get_disabled());
        // Marked as customised, so that Moodle keeps it enabled when it resets the plugin's tasks.
        $this->assertTrue((bool) $task->is_customised());

        set_config('updatemode', 'manual', 'local_autoupdate');
        schedule::sync();
        $task = \core\task\manager::get_scheduled_task(task\scheduled_update::class);
        $this->assertTrue((bool) $task->get_disabled());
    }
}
