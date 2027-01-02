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
use Box\Mod\Affiliate\Entity\AffiliateCommission;
use Box\Mod\Affiliate\Entity\AffiliatePayout;
use Box\Mod\Affiliate\Entity\AffiliateReferral;
use Box\Mod\Affiliate\Service;
use Box\Mod\Client\Entity\Client;
use Box\Mod\Currency\Entity\Currency;
use Box\Mod\Extension\Entity\ExtensionMeta;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Order\Entity\Order;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\SchemaInstaller;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Http\CookieQueue;
use Symfony\Component\HttpFoundation\Request;

/**
 * @param array<string, mixed> $configOverrides
 *
 * @return array{service: Service, em: EntityManager, cookieQueue: CookieQueue, request: Request}
 */
function createAffiliateTestEnvironment(array $configOverrides = []): array
{
    $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $em = EntityManagerFactory::create($connection);
    SchemaInstaller::createSchema($em);

    $storedConfig = $configOverrides;
    $request = Request::create('https://billing.example.test/');
    $cookieQueue = new CookieQueue();

    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['request'] = $request;
    $di['cookie_queue'] = $cookieQueue;
    $di['mod_config'] = $di->protect(static fn (string $name): array => $name === 'affiliate' ? $storedConfig : []);

    $urlStub = new class {
        public function link(string $path = '', ?array $query = null): string
        {
            $trimmed = ltrim($path, '/');
            $url = 'https://billing.example.test/' . $trimmed;
            if ($query !== null && $query !== []) {
                $url .= '?' . http_build_query($query);
            }

            return $url;
        }

        public function adminLink(string $path = ''): string
        {
            return 'https://billing.example.test/admin/' . ltrim($path, '/');
        }

        public function get(string $path = ''): string
        {
            return 'https://billing.example.test/' . ltrim($path, '/');
        }
    };
    $di['url'] = $urlStub;

    $extensionServiceStub = new class($storedConfig) {
        /** @var array<string, mixed> */
        private array $cfg;

        /** @param array<string, mixed> $cfg */
        public function __construct(array &$cfg)
        {
            $this->cfg = &$cfg;
        }

        /** @return array<string, mixed> */
        public function getConfig(string $ext): array
        {
            return $this->cfg;
        }

        /** @param array<string, mixed> $data */
        public function setConfig(array $data): bool
        {
            $this->cfg = $data;

            return true;
        }
    };

    $currencyEntity = (new Currency('USD'))
        ->setFormatPattern('${{price}}')
        ->setConversionRate('1.000000')
        ->setIsDefault(true);
    $em->persist($currencyEntity);
    $em->flush();

    $currencyServiceStub = new readonly class($em) {
        public function __construct(private EntityManager $em)
        {
        }

        public function getCurrencyRepository(): object
        {
            return $this->em->getRepository(Currency::class);
        }

        public function toBaseCurrency(string $fromCurrencyCode, float|int $amount): float
        {
            return (float) $amount;
        }
    };

    $clientServiceStub = new class {
        /** @param array<string, mixed> $data */
        public function addFunds(Client $client, float $amount, string $description, array $data = []): bool
        {
            return true;
        }
    };

    $emailServiceStub = new class {
        /** @param array<string, mixed> $data */
        public function sendTemplate(array $data): bool
        {
            return true;
        }
    };

    $systemServiceStub = new class {
        /** @return array<string, string> */
        public function getCompany(): array
        {
            return ['name' => 'Example Hosting'];
        }
    };

    $di['mod_service'] = $di->protect(static fn (string $mod): object => match (strtolower($mod)) {
        'extension' => $extensionServiceStub,
        'currency' => $currencyServiceStub,
        'client' => $clientServiceStub,
        'email' => $emailServiceStub,
        'system' => $systemServiceStub,
        default => throw new RuntimeException("Unexpected mod_service({$mod})"),
    });

    $service = new Service();
    $service->setDi($di);
    $service->install();

    return [
        'service' => $service,
        'em' => $em,
        'cookieQueue' => $cookieQueue,
        'request' => $request,
    ];
}

test('installs tables, tracks deduplicated clicks, attributes signup, deducts promo discounts, matures commissions, and processes payouts', function (): void {
    unset($_COOKIE[Service::COOKIE_NAME]);

    $env = createAffiliateTestEnvironment([
        'enabled' => '1',
        'auto_approve' => '1',
        'commission_type' => 'percentage',
        'commission_value' => '10',
        'commission_recurring' => '0',
        'commission_delay_days' => '14',
        'minimum_payout' => '5',
        'click_dedup_minutes' => '60',
    ]);
    $service = $env['service'];
    $em = $env['em'];

    $partnerClient = (new Client())
        ->setEmail('partner@example.test')
        ->setFirstName('Pat')
        ->setLastName('Partner')
        ->setPass('hashed')
        ->setCurrency('USD');
    $referredClient = (new Client())
        ->setEmail('customer@example.test')
        ->setFirstName('Casey')
        ->setLastName('Customer')
        ->setPass('hashed')
        ->setCurrency('USD');
    $em->persist($partnerClient);
    $em->persist($referredClient);
    $em->flush();

    $affiliate = $service->enrollClient((int) $partnerClient->getId(), ['code' => 'pat2026'], true);
    expect($affiliate->getStatus())->toBe(Affiliate::STATUS_ACTIVE);

    // First click creates a click record and sets signed cookie; immediate repeat from same IP is deduplicated.
    $firstTrack = $service->trackClick('pat2026', '203.0.113.10', 'TestAgent/1.0');
    $secondTrack = $service->trackClick('pat2026', '203.0.113.10', 'TestAgent/1.0');
    expect($firstTrack)->not->toBeNull()
        ->and($secondTrack['click_id'])->toBe($firstTrack['click_id'])
        ->and($service->getClickRepository()->countByAffiliateId((int) $affiliate->getId()))->toBe(1);

    // Self-referral must be blocked.
    expect($service->attachReferralToClient((int) $partnerClient->getId()))->toBeNull();

    // Legitimate signup attaches referral and clears cookie.
    $referral = $service->attachReferralToClient((int) $referredClient->getId());
    expect($referral)->toBeInstanceOf(AffiliateReferral::class)
        ->and($service->readReferralCookie())->toBeNull();

    // Create a paid order invoice with a $100 plan and a -$20 promo discount (net $80 => 10% = $8.00 commission).
    $order = (new Order())
        ->setClientId((int) $referredClient->getId())
        ->setProductId(10)
        ->setTitle('Shared Hosting')
        ->setCurrency('USD')
        ->setPrice('100.00');
    $em->persist($order);
    $em->flush();

    $invoice = (new Invoice())
        ->setClientId((int) $referredClient->getId())
        ->setCurrency('USD')
        ->setStatus(Invoice::STATUS_PAID);
    $em->persist($invoice);
    $em->flush();

    $orderItem = (new InvoiceItem())
        ->setInvoice($invoice)
        ->setType(InvoiceItem::TYPE_ORDER)
        ->setTask(InvoiceItem::TASK_ACTIVATE)
        ->setOrderId((int) $order->getId())
        ->setRelId((string) $order->getId())
        ->setTitle('Shared Hosting')
        ->setQuantity(1)
        ->setPrice('100.00');
    $discountItem = (new InvoiceItem())
        ->setInvoice($invoice)
        ->setType(InvoiceItem::TYPE_CUSTOM)
        ->setOrderId((int) $order->getId())
        ->setRelId((string) $order->getId())
        ->setTitle('Promo 20% Off')
        ->setQuantity(1)
        ->setPrice('-20.00');
    $depositItem = (new InvoiceItem())
        ->setInvoice($invoice)
        ->setType(InvoiceItem::TYPE_DEPOSIT)
        ->setTitle('Add Funds')
        ->setQuantity(1)
        ->setPrice('50.00');
    $em->persist($orderItem);
    $em->persist($discountItem);
    $em->persist($depositItem);
    $em->flush();

    $created = $service->processPaidInvoice((int) $invoice->getId());
    // Idempotency: processing the same invoice again creates 0 duplicates.
    $duplicateRun = $service->processPaidInvoice((int) $invoice->getId());
    expect($created)->toBe(1)
        ->and($duplicateRun)->toBe(0);

    $commissions = $service->getCommissionRepository()->findByInvoiceId((int) $invoice->getId());
    expect($commissions)->toHaveCount(1)
        ->and((float) $commissions[0]->getAmount())->toBe(8.0)
        ->and($commissions[0]->getStatus())->toBe(AffiliateCommission::STATUS_PENDING);

    // Set availableAt in the past and run maturity cron.
    $commissions[0]->setAvailableAt((new DateTimeImmutable())->modify('-1 day'));
    $em->flush();
    expect($service->maturePendingCommissions())->toBe(1)
        ->and($commissions[0]->getStatus())->toBe(AffiliateCommission::STATUS_APPROVED);

    // Request a payout, verify commission status lock while attached to a pending payout, then mark paid.
    $payout = $service->requestPayout($affiliate, Affiliate::PAYOUT_METHOD_CREDIT);
    expect($payout->getStatus())->toBe(AffiliatePayout::STATUS_PENDING)
        ->and((float) $payout->getAmount())->toBe(8.0);

    expect(fn (): AffiliateCommission => $service->updateCommissionStatus($commissions[0], AffiliateCommission::STATUS_REVERSED))
        ->toThrow(InformationException::class);

    $paidPayout = $service->markPayoutPaid($payout, 'TX-1001');
    expect($paidPayout->getStatus())->toBe(AffiliatePayout::STATUS_PAID)
        ->and($commissions[0]->getStatus())->toBe(AffiliateCommission::STATUS_PAID);

    // Uninstall drops all five tables and cleans extension_meta.
    $service->uninstall();
    $remainingTables = $em->getConnection()->createSchemaManager()->listTableNames();
    expect($remainingTables)->not->toContain('mod_affiliate', 'mod_affiliate_commission', 'mod_affiliate_payout')
        ->and($em->getRepository(ExtensionMeta::class)->findBy(['extension' => 'mod_affiliate']))->toBe([]);
});

test('sanitizes custom banner HTML and blocks open-redirect query targets', function (): void {
    $env = createAffiliateTestEnvironment(['redirect_url' => 'https://marketing.example.test/landing']);
    $service = $env['service'];

    $bannerId = $service->createBanner([
        'title' => 'Promo HTML',
        'html_code' => '<script>evil()</script><img src="https://example.test/a.png" onerror=alert(1)><svg onload=alert(2)></svg><a href="javascript:alert(3)">Bad</a><a href="{referral_url}" target="_blank" rel="noopener sponsored" style="color:#fff; width:expression(alert(4));"><strong>{company_name}</strong></a>',
    ]);

    $banners = array_values(array_filter($service->getBanners(false), static fn (array $b): bool => $b['id'] === $bannerId));
    expect($banners)->toHaveCount(1);
    $html = strtolower((string) $banners[0]['embed_code']);
    expect($html)->not->toContain('<script', 'onerror', '<svg', 'javascript:', 'expression(')
        ->and((string) $banners[0]['embed_code'])->toContain('Example Hosting');

    // ?to= only accepts safe relative paths, never external or protocol-relative targets.
    expect($service->getRedirectTarget('//evil.example.com'))->toBe('https://marketing.example.test/landing')
        ->and($service->getRedirectTarget('https://evil.example.com'))->toBe('https://marketing.example.test/landing')
        ->and($service->getRedirectTarget("order\r\nSet-Cookie: a=1"))->toBe('https://marketing.example.test/landing')
        ->and($service->getRedirectTarget('order'))->toBe('https://billing.example.test/order');
});
