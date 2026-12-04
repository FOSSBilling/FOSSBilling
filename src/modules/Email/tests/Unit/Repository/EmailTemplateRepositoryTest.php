<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Email\Repository\EmailTemplateRepository;
use Doctrine\ORM\QueryBuilder;

test('get search query builder orders by category by default', function (): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('orderBy')->once()->with('t.category', SortDirection::Ascending)->andReturn($queryBuilder);
    $queryBuilder->shouldReceive('addOrderBy')->once()->with('t.actionCode', SortDirection::Ascending)->andReturn($queryBuilder);

    $repository = Mockery::mock(EmailTemplateRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('t')->once()->andReturn($queryBuilder);

    expect($repository->getSearchQueryBuilder([]))->toBe($queryBuilder);
});

test('sorts email template search query', function (array $data, string $expectedOrder, SortDirection $expectedDirection, ?array $expectedTieBreaker): void {
    $queryBuilder = Mockery::mock(QueryBuilder::class);
    $queryBuilder->shouldReceive('orderBy')->once()->with($expectedOrder, $expectedDirection)->andReturn($queryBuilder);
    if ($expectedTieBreaker !== null) {
        $queryBuilder->shouldReceive('addOrderBy')->once()->with($expectedTieBreaker[0], $expectedTieBreaker[1])->andReturn($queryBuilder);
    } else {
        $queryBuilder->shouldReceive('addOrderBy')->never();
    }

    $repository = Mockery::mock(EmailTemplateRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('t')->once()->andReturn($queryBuilder);

    expect($repository->getSearchQueryBuilder($data))->toBe($queryBuilder);
})->with([
    'code ascending' => [['sort' => 'code'], 't.actionCode', SortDirection::Ascending, ['t.id', SortDirection::Ascending]],
    'code descending' => [['sort' => 'code', 'direction' => 'DESC'], 't.actionCode', SortDirection::Descending, ['t.id', SortDirection::Descending]],
    'category' => [['sort' => 'category'], 't.category', SortDirection::Ascending, ['t.id', SortDirection::Ascending]],
    'subject' => [['sort' => 'subject', 'direction' => 'desc'], 't.subject', SortDirection::Descending, ['t.id', SortDirection::Descending]],
    'enabled' => [['sort' => 'enabled'], 't.enabled', SortDirection::Ascending, ['t.id', SortDirection::Ascending]],
    'id' => [['sort' => 'id'], 't.id', SortDirection::Ascending, null],
    'invalid sort falls back to default' => [['sort' => 't.actionCode; DROP TABLE email_template'], 't.category', SortDirection::Ascending, ['t.actionCode', SortDirection::Ascending]],
    'invalid direction falls back to ascending' => [['sort' => 'code', 'direction' => 'sideways'], 't.actionCode', SortDirection::Ascending, ['t.id', SortDirection::Ascending]],
]);

/**
 * A query builder that records the conditions and parameters the repository adds.
 *
 * @return array{0: EmailTemplateRepository, 1: ArrayObject<int, string>, 2: ArrayObject<string, mixed>}
 */
function emailTemplateRepositoryRecordingFilters(): array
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

    $repository = Mockery::mock(EmailTemplateRepository::class)->makePartial();
    $repository->shouldReceive('createQueryBuilder')->with('t')->andReturn($queryBuilder);

    return [$repository, $where, $parameters];
}

test('applies every filter the email template search sends', function (): void {
    [$repository, $where, $parameters] = emailTemplateRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder([
        'id' => '42',
        'code' => ' mod_client_signup ',
        'category' => 'client',
        'search' => 'welcome',
    ]);

    expect($where->getArrayCopy())->toBe([
        't.id = :id',
        't.actionCode LIKE :code ESCAPE \'!\'',
        'COALESCE(t.category, \'\') LIKE :category ESCAPE \'!\'',
        '(t.actionCode LIKE :search ESCAPE \'!\' OR COALESCE(t.subject, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.content, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.category, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.description, \'\') LIKE :search ESCAPE \'!\')',
    ]);
    expect($parameters['id'])->toBe(42);
    expect($parameters['code'])->toBe('%mod!_client!_signup%');
    expect($parameters['category'])->toBe('%client%');
    expect($parameters['search'])->toBe('%welcome%');
});

test('ignores empty and malformed email template filters', function (array $data): void {
    [$repository, $where] = emailTemplateRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder($data);

    expect($where->getArrayCopy())->toBe([]);
})->with([
    'empty strings' => [['id' => '', 'code' => '  ', 'category' => '', 'search' => '']],
    'non-numeric id' => [['id' => 'abc']],
    'zero id' => [['id' => '0']],
    'arrays instead of text' => [['code' => ['a'], 'category' => ['b'], 'search' => ['c']]],
]);

test('escapes LIKE wildcards in the email template search', function (): void {
    [$repository, $where, $parameters] = emailTemplateRepositoryRecordingFilters();

    $repository->getSearchQueryBuilder([
        'code' => '100%_tpl!',
        'search' => '50% off_sale!',
    ]);

    expect($where->getArrayCopy())->toBe([
        't.actionCode LIKE :code ESCAPE \'!\'',
        '(t.actionCode LIKE :search ESCAPE \'!\' OR COALESCE(t.subject, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.content, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.category, \'\') LIKE :search ESCAPE \'!\' OR COALESCE(t.description, \'\') LIKE :search ESCAPE \'!\')',
    ]);
    expect($parameters['code'])->toBe('%100!%!_tpl!!%');
    expect($parameters['search'])->toBe('%50!% off!_sale!!%');
});
