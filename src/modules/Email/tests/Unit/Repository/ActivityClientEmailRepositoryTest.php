<?php

declare(strict_types=1);

use Box\Mod\Email\Repository\ActivityClientEmailRepository;
use Doctrine\ORM\QueryBuilder;

test('get search query builder excludes the attachment blob from the select', function (): void {
    $selectCalls = [];

    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('select')->once()->andReturnUsing(function (string $select) use (&$selectCalls, $queryBuilder) {
        $selectCalls[] = $select;

        return $queryBuilder;
    });
    $queryBuilder->shouldReceive('orderBy')->with('e.id', SortDirection::Descending)->once()->andReturn($queryBuilder);

    $repository = Mockery::mock(ActivityClientEmailRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('e')->once()->andReturn($queryBuilder);

    $result = $repository->getSearchQueryBuilder([]);

    expect($result)->toBe($queryBuilder);
    expect($selectCalls)->toHaveCount(1);
    expect($selectCalls[0])->toContain('attachmentName');
    expect($selectCalls[0])->toContain('attachmentMime');
    expect($selectCalls[0])->not->toContain('attachmentContent');
});

test('sorts email search query', function (array $data, string $expectedOrder, SortDirection $expectedDirection, ?SortDirection $expectedTieBreakerDirection): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('select')->once()->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('orderBy')->once()->with($expectedOrder, $expectedDirection)->andReturn($queryBuilder);
    if ($expectedTieBreakerDirection !== null) {
        $queryBuilder->shouldReceive('addOrderBy')->once()->with('e.id', $expectedTieBreakerDirection)->andReturn($queryBuilder);
    } else {
        $queryBuilder->shouldReceive('addOrderBy')->never();
    }

    $repository = Mockery::mock(ActivityClientEmailRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('e')->once()->andReturn($queryBuilder);

    expect($repository->getSearchQueryBuilder($data))->toBe($queryBuilder);
})->with([
    'sender descending' => [['sort' => 'sender', 'direction' => 'DESC'], 'e.sender', SortDirection::Descending, SortDirection::Descending],
    'recipient' => [['sort' => 'recipient'], 'e.recipients', SortDirection::Ascending, SortDirection::Ascending],
    'subject' => [['sort' => 'subject', 'direction' => 'desc'], 'e.subject', SortDirection::Descending, SortDirection::Descending],
    'created at' => [['sort' => 'created_at'], 'e.createdAt', SortDirection::Ascending, SortDirection::Ascending],
    'updated at' => [['sort' => 'updated_at', 'direction' => 'DESC'], 'e.updatedAt', SortDirection::Descending, SortDirection::Descending],
    'id' => [['sort' => 'id'], 'e.id', SortDirection::Ascending, null],
    'invalid sort falls back to default' => [['sort' => 'e.subject; DROP TABLE activity_client_email'], 'e.id', SortDirection::Descending, null],
    'invalid direction falls back to ascending' => [['sort' => 'subject', 'direction' => 'sideways'], 'e.subject', SortDirection::Ascending, SortDirection::Ascending],
]);

/**
 * A query builder that records the conditions and parameters the repository adds.
 *
 * @return array{0: ActivityClientEmailRepository, 1: ArrayObject<int, string>, 2: ArrayObject<string, mixed>}
 */
function activityClientEmailRepositoryRecordingFilters(): array
{
    $where = new ArrayObject();
    $parameters = new ArrayObject();

    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('select')->andReturn($queryBuilder);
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

    $repository = Mockery::mock(ActivityClientEmailRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('e')->andReturn($queryBuilder);

    return [$repository, $where, $parameters];
}

test('applies every filter the email history search sends', function (): void {
    [$repository, $where, $parameters] = activityClientEmailRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder([
        'id' => '42',
        'client_id' => '7',
        'sender' => ' sender@example.com ',
        'recipient' => 'client@example.com',
        'subject' => 'Invoice',
        'search' => 'overdue',
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-03',
    ]);

    expect($where->getArrayCopy())->toBe([
        'e.id = :id',
        'e.clientId = :client_id',
        'e.sender LIKE :sender ESCAPE \'!\'',
        'e.recipients LIKE :recipient ESCAPE \'!\'',
        'e.subject LIKE :subject ESCAPE \'!\'',
        '(e.subject LIKE :search ESCAPE \'!\' OR e.sender LIKE :search ESCAPE \'!\' OR e.recipients LIKE :search ESCAPE \'!\' OR e.contentText LIKE :search ESCAPE \'!\' OR e.contentHtml LIKE :search ESCAPE \'!\')',
        'e.createdAt >= :date_from',
        'e.createdAt <= :date_to',
    ]);
    expect($parameters['id'])->toBe(42);
    expect($parameters['client_id'])->toBe(7);
    expect($parameters['sender'])->toBe('%sender@example.com%');
    expect($parameters['recipient'])->toBe('%client@example.com%');
    expect($parameters['subject'])->toBe('%Invoice%');
    expect($parameters['search'])->toBe('%overdue%');
    expect($parameters['date_from']->format('Y-m-d H:i:s'))->toBe('2026-12-01 00:00:00');
    expect($parameters['date_to']->format('Y-m-d H:i:s'))->toBe('2026-12-03 23:59:59');
});

test('ignores empty and malformed email history filters', function (array $data): void {
    [$repository, $where] = activityClientEmailRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder($data);

    expect($where->getArrayCopy())->toBe([]);
})->with([
    'empty strings' => [['id' => '', 'sender' => '  ', 'recipient' => '', 'subject' => '', 'search' => '', 'date_from' => '', 'date_to' => '']],
    'non-numeric id' => [['id' => 'abc']],
    'zero id' => [['id' => '0']],
    'non-numeric client_id' => [['client_id' => 'abc']],
    'arrays instead of text' => [['sender' => ['a'], 'recipient' => ['b'], 'subject' => ['c'], 'search' => ['d']]],
    'impossible or wrongly formatted dates' => [['date_from' => '2026-02-30', 'date_to' => '03/12/2026']],
]);

test('escapes LIKE wildcards in the email history search', function (): void {
    [$repository, $where, $parameters] = activityClientEmailRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder([
        'sender' => '100%_sender!@example.com',
        'search' => '50% off_sale!',
    ]);

    expect($where->getArrayCopy())->toBe([
        'e.sender LIKE :sender ESCAPE \'!\'',
        '(e.subject LIKE :search ESCAPE \'!\' OR e.sender LIKE :search ESCAPE \'!\' OR e.recipients LIKE :search ESCAPE \'!\' OR e.contentText LIKE :search ESCAPE \'!\' OR e.contentHtml LIKE :search ESCAPE \'!\')',
    ]);
    expect($parameters['sender'])->toBe('%100!%!_sender!!@example.com%');
    expect($parameters['search'])->toBe('%50!% off!_sale!!%');
});
