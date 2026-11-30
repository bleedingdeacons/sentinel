<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Sentinel\Admin\SettingsPage;
use Sentinel\Admin\StatusDashboard;
use Sentinel\Tests\AdminTestCase;

/**
 * Covers the StatusDashboard's UNITY_KILL-engaged render branches, which need
 * the real constant defined and therefore run in an isolated process.
 */
#[CoversClass(\Sentinel\Admin\StatusDashboard::class)]
final class StatusDashboardKilledTest extends AdminTestCase
{
    private function monitor(string $mandatory, string $optional = ''): void
    {
        $this->setOption(SettingsPage::OPTION_MANDATORY_PLUGINS, $mandatory);
        $this->setOption(SettingsPage::OPTION_OPTIONAL_PLUGINS, $optional);
    }

    #[PreserveGlobalState(false)]
    #[Test]
    #[RunInSeparateProcess]
    public function render_flags_the_kill_switch_and_stands_down_dependents(): void
    {
        define('UNITY_KILL', true);

        // Unity plus a dependent, both installed and "active" per WordPress.
        $this->makePlugin('unity/unity.php', '2026-07-23');
        $this->makePlugin('scrutiny/scrutiny.php', '2026-07-22');
        $this->activePlugins = ['unity/unity.php', 'scrutiny/scrutiny.php'];
        $this->monitor("unity/unity.php|Unity\nscrutiny/scrutiny.php|Scrutiny");

        $html = $this->capture([StatusDashboard::class, 'render']);

        // Overall health reflects the kill switch.
        $this->assertStringContainsString('Kill Switch', $html);
        // The dependent is shown as unavailable rather than active.
        $this->assertStringContainsString('Unavailable', $html);
        // The alert help block explains the situation.
        $this->assertStringContainsString('Unity is disabled', $html);
    }

    /**
     * Promises reads every one of its tools' data through Unity and boots from
     * `unity/loaded`, so a kill switch leaves it installed, active and unable
     * to answer a single request. It has to be stood down with the rest.
     */
    #[PreserveGlobalState(false)]
    #[Test]
    #[RunInSeparateProcess]
    public function render_stands_promises_down_with_the_other_unity_dependents(): void
    {
        define('UNITY_KILL', true);

        $this->makePlugin('unity/unity.php', '2026-08-16');
        $this->makePlugin('promises/promises.php', '2026-08-16');
        $this->activePlugins = ['unity/unity.php', 'promises/promises.php'];
        $this->monitor("unity/unity.php|Unity", "promises/promises.php|Promises");

        $html = $this->capture([StatusDashboard::class, 'render']);

        $this->assertStringContainsString('Promises', $html);
        $this->assertStringContainsString('Unavailable', $html);
    }

    /**
     * Fellowship registers into Unity's container and boots from
     * `unity/loaded`, so a kill switch leaves it installed, active, and
     * unable to answer a handset. It has to be stood down with the rest.
     *
     * Worth its own test rather than trusting the list: Fellowship is the
     * server half of Link, and the failure it would otherwise hide is the
     * quiet one — a phone that goes on polling and collects nothing,
     * reporting no error of its own.
     */
    #[PreserveGlobalState(false)]
    #[Test]
    #[RunInSeparateProcess]
    public function render_stands_fellowship_down_with_the_other_unity_dependents(): void
    {
        define('UNITY_KILL', true);

        $this->makePlugin('unity/unity.php', '2026-09-10');
        $this->makePlugin('fellowship/fellowship.php', '2026-09-10');
        $this->activePlugins = ['unity/unity.php', 'fellowship/fellowship.php'];
        $this->monitor("unity/unity.php|Unity", "fellowship/fellowship.php|Fellowship");

        $html = $this->capture([StatusDashboard::class, 'render']);

        $this->assertStringContainsString('Fellowship', $html);
        $this->assertStringContainsString('Unavailable', $html);
    }

    /**
     * Confur boots from `unity/loaded` and reads its groups from Unity's
     * GroupRepository, so a kill switch leaves it active but with no status
     * page, no registrations and no answer saves. It is stood down with the
     * rest.
     */
    #[PreserveGlobalState(false)]
    #[Test]
    #[RunInSeparateProcess]
    public function render_stands_confur_down_with_the_other_unity_dependents(): void
    {
        define('UNITY_KILL', true);

        $this->makePlugin('unity/unity.php', '2026-11-30');
        $this->makePlugin('confur/confur.php', '2026-11-30');
        $this->activePlugins = ['unity/unity.php', 'confur/confur.php'];
        $this->monitor("unity/unity.php|Unity", "confur/confur.php|Confur");

        $html = $this->capture([StatusDashboard::class, 'render']);

        $this->assertStringContainsString('Confur', $html);
        $this->assertStringContainsString('Unavailable', $html);
    }
}
