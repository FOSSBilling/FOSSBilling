<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use FOSSBilling\Core\Update\RuntimeLock;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

$args = array_slice($argv, 1);
if ($args !== [] && $args !== ['--allow-standalone']) {
    fwrite(STDERR, "Usage: php core/Update/provision-lock.php [--allow-standalone]\n");

    exit(1);
}

require_once __DIR__ . '/RuntimeLock.php';

try {
    $filename = RuntimeLock::provisionForDeployment(dirname(__DIR__, 2), $args !== []);
    fwrite(STDOUT, "Using $filename for the bootstrap lock.\n");
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);

    exit(1);
}
