<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Email\Repository\QueuedEmailRepository;
use Doctrine\ORM\QueryBuilder;

test('get search query builder orders by priority by default', function (): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('orderBy')->once()->with('q.priority', SortDirection::Descending)->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('addOrderBy')->once()->with('q.id', SortDirection::Ascending)->andReturn($queryBuilder);

    $repository = Mockery::mock(QueuedEmailRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('q')->once()->andReturn($queryBuilder);

    expect($repository->getSearchQueryBuilder([]))->toBe($queryBuilder);
});

test('sorts email queue search query', function (array $data, string $expectedOrder, SortDirection $expectedDirection, ?array $expectedTieBreaker): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('orderBy')->once()->with($expectedOrder, $expectedDirection)->andReturn($queryBuilder);
    if ($expectedTieBreaker !== null) {
        $queryBuilder->shouldReceive('addOrderBy')->once()->with($expectedTieBreaker[0], $expectedTieBreaker[1])->andReturn($queryBuilder);
    } else {
        $queryBuilder->shouldReceive('addOrderBy')->never();
    }

    $repository = Mockery::mock(QueuedEmailRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('q')->once()->andReturn($queryBuilder);

    expect($repository->getSearchQueryBuilder($data))->toBe($queryBuilder);
})->with([
    'subject ascending' => [['sort' => 'subject'], 'q.subject', SortDirection::Ascending, ['q.id', SortDirection::Ascending]],
    'recipient descending' => [['sort' => 'recipient', 'direction' => 'DESC'], 'q.recipient', SortDirection::Descending, ['q.id', SortDirection::Descending]],
    'status' => [['sort' => 'status'], 'q.status', SortDirection::Ascending, ['q.id', SortDirection::Ascending]],
    'tries' => [['sort' => 'tries', 'direction' => 'desc'], 'q.tries', SortDirection::Descending, ['q.id', SortDirection::Descending]],
    'priority' => [['sort' => 'priority'], 'q.priority', SortDirection::Ascending, ['q.id', SortDirection::Ascending]],
    'created at' => [['sort' => 'created_at'], 'q.createdAt', SortDirection::Ascending, ['q.id', SortDirection::Ascending]],
    'id' => [['sort' => 'id'], 'q.id', SortDirection::Ascending, null],
    'invalid sort falls back to default' => [['sort' => 'q.subject; DROP TABLE mod_email_queue'], 'q.priority', SortDirection::Descending, ['q.id', SortDirection::Ascending]],
    'invalid direction falls back to ascending' => [['sort' => 'subject', 'direction' => 'sideways'], 'q.subject', SortDirection::Ascending, ['q.id', SortDirection::Ascending]],
]);

/**
 * A query builder that records the conditions and parameters the repository adds.
 *
 * @return array{0: QueuedEmailRepository, 1: ArrayObject<int, string>, 2: ArrayObject<string, mixed>}
 */
function queuedEmailRepositoryRecordingFilters(): array
{
    $where = new ArrayObject();
    $parameters = new ArrayObject();

    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('andWhere')->andReturnUsing(function (string $condition) use ($where, $queryBuilder) {
        $where->append($condition);

        return $queryBuilder;
    });
    $queryBuilder->shouldReceive('setParameter')->andReturnUsing(function (string $name, mixed $value) use ($parameters, $queryBuilder) {
        $parameters[$name] = $value;

        return $queryBuilder;
    });
    $queryBuilder->shouldReceive('orderBy')->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('addOrderBy')->andReturn($queryBuilder);

    $repository = Mockery::mock(QueuedEmailRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('q')->andReturn($queryBuilder);

    return [$repository, $where, $parameters];
}

test('applies every filter the email queue search form sends', function (): void {
    [$repository, $where, $parameters] = queuedEmailRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder([
        'id' => '42',
        'status' => 'failed',
        'recipient' => ' client@example.com ',
        'subject' => 'Invoice',
        'tries' => '0',
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-03',
        'client_id' => '7',
    ]);

    expect($where->getArrayCopy())->toBe([
        'q.id = :id',
        'q.status IN (:status)',
        'q.recipient LIKE :recipient ESCAPE \'!\'',
        'q.subject LIKE :subject ESCAPE \'!\'',
        'q.tries = :tries',
        'q.createdAt >= :date_from',
        'q.createdAt <= :date_to',
        'q.clientId = :client_id',
    ]);
    expect($parameters['id'])->toBe(42);
    expect($parameters['status'])->toBe(['failed']);
    expect($parameters['recipient'])->toBe('%client@example.com%');
    expect($parameters['subject'])->toBe('%Invoice%');
    expect($parameters['tries'])->toBe(0);
    expect($parameters['date_from']->format('Y-m-d H:i:s'))->toBe('2026-12-01 00:00:00');
    expect($parameters['date_to']->format('Y-m-d H:i:s'))->toBe('2026-12-03 23:59:59');
    expect($parameters['client_id'])->toBe(7);
});

test('ignores empty and malformed email queue filters', function (array $data): void {
    [$repository, $where] = queuedEmailRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder($data);

    expect($where->getArrayCopy())->toBe([]);
})->with([
    'empty strings' => [['id' => '', 'recipient' => '  ', 'subject' => '', 'tries' => '', 'date_from' => '', 'date_to' => '']],
    'non-numeric id and tries' => [['id' => 'abc', 'tries' => 'two']],
    'zero id' => [['id' => '0']],
    'negative tries' => [['tries' => '-1']],
    'fractional tries' => [['tries' => '1.5']],
    'arrays instead of text' => [['recipient' => ['a'], 'subject' => ['b']]],
    'impossible or wrongly formatted dates' => [['date_from' => '2026-02-30', 'date_to' => '03/12/2026']],
    'unknown status' => [['status' => 'deleted']],
    'non-string status' => [['status' => ['pending']]],
    'non-numeric client_id' => [['client_id' => 'abc']],
    'zero client_id' => [['client_id' => '0']],
    'negative client_id' => [['client_id' => '-3']],
]);

test('the pending status filter includes legacy unsent rows', function (): void {
    [$repository, $where, $parameters] = queuedEmailRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder(['status' => 'pending']);

    expect($where->getArrayCopy())->toBe(['q.status IN (:status)']);
    expect($parameters['status'])->toBe(['pending', 'unsent']);
});

test('escapes LIKE wildcards in the email queue search', function (): void {
    [$repository, $where, $parameters] = queuedEmailRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder([
        'recipient' => '100%_user!@example.com',
        'subject' => '50% off_sale!',
    ]);

    expect($where->getArrayCopy())->toBe([
        'q.recipient LIKE :recipient ESCAPE \'!\'',
        'q.subject LIKE :subject ESCAPE \'!\'',
    ]);
    expect($parameters['recipient'])->toBe('%100!%!_user!!@example.com%');
    expect($parameters['subject'])->toBe('%50!% off!_sale!!%');
});
