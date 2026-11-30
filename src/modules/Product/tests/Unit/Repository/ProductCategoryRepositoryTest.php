<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\ProductCategory;
use Box\Mod\Product\Repository\ProductCategoryRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

function productCategoryRepositoryCreateEntityManager(): EntityManager
{
    $config = ORMSetup::createAttributeMetadataConfig(
        paths: [dirname(__DIR__, 3) . '/Entity'],
        isDevMode: true,
    );
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('FOSSBillingTestProxies');

    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

    return new EntityManager($connection, $config);
}

function productCategoryRepositoryCreateRepository(?EntityManager $entityManager = null): ProductCategoryRepository
{
    $entityManager ??= productCategoryRepositoryCreateEntityManager();

    return new ProductCategoryRepository($entityManager, $entityManager->getClassMetadata(ProductCategory::class));
}

test('enabled visible category query avoids a joined product paginator root', function (): void {
    $queryBuilder = productCategoryRepositoryCreateRepository()->getEnabledVisibleSearchQueryBuilder();
    $dql = $queryBuilder->getDQL();

    expect($queryBuilder->getDQLPart('join'))->toBe([]);
    expect($dql)
        ->toContain(sprintf('EXISTS(SELECT 1 FROM %s p', Product::class))
        ->toContain(sprintf('(SELECT MAX(priorityProduct.priority) FROM %s priorityProduct', Product::class))
        ->toContain('c.priority')
        ->not->toContain('GROUP BY');

    $parameters = $queryBuilder->getParameters()->toArray();
    $parameterMap = [];
    foreach ($parameters as $parameter) {
        $parameterMap[(string) $parameter->getName()] = $parameter->getValue();
    }

    expect($parameters)->toHaveCount(3);
    expect($parameterMap)->toHaveKeys(['status', 'hidden', 'isAddon']);
    expect($parameterMap['status'])->toBe('enabled');
    expect($parameterMap['hidden'])->toBeFalse();
    expect($parameterMap['isAddon'])->toBeFalse();

    expect($queryBuilder->getQuery()->getSQL())
        ->toBeString()
        ->not->toBeEmpty();
});

test('enabled visible category pairs exclude categories without a visible product', function (): void {
    $entityManager = productCategoryRepositoryCreateEntityManager();
    (new SchemaTool($entityManager))->createSchema([
        $entityManager->getClassMetadata(ProductCategory::class),
        $entityManager->getClassMetadata(Product::class),
    ]);

    $visible = (new ProductCategory())->setTitle('Visible')->setPriority(1);
    $empty = (new ProductCategory())->setTitle('Empty')->setPriority(2);
    $hiddenOnly = (new ProductCategory())->setTitle('Hidden only')->setPriority(3);
    $disabledOnly = (new ProductCategory())->setTitle('Disabled only')->setPriority(4);
    $addonOnly = (new ProductCategory())->setTitle('Addon only')->setPriority(5);

    foreach ([$visible, $empty, $hiddenOnly, $disabledOnly, $addonOnly] as $category) {
        $entityManager->persist($category);
    }

    $entityManager->persist((new Product())->setTitle('Shown')->setProductCategory($visible));
    $entityManager->persist((new Product())->setTitle('Hidden')->setProductCategory($hiddenOnly)->setHidden(true));
    $entityManager->persist((new Product())->setTitle('Disabled')->setProductCategory($disabledOnly)->setStatus('disabled'));
    $entityManager->persist((new Product())->setTitle('Addon')->setProductCategory($addonOnly)->setIsAddon(true));
    $entityManager->flush();

    $visibleId = (int) $visible->getId();
    $repository = productCategoryRepositoryCreateRepository($entityManager);
    expect($repository->getEnabledVisiblePairs())->toBe([$visibleId => 'Visible']);
    expect($repository->getPairs())->toHaveCount(5);
});
