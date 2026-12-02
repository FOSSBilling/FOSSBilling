<?php

declare(strict_types=1);

putenv('APP_ENV=test');
define('PATH_TEST_RUNTIME', $argv[1]);

require __DIR__ . '/../../src/load.php';
