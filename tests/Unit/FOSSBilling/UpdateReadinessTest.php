<?php

declare(strict_types=1);

use FOSSBilling\Core\Update\RuntimeLock;
use FOSSBilling\UpdateReadinessCheck;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

beforeEach(function (): void {
    $this->filesystem = new Filesystem();
    $this->directory = Path::join(sys_get_temp_dir(), 'fossbilling-readiness-' . bin2hex(random_bytes(8)));
    $this->root = $this->directory . '/app';
    foreach (['data/cache', 'data/log', 'data/uploads', 'vendor', 'core', 'library', 'modules', 'themes', 'public', 'locale'] as $path) {
        $this->filesystem->mkdir($this->root . '/' . $path);
    }
    $this->filesystem->dumpFile($this->root . '/config.php', '<?php return [];');
});

afterEach(function (): void {
    $this->filesystem->remove($this->directory);
});

test('a writable installation with the legacy lock is ready to update', function (): void {
    $result = (new UpdateReadinessCheck($this->root, $this->root . '/data', $this->root . '/config.php'))->check();

    expect($result)->toBe(['can_update' => true, 'issues' => []]);
});

test('update readiness checks the selected root lock and accepts external data without uploads', function (): void {
    $data = $this->directory . '/external-data';
    $lock = $this->root . '/' . RuntimeLock::ROOT_FILENAME;
    $this->filesystem->mkdir([$data . '/cache', $data . '/log']);
    $this->filesystem->touch($this->root . '/' . RuntimeLock::LOCATION_MARKER);
    $check = new UpdateReadinessCheck($this->root, $data, $this->root . '/config.php');

    $result = $check->check();
    expect($result['can_update'])->toBeFalse()
        ->and($result['issues'])->toHaveCount(1)
        ->and($result['issues'][0]['path'])->toBe($lock);

    $this->filesystem->touch($lock);
    expect($check->check())->toBe(['can_update' => true, 'issues' => []]);
});

test('update readiness allows missing uploads when extraction can create it', function (string $missing): void {
    $data = $this->directory . '/external-data';
    $this->filesystem->mkdir([$data . '/cache', $data . '/log']);
    $this->filesystem->touch($this->root . '/' . RuntimeLock::LOCATION_MARKER);
    $this->filesystem->touch($this->root . '/' . RuntimeLock::ROOT_FILENAME);
    $this->filesystem->remove($this->root . '/' . $missing);

    $check = new UpdateReadinessCheck($this->root, $data, $this->root . '/config.php');

    expect($check->check())->toBe(['can_update' => true, 'issues' => []])
        ->and($this->filesystem->exists($this->root . '/' . $missing))->toBeFalse();
})->with(['uploads directory missing' => ['data/uploads'], 'data directory missing' => ['data']]);
