<?php

declare(strict_types=1);

namespace Tests\Support\Extension;

use Codeception\Event\SuiteEvent;
use Codeception\Events;
use Codeception\Exception\ExtensionException;
use Codeception\Extension;
use Symfony\Component\Process\Process;

/**
 * Builds tests/Support/Data/dump.sql from a clean install before the suite, so the dump
 * always matches the WordPress and WooCommerce versions installed rather than a
 * committed one, which a new WordPress release would leave behind.
 *
 * On MODULE_INIT below the Symlinker's priority: after the plugins are linked in, and
 * before WPDb opens the database the build replaces or reads the dump it loads.
 */
class DumpBuilder extends Extension
{
    public static array $events = [
        Events::MODULE_INIT => ['build', -10],
    ];

    public function build(SuiteEvent $event): void
    {
        if (($event->getSettings()['suite'] ?? '') !== 'EndToEnd') {
            return;
        }

        $this->writeln('DumpBuilder: building tests/Support/Data/dump.sql from a clean install ...');

        $process = new Process(['bash', 'tests/_support_scripts/build-dump.sh'], codecept_root_dir());
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new ExtensionException(
                $this,
                "Building the dump failed:\n" . $process->getOutput() . $process->getErrorOutput()
            );
        }
    }
}
