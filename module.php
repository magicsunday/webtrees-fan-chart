<?php

/**
 * This file is part of the package magicsunday/webtrees-fan-chart.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees;

use Composer\Autoload\ClassLoader;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Webtrees;
use MagicSunday\Webtrees\FanChart\Module;
use Throwable;

use function array_column;
use function in_array;
use function is_array;
use function version_compare;

// This version needs webtrees 2.3. Its code would fail on older webtrees versions, so there it
// stays switched off and tells administrators which version to install instead.
if (version_compare(Webtrees::VERSION, '2.3.0-dev', '<')) {
    try {
        if (Auth::isAdmin()) {
            $message = 'Fan chart (webtrees-fan-chart): this version needs webtrees 2.3 and has been switched off. For webtrees ' . Webtrees::VERSION . ', please install a release for webtrees 2.2.';
            $pending = Session::get('flash_messages');

            if (!is_array($pending) || !in_array($message, array_column($pending, 'text'), true)) {
                FlashMessages::addMessage($message, 'warning');
            }
        }
    } catch (Throwable) {
        // No session, e.g. on the command line.
    }

    return null;
}

// Register our required namespaces
$loader = new ClassLoader();
$loader->addPsr4('MagicSunday\\Webtrees\\ModuleBase\\', __DIR__ . '/vendor/magicsunday/webtrees-module-base/src');
$loader->addPsr4('MagicSunday\\Webtrees\\FanChart\\', __DIR__ . '/src');
$loader->register();

// Create and return an instance of the module
return Registry::container()->get(Module::class);
