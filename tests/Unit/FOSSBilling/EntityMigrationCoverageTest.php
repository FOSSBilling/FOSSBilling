<?php

declare(strict_types=1);

/*
 * Guards against a repeat of https://github.com/FOSSBilling/FOSSBilling/issues/4392:
 * an entity column merged without a MySQL migration, so existing installs crash
 * with "Unknown column ..." until the ambient schema sync happens to heal them.
 *
 * For columns added since the snapshot, the test requires a table-specific
 * CREATE TABLE or ADD COLUMN operation in the update patches. Tables covered
 * by dedicated portable schema setup tests can use that path on MySQL as well.
 *
 * After adding the migration, regenerate the snapshot:
 * UPDATE_SNAPSHOT=1 ./src/vendor/bin/pest --test-directory ../tests --configuration phpunit.xml.dist tests/Unit/FOSSBilling/EntityMigrationCoverageTest.php
 */

use Doctrine\ORM\Mapping as ORM;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Jobs\JobQueue;
use Symfony\Component\Filesystem\Path;

function entityMigrationCoverageSnapshotPath(): string
{
    return Path::join(PATH_TESTS, 'Fixtures', 'entity-columns.snapshot.json');
}

/**
 * Every mapped `table.column`, sorted. Join columns of associations are
 * included: they are real database columns too (e.g. `gateway_id`).
 *
 * @return list<string>
 */
function entityMigrationCoverageCurrentColumns(): array
{
    $connection = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $entityManager = EntityManagerFactory::create($connection);

    $columns = [];
    foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
        $table = $metadata->getTableName();
        foreach ($metadata->fieldMappings as $fieldMapping) {
            $columns[] = $table . '.' . $fieldMapping->columnName;
        }
        foreach ($metadata->associationMappings as $associationMapping) {
            if (!$associationMapping instanceof ORM\ToOneAssociationMapping) {
                continue;
            }
            foreach ($associationMapping->joinColumns as $joinColumn) {
                $columns[] = $table . '.' . $joinColumn->name;
            }
        }
    }

    $columns = array_values(array_unique($columns));
    sort($columns);

    return $columns;
}

function entityMigrationCoverageHasTableColumnMigration(string $patcher, string $table, string $column): bool
{
    $sqlLiterals = [];
    foreach (token_get_all($patcher) as $token) {
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }

        $sqlLiterals[] = substr($token[1], 1, -1);
    }

    $tablePattern = '`?' . preg_quote($table, '/') . '`?';
    $columnPattern = '`?' . preg_quote($column, '/') . '`?(?=[^\w]|$)';
    $columnDefinitionPattern = '(?:^|[,\s(])' . $columnPattern . '\s+[a-z]+\b';

    foreach ($sqlLiterals as $sql) {
        preg_match_all('/\bALTER\s+TABLE\s+' . $tablePattern . '\s+(.*?)(?:;|$)/is', $sql, $alterStatements);
        foreach ($alterStatements[1] as $statement) {
            if (preg_match('/\bADD\s+(?:COLUMN\s+)?' . $columnPattern . '/i', $statement)) {
                return true;
            }
        }

        preg_match_all(
            '/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $tablePattern . '\s*\((.*?)(?:;|$)/is',
            $sql,
            $createStatements
        );
        foreach ($createStatements[1] as $statement) {
            if (preg_match('/' . $columnDefinitionPattern . '/i', $statement)) {
                return true;
            }
        }
    }

    return false;
}

test('new entity columns have MySQL upgrade coverage', function (): void {
    $current = entityMigrationCoverageCurrentColumns();
    expect($current)->not->toBe([]);

    $snapshotPath = entityMigrationCoverageSnapshotPath();
    expect(file_exists($snapshotPath))->toBeTrue('Entity column snapshot is missing - restore a reviewed baseline before regenerating it.');

    $previous = json_decode((string) file_get_contents($snapshotPath), true);
    expect($previous)->toBeArray();

    $added = array_values(array_diff($current, $previous));
    if ($added !== []) {
        // Hand-written MySQL migrations live in Patcher.php and the PatchNNN
        // classes now; concatenate them so the literal scan below sees both.
        $patchSources = [Path::join(PATH_ROOT, 'core', 'Update', 'Patcher.php'), ...glob(Path::join(PATH_ROOT, 'core', 'Update', 'Patch', 'Patch*.php')) ?: []];
        $patcher = '';
        foreach ($patchSources as $patchSource) {
            $patcher .= file_get_contents($patchSource) . "\n";
        }
        $uncovered = array_values(array_filter(
            $added,
            static function (string $tableColumn) use ($patcher): bool {
                [$table, $column] = explode('.', $tableColumn, 2);

                // Quarantine storage, the migration journal, the job queue, and
                // optional Affiliate module tables (created on module activation via
                // SchemaSynchronizer::syncEntities()) have tested portable schema setup.
                // Servicehosting's provider target is covered by an upgrade test through the portable patcher.
                return !in_array($table, [
                    'json_migration_record',
                    'json_quarantine',
                    JobQueue::TABLE,
                    'mod_affiliate',
                    'mod_affiliate_click',
                    'mod_affiliate_commission',
                    'mod_affiliate_payout',
                    'mod_affiliate_referral',
                ], true)
                    && $tableColumn !== 'service_hosting.provisioning_target'
                    && $tableColumn !== 'service_hosting.provisioning_identity'
                    && !entityMigrationCoverageHasTableColumnMigration($patcher, $table, $column);
            }
        ));

        expect($uncovered)->toBe(
            [],
            'New entity columns without a MySQL migration in the update patches: ' . implode(', ', $uncovered)
            . ' - add a guarded patch (see Patch119/Patch120) and bump last_patch in content.sql, then regenerate the snapshot.'
        );
    }

    if (getenv('UPDATE_SNAPSHOT')) {
        file_put_contents($snapshotPath, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        expect(true)->toBeTrue();

        return;
    }

    $removed = array_values(array_diff($previous, $current));
    expect($current)->toBe(
        $previous,
        'Entity columns changed (added: ' . implode(', ', $added) . '; removed: ' . implode(', ', $removed)
        . ') - regenerate the snapshot with UPDATE_SNAPSHOT=1 after covering additions with a migration.'
    );
});

test('entity migration coverage only accepts schema operations for the matching table', function (): void {
    $fixture = (string) file_get_contents(Path::join(PATH_TESTS, 'Fixtures', 'entity-migration-patcher-cross-table.php'));

    expect(entityMigrationCoverageHasTableColumnMigration($fixture, 'invoice', 'replacement_id'))->toBeFalse()
        ->and(entityMigrationCoverageHasTableColumnMigration($fixture, 'credit_note', 'replacement_id'))->toBeTrue()
        ->and(entityMigrationCoverageHasTableColumnMigration($fixture, 'new_entity', 'replacement_id'))->toBeTrue();
});
