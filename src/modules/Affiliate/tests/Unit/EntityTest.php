<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Box\Mod\Affiliate\Entity\Affiliate;
use Box\Mod\Affiliate\Entity\AffiliateClick;
use Box\Mod\Affiliate\Entity\AffiliateCommission;
use Box\Mod\Affiliate\Entity\AffiliatePayout;
use Box\Mod\Affiliate\Entity\AffiliateReferral;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use FOSSBilling\Core\Doctrine\ModuleEntityScope;
use FOSSBilling\Core\Doctrine\SchemaSynchronizer;

test('registers affiliate entities as non-eager optional extension tables', function (): void {
    expect(ModuleEntityScope::moduleForEntityClass(Affiliate::class))->toBe('affiliate')
        ->and(ModuleEntityScope::isEagerAtInstall('affiliate'))->toBeFalse()
        ->and(ModuleEntityScope::isEagerNow('affiliate', []))->toBeFalse()
        ->and(ModuleEntityScope::isEagerNow('affiliate', ['affiliate']))->toBeTrue();
});

test('materializes all five affiliate tables portably via SchemaSynchronizer', function (): void {
    $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 2) . '/Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('FOSSBilling\\Core\\Tests\\DoctrineProxies');
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $entityManager = new EntityManager($connection, $config);

    SchemaSynchronizer::syncEntities($entityManager, [
        Affiliate::class,
        AffiliateClick::class,
        AffiliateReferral::class,
        AffiliateCommission::class,
        AffiliatePayout::class,
    ]);

    $tables = $connection->createSchemaManager()->listTableNames();
    expect($tables)->toContain(
        'mod_affiliate',
        'mod_affiliate_click',
        'mod_affiliate_referral',
        'mod_affiliate_commission',
        'mod_affiliate_payout',
    );
});

test('serializes affiliate entities to expected API arrays', function (): void {
    $createdAt = new DateTimeImmutable('2026-06-01 10:00:00');

    $affiliate = (new Affiliate())
        ->setClientId(42)
        ->setCode('partner42')
        ->setStatus(Affiliate::STATUS_ACTIVE)
        ->setCommissionType(Affiliate::COMMISSION_TYPE_PERCENTAGE)
        ->setCommissionValue('15.0000')
        ->setPayoutMethod(Affiliate::PAYOUT_METHOD_CREDIT)
        ->setCreatedAt($createdAt)
        ->setUpdatedAt($createdAt);

    expect($affiliate->toApiArray())->toMatchArray([
        'client_id' => 42,
        'code' => 'partner42',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_value' => 15.0,
        'payout_method' => 'credit',
        'created_at' => '2026-06-01 10:00:00',
    ]);

    $commission = (new AffiliateCommission())
        ->setAffiliateId(1)
        ->setInvoiceId(100)
        ->setInvoiceItemId(200)
        ->setOrderType(AffiliateCommission::ORDER_TYPE_INITIAL)
        ->setInvoiceAmount('50.0000')
        ->setCommissionRate('10.0000')
        ->setAmount('5.0000')
        ->setCurrency('USD')
        ->setStatus(AffiliateCommission::STATUS_APPROVED)
        ->setCreatedAt($createdAt)
        ->setUpdatedAt($createdAt);

    expect($commission->toApiArray())->toMatchArray([
        'affiliate_id' => 1,
        'invoice_id' => 100,
        'invoice_item_id' => 200,
        'amount' => 5.0,
        'currency' => 'USD',
        'status' => 'approved',
    ]);
});
