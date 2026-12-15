<?php

declare(strict_types=1);

use FOSSBilling\Core\Update\Patcher;

try {
    require getcwd() . '/load.php';

    $mode = $argv[1];
    if ($mode === 'probe-empty') {
        if (hasDatabaseTables()) {
            throw new RuntimeException('The bootstrap PDO probe found tables in an empty database.');
        }

        exit(0);
    }
    if (!hasDatabaseTables()) {
        throw new RuntimeException('The bootstrap PDO probe missed the installed database tables.');
    }

    $patcher = new Patcher();
    $patcher->setDi($di);

    if ($mode === 'drift') {
        if (!$patcher->ensureSchemaInSync() || $patcher->ensureSchemaInSync()) {
            throw new RuntimeException('Schema drift repair did not converge.');
        }
    } else {
        $patcher->applyCorePatches(force: true);
        if ($patcher->schemaSyncFailed()) {
            throw new RuntimeException('Portable schema synchronization failed.');
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e . PHP_EOL);
    exit(1);
}
