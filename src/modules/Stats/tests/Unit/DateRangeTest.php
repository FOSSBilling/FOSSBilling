<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Box\Mod\Stats\Service;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

use function Tests\Helpers\container;

beforeEach(function (): void {
    $this->originalClock = Clock::get();
    $this->originalTimezone = date_default_timezone_get();
    date_default_timezone_set('UTC');
    Clock::set(new MockClock('2026-12-15 14:30:00 UTC'));
});

afterEach(function (): void {
    Clock::set($this->originalClock);
    date_default_timezone_set($this->originalTimezone);
});

function dateRangeConnection(): Connection
{
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach (['client', 'support_ticket'] as $table) {
        $connection->executeStatement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, created_at TEXT)");
    }
    $connection->executeStatement('CREATE TABLE client_order (id INTEGER PRIMARY KEY, created_at TEXT, product_id INTEGER, title TEXT, status TEXT)');
    $connection->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, created_at TEXT, paid_at TEXT, issued INTEGER DEFAULT 1, status TEXT, base_income REAL DEFAULT 0, base_refund REAL DEFAULT 0, base_refund_tax REAL DEFAULT 0, refund REAL, currency_rate REAL DEFAULT 1, credit_note_for_invoice_id INTEGER)');
    $connection->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, price REAL, quantity INTEGER)');

    return $connection;
}

function dateRangeService(Connection $connection): Service
{
    $di = container();
    $di['em']->shouldReceive('getConnection')->andReturn($connection);
    $service = new Service();
    $service->setDi($di);

    return $service;
}

/** @param list<string> $dates */
function dateRangeInsert(Connection $connection, string $table, array $dates): void
{
    foreach ($dates as $date) {
        $connection->insert($table, ['created_at' => $date]);
    }
}

/**
 * Series keyed by calendar day. A repeated day would be hidden by the keys, so it is rejected.
 *
 * @param array<int, array{0:int, 1:int|float}> $series
 *
 * @return array<string, int|float>
 */
function dateRangeByDay(array $series): array
{
    $days = [];
    foreach ($series as [$milliseconds, $value]) {
        $day = date('Y-m-d', intdiv($milliseconds, 1000));
        expect($days)->not->toHaveKey($day);
        $days[$day] = $value;
    }

    return $days;
}

test('table stats include the first and last day and fill empty days with zero', function (string $table): void {
    $connection = dateRangeConnection();
    dateRangeInsert($connection, $table, [
        '2026-11-30 23:59:59', // outside
        '2026-12-01 00:00:00',
        '2026-12-03 12:00:00',
        '2026-12-03 18:00:00',
        '2026-12-05 00:00:00',
        '2026-12-05 12:00:00',
        '2026-12-05 23:59:59',
        '2026-12-06 00:00:00', // outside
    ]);

    $series = dateRangeService($connection)->getTableStats($table, ['date_from' => '2026-12-01', 'date_to' => '2026-12-05']);

    // 1796083200 is 2026-12-01 00:00 UTC; each day adds 86400 seconds.
    expect($series)->toBe([
        [1796083200000, 1],
        [1796169600000, 0],
        [1796256000000, 2],
        [1796342400000, 0],
        [1796428800000, 3],
    ]);
})->with(['client', 'client_order', 'invoice', 'support_ticket']);

test('a single-day range returns that whole day', function (): void {
    $connection = dateRangeConnection();
    dateRangeInsert($connection, 'client', ['2026-12-02 23:59:59', '2026-12-03 00:00:00', '2026-12-03 23:59:59', '2026-12-04 00:00:00']);

    $series = dateRangeService($connection)->getTableStats('client', ['date_from' => '2026-12-03', 'date_to' => '2026-12-03']);

    expect(dateRangeByDay($series))->toBe(['2026-12-03' => 2]);
});

test('ranges cross month and year ends', function (string $from, string $to, array $rows, array $expected): void {
    $connection = dateRangeConnection();
    dateRangeInsert($connection, 'client', $rows);

    $series = dateRangeService($connection)->getTableStats('client', ['date_from' => $from, 'date_to' => $to]);

    expect(dateRangeByDay($series))->toBe($expected);
})->with([
    'year end' => ['2025-12-30', '2026-01-02', ['2025-12-30 08:00:00', '2025-12-31 23:59:59', '2026-01-01 00:00:00', '2026-01-02 22:00:00'], ['2025-12-30' => 1, '2025-12-31' => 1, '2026-01-01' => 1, '2026-01-02' => 1]],
    'leap February' => ['2028-02-28', '2028-03-01', ['2028-02-29 12:00:00', '2028-03-01 12:00:00'], ['2028-02-28' => 0, '2028-02-29' => 1, '2028-03-01' => 1]],
    'common February' => ['2026-02-28', '2026-03-01', ['2026-02-28 12:00:00', '2026-03-01 12:00:00'], ['2026-02-28' => 1, '2026-03-01' => 1]],
]);

test('income and refunds reconcile to the invoices in the range', function (): void {
    $connection = dateRangeConnection();
    foreach ([
        // date, status, income, refund
        ['2026-11-30 23:59:59', 'paid', 1000.0, 0.0], // outside
        ['2026-12-01 00:00:00', 'paid', 100.0, 5.0],
        ['2026-12-01 09:00:00', 'refunded', 40.0, 15.5],
        ['2026-12-03 12:00:00', 'paid', 50.0, 20.0],
        ['2026-12-05 23:59:59', 'refunded', 70.25, 10.0],
        ['2026-12-06 00:00:00', 'refunded', 2000.0, 500.0], // outside
    ] as [$date, $status, $income, $refund]) {
        $connection->insert('invoice', ['created_at' => $date, 'paid_at' => $date, 'status' => $status, 'base_income' => $income, 'base_refund' => $refund, 'refund' => $refund]);
    }
    $service = dateRangeService($connection);
    $range = ['date_from' => '2026-12-01', 'date_to' => '2026-12-05'];

    // 1 December: 100 - 5 + 40 - 15.5. 3 December: 50 - 20. 5 December: 70.25 - 10.
    expect(dateRangeByDay($service->getIncome($range)))->toBe(['2026-12-01' => 119.5, '2026-12-02' => 0.0, '2026-12-03' => 30.0, '2026-12-04' => 0.0, '2026-12-05' => 60.25])
        ->and(dateRangeByDay($service->getRefunds($range)))->toBe(['2026-12-01' => 20.5, '2026-12-02' => 0.0, '2026-12-03' => 20.0, '2026-12-04' => 0.0, '2026-12-05' => 10.0]);
});

test('product sales count the whole last day and nothing after it', function (): void {
    $connection = dateRangeConnection();
    foreach ([
        ['2026-11-30 23:59:59', 1, 'Hosting'], // outside
        ['2026-12-01 00:00:00', 1, 'Hosting'],
        ['2026-12-05 12:00:00', 1, 'Hosting'],
        ['2026-12-05 23:59:59', 2, 'Domain'],
        ['2026-12-06 00:00:00', 2, 'Domain'], // outside
    ] as [$date, $product, $title]) {
        $connection->insert('client_order', ['created_at' => $date, 'product_id' => $product, 'title' => $title, 'status' => 'active']);
    }

    $sales = dateRangeService($connection)->getProductSales(['date_from' => '2026-12-01', 'date_to' => '2026-12-05']);

    expect($sales)->toEqual(['Hosting' => 2, 'Domain' => 1]);
});

test('product sales groups by product and title so the select list is valid on strict GROUP BY platforms', function (): void {
    $connection = dateRangeConnection();
    foreach ([
        ['2026-12-02 10:00:00', 1, 'Hosting'],
        ['2026-12-03 10:00:00', 1, 'Hosting'],
        ['2026-12-04 10:00:00', 1, 'Hosting Renamed'],
    ] as [$date, $product, $title]) {
        $connection->insert('client_order', ['created_at' => $date, 'product_id' => $product, 'title' => $title, 'status' => 'active']);
    }

    $sales = dateRangeService($connection)->getProductSales(['date_from' => '2026-12-01', 'date_to' => '2026-12-05']);

    expect($sales)->toHaveCount(2)
        ->and($sales['Hosting'])->toEqual(2)
        ->and($sales['Hosting Renamed'])->toEqual(1);
});

test('product summary groups by the product so the select list is valid on strict GROUP BY platforms', function (): void {
    $connection = dateRangeConnection();
    $connection->executeStatement('CREATE TABLE product (id INTEGER PRIMARY KEY, title TEXT)');
    foreach ([[1, 'Hosting'], [2, 'Domain'], [3, 'Empty']] as [$id, $title]) {
        $connection->insert('product', ['id' => $id, 'title' => $title]);
    }
    foreach ([
        [1, 'active'],
        [1, 'active'],
        [1, 'cancelled'],
        [2, 'active'],
    ] as [$product, $status]) {
        $connection->insert('client_order', ['created_at' => '2026-12-02 10:00:00', 'product_id' => $product, 'title' => 'ignored', 'status' => $status]);
    }

    $rows = dateRangeService($connection)->getProductSummary([]);
    $ordersByTitle = array_column($rows, 'orders', 'title');

    expect($rows)->toHaveCount(2)
        ->and($ordersByTitle['Hosting'])->toEqual(2)
        ->and($ordersByTitle['Domain'])->toEqual(1);
});

test('the default range runs from one month ago through today', function (array $data): void {
    $connection = dateRangeConnection();
    dateRangeInsert($connection, 'client', [
        '2026-11-14 23:59:59', // outside
        '2026-11-15 00:00:00',
        '2026-11-16 10:00:00',
        '2026-12-15 23:59:59',
        '2026-12-16 00:00:00', // outside
    ]);

    $series = dateRangeService($connection)->getTableStats('client', $data);

    // 15 November through 15 December is 31 days. Points keep the time of day, 14:30 UTC.
    expect($series)->toHaveCount(31)
        ->and($series[0])->toBe([1794753000000, 1])
        ->and($series[1])->toBe([1794839400000, 1])
        ->and($series[30])->toBe([1797345000000, 1])
        ->and(array_sum(array_column($series, 1)))->toBe(3);
})->with(['no filter' => [[]], 'blank filters' => [['date_from' => '', 'date_to' => '']]]);

test('a start date alone runs through today', function (): void {
    $service = dateRangeService(dateRangeConnection());
    $range = ['date_from' => '2026-12-13', 'date_to' => ''];

    expect(dateRangeByDay($service->getTableStats('client', $range)))->toBe(['2026-12-13' => 0, '2026-12-14' => 0, '2026-12-15' => 0])
        ->and(dateRangeByDay($service->getIncome($range)))->toBe(['2026-12-13' => 0.0, '2026-12-14' => 0.0, '2026-12-15' => 0.0]);
});

test('a reversed range is empty', function (): void {
    $connection = dateRangeConnection();
    dateRangeInsert($connection, 'client', ['2026-12-01 12:00:00', '2026-12-05 12:00:00']);

    expect(dateRangeService($connection)->getTableStats('client', ['date_from' => '2026-12-05', 'date_to' => '2026-12-01']))->toBe([]);
});

test('a time of day in the end date still covers that day', function (): void {
    $connection = dateRangeConnection();
    dateRangeInsert($connection, 'client', ['2026-12-01 08:00:00', '2026-12-02 23:00:00', '2026-12-03 00:00:00']);

    $series = dateRangeService($connection)->getTableStats('client', ['date_from' => '2026-12-01 10:00', 'date_to' => '2026-12-02 09:00']);

    expect(dateRangeByDay($series))->toBe(['2026-12-01' => 1, '2026-12-02' => 1]);
});

test('each calendar day appears once across clock changes', function (string $timezone, string $from, string $to, array $days): void {
    date_default_timezone_set($timezone);
    $connection = dateRangeConnection();
    foreach ($days as $day) {
        dateRangeInsert($connection, 'client', ["{$day} 12:00:00"]);
    }

    $service = dateRangeService($connection);
    $range = ['date_from' => $from, 'date_to' => $to];

    expect(dateRangeByDay($service->getTableStats('client', $range)))->toBe(array_fill_keys($days, 1))
        ->and(dateRangeByDay($service->getIncome($range)))->toBe(array_fill_keys($days, 0.0));
})->with([
    '23-hour day' => ['America/New_York', '2026-03-07', '2026-03-09', ['2026-03-07', '2026-03-08', '2026-03-09']],
    '25-hour day' => ['America/New_York', '2026-10-31', '2026-11-02', ['2026-10-31', '2026-11-01', '2026-11-02']],
    // Clocks jump from 00:00 to 01:00 on 6 September, so that day has no midnight.
    'no midnight inside the range' => ['America/Santiago', '2026-09-05', '2026-09-07', ['2026-09-05', '2026-09-06', '2026-09-07']],
    'no midnight on the first day' => ['America/Santiago', '2026-09-06', '2026-09-07', ['2026-09-06', '2026-09-07']],
    'no midnight on the last day' => ['America/Santiago', '2026-09-05', '2026-09-06', ['2026-09-05', '2026-09-06']],
]);
