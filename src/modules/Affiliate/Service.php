<?php

declare(strict_types=1);

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Affiliate;

use Box\Mod\Affiliate\Entity\Affiliate;
use Box\Mod\Affiliate\Entity\AffiliateClick;
use Box\Mod\Affiliate\Entity\AffiliateCommission;
use Box\Mod\Affiliate\Entity\AffiliatePayout;
use Box\Mod\Affiliate\Entity\AffiliateReferral;
use Box\Mod\Affiliate\Event\AfterAffiliateEnrollEvent;
use Box\Mod\Affiliate\Event\AfterAffiliateReferralCreateEvent;
use Box\Mod\Affiliate\Repository\AffiliateClickRepository;
use Box\Mod\Affiliate\Repository\AffiliateCommissionRepository;
use Box\Mod\Affiliate\Repository\AffiliatePayoutRepository;
use Box\Mod\Affiliate\Repository\AffiliateReferralRepository;
use Box\Mod\Affiliate\Repository\AffiliateRepository;
use Box\Mod\Client\Entity\Client as ClientEntity;
use Box\Mod\Client\Event\AfterAdminClientDeleteEvent;
use Box\Mod\Client\Event\AfterClientSignUpEvent;
use Box\Mod\Cron\Event\AfterAdminCronRunEvent;
use Box\Mod\Extension\Entity\ExtensionMeta;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Event\AfterAdminInvoicePaymentReceivedEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoiceRefundEvent;
use Box\Mod\Order\Entity\Order;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\SchemaSynchronizer;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\HtmlSanitizerFactory;
use FOSSBilling\Core\Http\CookieQueue;
use FOSSBilling\Core\System\Config;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

class Service implements InjectionAwareInterface
{
    public const string COOKIE_NAME = 'fb_aff_ref';
    public const string ATTRIBUTION_LAST_CLICK = 'last_click';
    public const string ATTRIBUTION_FIRST_CLICK = 'first_click';
    private const int DEFAULT_CLICK_DEDUP_MINUTES = 60;
    private const int MAX_BANNER_BYTES = 5 * 1024 * 1024;
    private const int MAX_BANNER_PIXELS = 16_000_000;

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View affiliate program'),
                'description' => __trans('Allows the staff member to view affiliates, referrals, commissions, and payouts.'),
            ],
            'manage_affiliates' => [
                'type' => 'bool',
                'display_name' => __trans('Manage affiliates'),
                'description' => __trans('Allows the staff member to create, edit, approve, suspend, or delete affiliates.'),
            ],
            'manage_commissions' => [
                'type' => 'bool',
                'display_name' => __trans('Manage affiliate commissions'),
                'description' => __trans('Allows the staff member to approve, reverse, or manually add affiliate commissions.'),
            ],
            'manage_payouts' => [
                'type' => 'bool',
                'display_name' => __trans('Manage affiliate payouts'),
                'description' => __trans('Allows the staff member to approve, mark as paid, or reject affiliate payout requests.'),
            ],
            'manage_settings' => [],
        ];
    }

    public function getAffiliateRepository(): AffiliateRepository
    {
        /** @var AffiliateRepository $repo */
        $repo = $this->di['em']->getRepository(Affiliate::class);

        return $repo;
    }

    public function getClickRepository(): AffiliateClickRepository
    {
        /** @var AffiliateClickRepository $repo */
        $repo = $this->di['em']->getRepository(AffiliateClick::class);

        return $repo;
    }

    public function getReferralRepository(): AffiliateReferralRepository
    {
        /** @var AffiliateReferralRepository $repo */
        $repo = $this->di['em']->getRepository(AffiliateReferral::class);

        return $repo;
    }

    public function getCommissionRepository(): AffiliateCommissionRepository
    {
        /** @var AffiliateCommissionRepository $repo */
        $repo = $this->di['em']->getRepository(AffiliateCommission::class);

        return $repo;
    }

    public function getPayoutRepository(): AffiliatePayoutRepository
    {
        /** @var AffiliatePayoutRepository $repo */
        $repo = $this->di['em']->getRepository(AffiliatePayout::class);

        return $repo;
    }

    public function install(): bool
    {
        SchemaSynchronizer::syncEntities($this->di['em'], [
            Affiliate::class,
            AffiliateClick::class,
            AffiliateReferral::class,
            AffiliateCommission::class,
            AffiliatePayout::class,
        ]);

        $extensionService = $this->di['mod_service']('extension');
        $existing = $extensionService->getConfig('mod_affiliate');
        if (empty($existing)) {
            $extensionService->setConfig(array_merge(['ext' => 'mod_affiliate'], $this->getDefaultConfig()));
        }

        $this->ensureSampleBanners();

        return true;
    }

    public function uninstall(): bool
    {
        $connection = $this->di['em']->getConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS mod_affiliate_payout');
        $connection->executeStatement('DROP TABLE IF EXISTS mod_affiliate_commission');
        $connection->executeStatement('DROP TABLE IF EXISTS mod_affiliate_referral');
        $connection->executeStatement('DROP TABLE IF EXISTS mod_affiliate_click');
        $connection->executeStatement('DROP TABLE IF EXISTS mod_affiliate');
        $connection->delete('extension_meta', ['extension' => 'mod_affiliate']);

        return true;
    }

    public function getDefaultConfig(): array
    {
        return [
            'enabled' => '1',
            'auto_approve' => '1',
            'commission_type' => Affiliate::COMMISSION_TYPE_PERCENTAGE,
            'commission_value' => '10',
            'commission_recurring' => '0',
            'commission_delay_days' => '14',
            'minimum_payout' => '25',
            'cookie_lifetime_days' => '30',
            'click_dedup_minutes' => (string) self::DEFAULT_CLICK_DEDUP_MINUTES,
            'attribution_model' => self::ATTRIBUTION_LAST_CLICK,
            'allow_credit_payout' => '1',
            'auto_credit_payout' => '0',
            'allow_manual_payout' => '1',
            'payout_mode' => 'builtin',
            'payout_contact_url' => 'support',
            'excluded_product_ids' => '',
            'redirect_url' => '',
            'terms_text' => '',
        ];
    }

    public function getConfig(): array
    {
        $config = $this->di['mod_config']('affiliate');
        if (!is_array($config)) {
            $config = [];
        }

        return array_merge($this->getDefaultConfig(), $config);
    }

    public function isEnabled(): bool
    {
        $config = $this->getConfig();

        return $this->toBool($config['enabled'] ?? true);
    }

    public function getBaseCurrencyCode(): string
    {
        $currencyService = $this->di['mod_service']('currency');
        $default = $currencyService->getCurrencyRepository()->findDefault();

        return $default !== null ? (string) $default->getCode() : 'USD';
    }

    public function getReferralUrl(Affiliate $affiliate): string
    {
        return $this->di['url']->link('affiliate/ref/' . rawurlencode($affiliate->getCode()));
    }

    public function generateUniqueCode(int $length = 8): string
    {
        $alphabet = implode('', array_diff(range('a', 'z'), ['i', 'l', 'o'])) . '23456789';
        $maxIndex = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $code = '';
            for ($i = 0; $i < $length; ++$i) {
                $code .= $alphabet[random_int(0, $maxIndex)];
            }
            if ($this->getAffiliateRepository()->findOneByCode($code) === null) {
                return $code;
            }
        }

        return bin2hex(random_bytes(6));
    }

    public function sanitizeCode(string $code): string
    {
        $code = strtolower(trim($code));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{2,63}$/', $code)) {
            throw new InformationException('Referral code must be 3-64 characters and contain only letters, numbers, hyphens, or underscores.');
        }

        return $code;
    }

    public function enrollClient(int $clientId, array $data = [], bool $isAdmin = false): Affiliate
    {
        $config = $this->getConfig();
        if (!$isAdmin && !$this->toBool($config['enabled'])) {
            throw new InformationException('The affiliate program is currently disabled.');
        }

        $client = $this->findClientById($clientId);
        if (!$client instanceof ClientEntity) {
            throw new InformationException('Client not found.');
        }

        $existing = $this->getAffiliateRepository()->findOneByClientId($clientId);
        if ($existing instanceof Affiliate) {
            throw new InformationException('This client is already enrolled in the affiliate program.');
        }

        $code = !empty($data['code'])
            ? $this->sanitizeCode((string) $data['code'])
            : $this->generateUniqueCode();

        if ($this->getAffiliateRepository()->findOneByCode($code) !== null) {
            throw new InformationException('This referral code is already in use.');
        }

        $status = $isAdmin && !empty($data['status'])
            ? $this->validateAffiliateStatus((string) $data['status'])
            : ($this->toBool($config['auto_approve']) ? Affiliate::STATUS_ACTIVE : Affiliate::STATUS_PENDING);

        $affiliate = (new Affiliate())
            ->setClientId($clientId)
            ->setCode($code)
            ->setStatus($status)
            ->setPayoutMethod($this->validateOptionalPayoutMethod($data['payout_method'] ?? null, !$isAdmin))
            ->setPayoutDetails(isset($data['payout_details']) ? trim((string) $data['payout_details']) : null)
            ->setNotes($isAdmin && isset($data['notes']) ? trim((string) $data['notes']) : null);

        if ($isAdmin) {
            $this->applyCommissionOverride($affiliate, $data);
        }

        $this->di['em']->persist($affiliate);
        $this->di['em']->flush();

        if (isset($this->di['event_dispatcher'])) {
            $this->di['event_dispatcher']->dispatch(new AfterAffiliateEnrollEvent(
                (int) $affiliate->getId(),
                $clientId,
                $status,
            ));
        }

        if ($status === Affiliate::STATUS_ACTIVE) {
            $this->sendAffiliateEmail('mod_affiliate_welcome', $client, [
                'affiliate' => $this->toAffiliateApiArray($affiliate),
                'referral_url' => $this->getReferralUrl($affiliate),
            ]);
        }

        return $affiliate;
    }

    public function updateAffiliate(Affiliate $affiliate, array $data, bool $isAdmin = false): Affiliate
    {
        $previousStatus = $affiliate->getStatus();

        if (isset($data['payout_method'])) {
            $affiliate->setPayoutMethod($this->validateOptionalPayoutMethod($data['payout_method'], !$isAdmin));
        }

        if (array_key_exists('payout_details', $data)) {
            $details = trim((string) ($data['payout_details'] ?? ''));
            $affiliate->setPayoutDetails($details !== '' ? $details : null);
        }

        if ($isAdmin) {
            if (!empty($data['code'])) {
                $newCode = $this->sanitizeCode((string) $data['code']);
                $conflict = $this->getAffiliateRepository()->findOneByCode($newCode);
                if ($conflict instanceof Affiliate && $conflict->getId() !== $affiliate->getId()) {
                    throw new InformationException('This referral code is already in use.');
                }
                $affiliate->setCode($newCode);
            }

            if (!empty($data['status'])) {
                $affiliate->setStatus($this->validateAffiliateStatus((string) $data['status']));
            }

            if (array_key_exists('commission_type', $data) || array_key_exists('commission_value', $data)) {
                $this->applyCommissionOverride($affiliate, $data);
            }

            if (array_key_exists('notes', $data)) {
                $notes = trim((string) ($data['notes'] ?? ''));
                $affiliate->setNotes($notes !== '' ? $notes : null);
            }
        }

        $affiliate->setUpdatedAt(new \DateTimeImmutable());
        $this->di['em']->flush();

        if ($previousStatus !== Affiliate::STATUS_ACTIVE && $affiliate->getStatus() === Affiliate::STATUS_ACTIVE) {
            $client = $this->findClientById($affiliate->getClientId());
            if ($client instanceof ClientEntity) {
                $this->sendAffiliateEmail('mod_affiliate_welcome', $client, [
                    'affiliate' => $this->toAffiliateApiArray($affiliate),
                    'referral_url' => $this->getReferralUrl($affiliate),
                ]);
            }
        }

        return $affiliate;
    }

    public function deleteAffiliate(Affiliate $affiliate): bool
    {
        $affiliateId = (int) $affiliate->getId();
        $connection = $this->di['em']->getConnection();

        $connection->transactional(function () use ($affiliate, $affiliateId, $connection): void {
            $connection->executeStatement('DELETE FROM mod_affiliate_click WHERE affiliate_id = :id', ['id' => $affiliateId]);
            $connection->executeStatement('DELETE FROM mod_affiliate_referral WHERE affiliate_id = :id', ['id' => $affiliateId]);
            $connection->executeStatement('DELETE FROM mod_affiliate_commission WHERE affiliate_id = :id', ['id' => $affiliateId]);
            $connection->executeStatement('DELETE FROM mod_affiliate_payout WHERE affiliate_id = :id', ['id' => $affiliateId]);
            $this->di['em']->remove($affiliate);
            $this->di['em']->flush();
        });

        return true;
    }

    /**
     * Track a referral click and set a signed attribution cookie.
     *
     * @return array{affiliate_id: int, click_id: int}|null
     */
    public function trackClick(string $code, string $ip, ?string $userAgent = null, ?string $referrerUrl = null, ?string $landingUrl = null): ?array
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $code = strtolower(trim($code));
        if ($code === '') {
            return null;
        }

        $affiliate = $this->getAffiliateRepository()->findOneByCode($code);
        if (!$affiliate instanceof Affiliate || $affiliate->getStatus() !== Affiliate::STATUS_ACTIVE) {
            return null;
        }

        $config = $this->getConfig();
        $attributionModel = (string) ($config['attribution_model'] ?? self::ATTRIBUTION_LAST_CLICK);

        if ($attributionModel === self::ATTRIBUTION_FIRST_CLICK && $this->readReferralCookie() !== null) {
            return null;
        }

        $affiliateId = (int) $affiliate->getId();
        $ipHash = $this->hashIp($ip);
        $dedupMinutes = max(0, (int) ($config['click_dedup_minutes'] ?? self::DEFAULT_CLICK_DEDUP_MINUTES));
        $recentClick = null;
        if ($dedupMinutes > 0) {
            $since = (new \DateTimeImmutable())->modify('-' . ($dedupMinutes * 60) . ' seconds');
            $recentClick = $this->getClickRepository()->findRecentByAffiliateAndIpHash($affiliateId, $ipHash, $since);
        }

        if ($recentClick instanceof AffiliateClick) {
            $clickId = (int) $recentClick->getId();
        } else {
            $click = (new AffiliateClick())
                ->setAffiliateId($affiliateId)
                ->setIpHash($ipHash)
                ->setUserAgent($userAgent !== null ? mb_substr($userAgent, 0, 255) : null)
                ->setReferrerUrl($referrerUrl !== null ? mb_substr($referrerUrl, 0, 500) : null)
                ->setLandingUrl($landingUrl !== null ? mb_substr($landingUrl, 0, 500) : null);

            $this->di['em']->persist($click);
            $this->di['em']->flush();
            $clickId = (int) $click->getId();
        }

        $cookieDays = max(1, (int) ($config['cookie_lifetime_days'] ?? 30));
        $this->setReferralCookie($affiliate->getCode(), $clickId, $cookieDays);

        return [
            'affiliate_id' => $affiliateId,
            'click_id' => $clickId,
        ];
    }

    public function getPayoutContactUrl(): string
    {
        $config = $this->getConfig();
        $configured = trim((string) ($config['payout_contact_url'] ?? 'support'));
        if ($configured === '' || strpbrk($configured, "\r\n") !== false || str_starts_with($configured, '//')) {
            return $this->di['url']->link('support');
        }

        if (preg_match('#^https?://#i', $configured) === 1 && filter_var($configured, FILTER_VALIDATE_URL) !== false) {
            return $configured;
        }

        if (str_contains($configured, '://')) {
            return $this->di['url']->link('support');
        }

        return $this->di['url']->link(ltrim($configured, '/'));
    }

    public function getRedirectTarget(?string $requestedTarget = null): string
    {
        $requested = trim((string) ($requestedTarget ?? ''));
        if ($requested !== '' && strpbrk($requested, "\r\n") === false && !str_contains($requested, '://') && !str_starts_with($requested, '//')) {
            return $this->di['url']->link(ltrim($requested, '/'));
        }

        $config = $this->getConfig();
        $configured = trim((string) ($config['redirect_url'] ?? ''));
        if ($configured === '' || strpbrk($configured, "\r\n") !== false || str_starts_with($configured, '//')) {
            return $this->di['url']->link('/');
        }

        if (preg_match('#^https?://#i', $configured) === 1 && filter_var($configured, FILTER_VALIDATE_URL) !== false) {
            return $configured;
        }

        if (str_contains($configured, '://')) {
            return $this->di['url']->link('/');
        }

        return $this->di['url']->link(ltrim($configured, '/'));
    }

    public function attachReferralToClient(int $referredClientId, ?string $explicitCode = null, ?int $explicitClickId = null): ?AffiliateReferral
    {
        if (!$this->isEnabled()) {
            return null;
        }

        if ($this->getReferralRepository()->findOneByReferredClientId($referredClientId) !== null) {
            return null;
        }

        $cookieData = $explicitCode === null ? $this->readReferralCookie() : ['code' => $explicitCode, 'click_id' => $explicitClickId];
        if ($cookieData === null || empty($cookieData['code'])) {
            return null;
        }

        $affiliate = $this->getAffiliateRepository()->findOneByCode((string) $cookieData['code']);
        if (!$affiliate instanceof Affiliate || $affiliate->getStatus() !== Affiliate::STATUS_ACTIVE) {
            return null;
        }

        if ($affiliate->getClientId() === $referredClientId) {
            return null;
        }

        $affiliateClient = $this->findClientById($affiliate->getClientId());
        $referredClient = $this->findClientById($referredClientId);
        if (
            $affiliateClient instanceof ClientEntity
            && $referredClient instanceof ClientEntity
            && strtolower((string) $affiliateClient->getEmail()) === strtolower((string) $referredClient->getEmail())
        ) {
            return null;
        }

        $referral = (new AffiliateReferral())
            ->setAffiliateId((int) $affiliate->getId())
            ->setReferredClientId($referredClientId)
            ->setClickId(isset($cookieData['click_id']) && (int) $cookieData['click_id'] > 0 ? (int) $cookieData['click_id'] : null)
            ->setStatus(AffiliateReferral::STATUS_ACTIVE);

        $this->di['em']->persist($referral);
        $this->di['em']->flush();

        $this->clearReferralCookie();

        if (isset($this->di['event_dispatcher'])) {
            $this->di['event_dispatcher']->dispatch(new AfterAffiliateReferralCreateEvent(
                (int) $referral->getId(),
                (int) $affiliate->getId(),
                $referredClientId,
            ));
        }

        return $referral;
    }

    public function processPaidInvoice(int $invoiceId): int
    {
        if (!$this->isEnabled()) {
            return 0;
        }

        $invoice = $this->di['em']->getRepository(Invoice::class)->find($invoiceId);
        if (!$invoice instanceof Invoice || $invoice->getStatus() !== Invoice::STATUS_PAID) {
            return 0;
        }

        $referredClientId = (int) ($invoice->getClientId() ?? 0);
        if ($referredClientId <= 0) {
            return 0;
        }

        $referral = $this->getReferralRepository()->findOneByReferredClientId($referredClientId);
        if (!$referral instanceof AffiliateReferral || $referral->getStatus() !== AffiliateReferral::STATUS_ACTIVE) {
            return 0;
        }

        $affiliate = $this->getAffiliateRepository()->find($referral->getAffiliateId());
        if (!$affiliate instanceof Affiliate || $affiliate->getStatus() !== Affiliate::STATUS_ACTIVE) {
            return 0;
        }

        if ($affiliate->getClientId() === $referredClientId) {
            return 0;
        }

        $config = $this->getConfig();
        $allowRecurring = $this->toBool($config['commission_recurring'] ?? false);
        $delayDays = max(0, (int) ($config['commission_delay_days'] ?? 14));
        $excludedProducts = $this->parseExcludedProductIds((string) ($config['excluded_product_ids'] ?? ''));

        $commissionType = $affiliate->getCommissionType() ?: (string) ($config['commission_type'] ?? Affiliate::COMMISSION_TYPE_PERCENTAGE);
        $commissionRate = $affiliate->getCommissionValue() !== null
            ? (float) $affiliate->getCommissionValue()
            : (float) ($config['commission_value'] ?? 10);

        if ($commissionRate <= 0) {
            return 0;
        }

        $currencyService = $this->di['mod_service']('currency');
        $baseCurrency = $this->getBaseCurrencyCode();
        $invoiceCurrency = (string) ($invoice->getCurrency() ?: $baseCurrency);

        /** @var InvoiceItem[] $items */
        $items = $this->di['em']->getRepository(InvoiceItem::class)->findBy(
            ['invoice' => $invoice],
            ['id' => 'ASC']
        );

        $discountsByRelKey = [];
        $unassignedDiscount = 0.0;
        foreach ($items as $rawItem) {
            $lineTotal = (float) ($rawItem->getPrice() ?? '0') * max(1, (int) ($rawItem->getQuantity() ?? 1));
            if ($lineTotal < 0) {
                $absDiscount = abs($lineTotal);
                $relKey = $this->extractOrderRelKey($rawItem);
                if ($relKey > 0) {
                    $discountsByRelKey[$relKey] = ($discountsByRelKey[$relKey] ?? 0.0) + $absDiscount;
                } else {
                    $unassignedDiscount += $absDiscount;
                }
            }
        }

        $createdCount = 0;
        $totalNewCommission = 0.0;

        foreach ($items as $item) {
            $itemId = (int) $item->getId();
            $itemType = (string) ($item->getType() ?? '');
            $itemTask = (string) ($item->getTask() ?? '');

            if ($itemType === InvoiceItem::TYPE_DEPOSIT) {
                continue;
            }

            $isRenewal = ($itemTask === InvoiceItem::TASK_RENEW);
            if ($isRenewal && !$allowRecurring) {
                continue;
            }

            $orderId = $this->extractOrderRelKey($item);
            if ($orderId > 0) {
                if ($excludedProducts !== []) {
                    $order = $this->di['em']->getRepository(Order::class)->find($orderId);
                    if ($order instanceof Order && $order->getProductId() !== null && in_array($order->getProductId(), $excludedProducts, true)) {
                        continue;
                    }
                }
            } else {
                $orderId = null;
            }

            $itemSubtotal = (float) ($item->getPrice() ?? '0') * max(1, (int) ($item->getQuantity() ?? 1));
            if ($itemSubtotal <= 0) {
                continue;
            }

            $relKey = $this->extractOrderRelKey($item);
            if ($relKey > 0 && !empty($discountsByRelKey[$relKey])) {
                $applied = min($itemSubtotal, $discountsByRelKey[$relKey]);
                $itemSubtotal -= $applied;
                $discountsByRelKey[$relKey] -= $applied;
            }
            if ($itemSubtotal > 0 && $unassignedDiscount > 0) {
                $appliedGlobal = min($itemSubtotal, $unassignedDiscount);
                $itemSubtotal -= $appliedGlobal;
                $unassignedDiscount -= $appliedGlobal;
            }

            $itemSubtotal = round($itemSubtotal, 4);
            if ($itemSubtotal <= 0) {
                continue;
            }

            if ($this->getCommissionRepository()->existsForAffiliateAndInvoiceItem((int) $affiliate->getId(), $invoiceId, $itemId)) {
                continue;
            }

            $baseItemAmount = round($currencyService->toBaseCurrency($invoiceCurrency, $itemSubtotal), 4);
            if ($baseItemAmount <= 0) {
                continue;
            }

            $commissionAmount = $commissionType === Affiliate::COMMISSION_TYPE_FIXED
                ? round($commissionRate, 4)
                : round($baseItemAmount * ($commissionRate / 100), 4);

            if ($commissionType === Affiliate::COMMISSION_TYPE_FIXED && $commissionAmount > $baseItemAmount) {
                $commissionAmount = $baseItemAmount;
            }

            if ($commissionAmount <= 0) {
                continue;
            }

            $now = new \DateTimeImmutable();
            $availableAt = $now->modify('+' . $delayDays . ' days');
            $initialStatus = $delayDays === 0 ? AffiliateCommission::STATUS_APPROVED : AffiliateCommission::STATUS_PENDING;
            $orderType = $isRenewal ? AffiliateCommission::ORDER_TYPE_RENEWAL : AffiliateCommission::ORDER_TYPE_INITIAL;

            $commission = (new AffiliateCommission())
                ->setAffiliateId((int) $affiliate->getId())
                ->setReferralId($referral->getId())
                ->setReferredClientId($referredClientId)
                ->setInvoiceId($invoiceId)
                ->setInvoiceItemId($itemId)
                ->setOrderId($orderId)
                ->setOrderType($orderType)
                ->setInvoiceAmount(number_format($baseItemAmount, 4, '.', ''))
                ->setCommissionType($commissionType)
                ->setCommissionRate(number_format($commissionRate, 4, '.', ''))
                ->setAmount(number_format($commissionAmount, 4, '.', ''))
                ->setCurrency($baseCurrency)
                ->setStatus($initialStatus)
                ->setAvailableAt($availableAt)
                ->setApprovedAt($initialStatus === AffiliateCommission::STATUS_APPROVED ? $now : null)
                ->setDescription(mb_substr((string) ($item->getTitle() ?: sprintf('Invoice #%d', $invoiceId)), 0, 255));

            $this->di['em']->persist($commission);
            ++$createdCount;
            $totalNewCommission += $commissionAmount;
        }

        if ($createdCount > 0) {
            try {
                $this->di['em']->flush();
            } catch (UniqueConstraintViolationException) {
                return 0;
            }

            $affiliateClient = $this->findClientById($affiliate->getClientId());
            if ($affiliateClient instanceof ClientEntity) {
                $this->sendAffiliateEmail('mod_affiliate_commission_earned', $affiliateClient, [
                    'affiliate' => $this->toAffiliateApiArray($affiliate),
                    'invoice_id' => $invoiceId,
                    'commission_amount' => round($totalNewCommission, 2),
                    'currency' => $baseCurrency,
                    'delay_days' => $delayDays,
                ]);
            }
        }

        return $createdCount;
    }

    public function reverseCommissionsForInvoice(int $invoiceId): int
    {
        $commissions = $this->getCommissionRepository()->findByInvoiceId($invoiceId);
        $reversedCount = 0;
        $now = new \DateTimeImmutable();

        foreach ($commissions as $commission) {
            if (in_array($commission->getStatus(), [AffiliateCommission::STATUS_PENDING, AffiliateCommission::STATUS_APPROVED], true) && $commission->getPayoutId() === null) {
                $commission->setStatus(AffiliateCommission::STATUS_REVERSED)
                    ->setReversedAt($now)
                    ->setUpdatedAt($now);
                ++$reversedCount;
            }
        }

        if ($reversedCount > 0) {
            $this->di['em']->flush();
        }

        return $reversedCount;
    }

    public function maturePendingCommissions(): int
    {
        $now = new \DateTimeImmutable();
        $commissions = $this->getCommissionRepository()->findMaturePending($now);
        $count = 0;

        foreach ($commissions as $commission) {
            $commission->setStatus(AffiliateCommission::STATUS_APPROVED)
                ->setApprovedAt($now)
                ->setUpdatedAt($now);
            ++$count;
        }

        if ($count > 0) {
            $this->di['em']->flush();
        }

        return $count;
    }

    public function createManualCommission(Affiliate $affiliate, float $amount, string $description, string $status = AffiliateCommission::STATUS_APPROVED): AffiliateCommission
    {
        if ($amount <= 0) {
            throw new InformationException('Commission amount must be greater than zero.');
        }

        if (!in_array($status, [AffiliateCommission::STATUS_PENDING, AffiliateCommission::STATUS_APPROVED], true)) {
            throw new InformationException('Invalid initial commission status.');
        }

        $now = new \DateTimeImmutable();
        $baseCurrency = $this->getBaseCurrencyCode();

        $commission = (new AffiliateCommission())
            ->setAffiliateId((int) $affiliate->getId())
            ->setOrderType(AffiliateCommission::ORDER_TYPE_MANUAL)
            ->setInvoiceAmount('0.0000')
            ->setCommissionType(Affiliate::COMMISSION_TYPE_FIXED)
            ->setCommissionRate(number_format($amount, 4, '.', ''))
            ->setAmount(number_format($amount, 4, '.', ''))
            ->setCurrency($baseCurrency)
            ->setStatus($status)
            ->setAvailableAt($now)
            ->setApprovedAt($status === AffiliateCommission::STATUS_APPROVED ? $now : null)
            ->setDescription(mb_substr(trim($description) !== '' ? trim($description) : 'Manual commission adjustment', 0, 255));

        $this->di['em']->persist($commission);
        $this->di['em']->flush();

        return $commission;
    }

    public function updateCommissionStatus(AffiliateCommission $commission, string $status): AffiliateCommission
    {
        $status = strtolower(trim($status));
        if ($commission->getStatus() === AffiliateCommission::STATUS_PAID) {
            throw new InformationException('Paid commissions cannot be changed.');
        }

        if (!in_array($status, [
            AffiliateCommission::STATUS_PENDING,
            AffiliateCommission::STATUS_APPROVED,
            AffiliateCommission::STATUS_REVERSED,
        ], true)) {
            throw new InformationException('Invalid commission status.');
        }

        if ($commission->getPayoutId() !== null) {
            throw new InformationException('This commission is attached to a payout request. Reject the payout request first before changing its status.');
        }

        $now = new \DateTimeImmutable();
        $commission->setStatus($status)->setUpdatedAt($now);

        if ($status === AffiliateCommission::STATUS_APPROVED && $commission->getApprovedAt() === null) {
            $commission->setApprovedAt($now);
        } elseif ($status === AffiliateCommission::STATUS_REVERSED) {
            $commission->setReversedAt($now);
        }

        $this->di['em']->flush();

        return $commission;
    }

    public function requestPayout(Affiliate $affiliate, string $method, ?string $payoutDetails = null): AffiliatePayout
    {
        if (!$this->isEnabled()) {
            throw new InformationException('The affiliate program is currently disabled.');
        }

        if ($affiliate->getStatus() !== Affiliate::STATUS_ACTIVE) {
            throw new InformationException('Only active affiliates can request a payout.');
        }

        $config = $this->getConfig();
        $method = strtolower(trim($method));
        if (!in_array($method, Affiliate::ALLOWED_PAYOUT_METHODS, true)) {
            throw new InformationException('Invalid payout method.');
        }

        if ($method === Affiliate::PAYOUT_METHOD_CREDIT && !$this->toBool($config['allow_credit_payout'] ?? true)) {
            throw new InformationException('Account credit payouts are currently disabled.');
        }

        if ($method === Affiliate::PAYOUT_METHOD_MANUAL && !$this->toBool($config['allow_manual_payout'] ?? true)) {
            throw new InformationException('Manual payouts are currently disabled.');
        }

        $details = trim((string) ($payoutDetails ?? $affiliate->getPayoutDetails() ?? ''));
        if ($method === Affiliate::PAYOUT_METHOD_MANUAL && $details === '') {
            throw new InformationException('Please provide your payout details (such as bank account or PayPal email) before requesting a manual payout.');
        }

        $affiliateId = (int) $affiliate->getId();
        $minPayout = max(0.01, (float) ($config['minimum_payout'] ?? 25));

        /** @var AffiliatePayout $payout */
        $payout = $this->di['em']->getConnection()->transactional(function () use ($affiliate, $affiliateId, $method, $details, $minPayout): AffiliatePayout {
            if ($this->getPayoutRepository()->hasPendingByAffiliateId($affiliateId)) {
                throw new InformationException('You already have a pending payout request.');
            }

            $commissions = $this->getCommissionRepository()->findApprovedUnpaidByAffiliateId($affiliateId);
            $total = 0.0;
            foreach ($commissions as $commission) {
                $total += (float) $commission->getAmount();
            }
            $total = round($total, 4);

            if ($total < $minPayout) {
                throw new InformationException('Approved balance (:balance) is below the minimum payout threshold (:min).', [
                    ':balance' => number_format($total, 2),
                    ':min' => number_format($minPayout, 2),
                ]);
            }

            $baseCurrency = $this->getBaseCurrencyCode();
            $payout = (new AffiliatePayout())
                ->setAffiliateId($affiliateId)
                ->setAmount(number_format($total, 4, '.', ''))
                ->setCurrency($baseCurrency)
                ->setMethod($method)
                ->setPayoutDetails($details !== '' ? $details : null)
                ->setStatus(AffiliatePayout::STATUS_PENDING);

            $this->di['em']->persist($payout);
            $this->di['em']->flush();

            $now = new \DateTimeImmutable();
            foreach ($commissions as $commission) {
                $commission->setPayoutId($payout->getId())->setUpdatedAt($now);
            }

            if ($details !== '' && $details !== $affiliate->getPayoutDetails()) {
                $affiliate->setPayoutDetails($details)->setPayoutMethod($method)->setUpdatedAt($now);
            }

            $this->di['em']->flush();

            return $payout;
        });

        if ($method === Affiliate::PAYOUT_METHOD_CREDIT && $this->toBool($config['auto_credit_payout'] ?? false)) {
            return $this->markPayoutPaid($payout, null, 'Auto-credited to client account balance');
        }

        return $payout;
    }

    public function adminCreatePayout(
        Affiliate $affiliate,
        string $method,
        ?string $payoutDetails = null,
        bool $markPaidImmediately = true,
        ?string $transactionReference = null,
        ?string $adminNote = null,
        bool $enforceMinimum = false,
    ): AffiliatePayout {
        $method = strtolower(trim($method));
        if (!in_array($method, Affiliate::ALLOWED_PAYOUT_METHODS, true)) {
            throw new InformationException('Invalid payout method.');
        }

        $affiliateId = (int) $affiliate->getId();
        $config = $this->getConfig();
        $minPayout = $enforceMinimum ? max(0.01, (float) ($config['minimum_payout'] ?? 25)) : 0.01;
        $details = trim((string) ($payoutDetails ?? $affiliate->getPayoutDetails() ?? ''));

        /** @var AffiliatePayout $payout */
        $payout = $this->di['em']->getConnection()->transactional(function () use ($affiliateId, $method, $details, $minPayout, $adminNote): AffiliatePayout {
            if ($this->getPayoutRepository()->hasPendingByAffiliateId($affiliateId)) {
                throw new InformationException('This affiliate already has a pending payout request. Process or reject it first.');
            }

            $commissions = $this->getCommissionRepository()->findApprovedUnpaidByAffiliateId($affiliateId);
            $total = 0.0;
            foreach ($commissions as $commission) {
                $total += (float) $commission->getAmount();
            }
            $total = round($total, 4);

            if ($total <= 0) {
                throw new InformationException('This affiliate has no approved unpaid commissions available for payout.');
            }

            if ($total < $minPayout) {
                throw new InformationException('Approved balance (:balance) is below the minimum payout threshold (:min).', [
                    ':balance' => number_format($total, 2),
                    ':min' => number_format($minPayout, 2),
                ]);
            }

            $payout = (new AffiliatePayout())
                ->setAffiliateId($affiliateId)
                ->setAmount(number_format($total, 4, '.', ''))
                ->setCurrency($this->getBaseCurrencyCode())
                ->setMethod($method)
                ->setPayoutDetails($details !== '' ? $details : null)
                ->setAdminNote($adminNote !== null && trim($adminNote) !== '' ? trim($adminNote) : null)
                ->setStatus(AffiliatePayout::STATUS_PENDING);

            $this->di['em']->persist($payout);
            $this->di['em']->flush();

            $now = new \DateTimeImmutable();
            foreach ($commissions as $commission) {
                $commission->setPayoutId($payout->getId())->setUpdatedAt($now);
            }
            $this->di['em']->flush();

            return $payout;
        });

        if ($markPaidImmediately) {
            return $this->markPayoutPaid($payout, $transactionReference, $adminNote);
        }

        return $payout;
    }

    public function markPayoutPaid(AffiliatePayout $payout, ?string $transactionReference = null, ?string $adminNote = null): AffiliatePayout
    {
        if ($payout->getStatus() !== AffiliatePayout::STATUS_PENDING) {
            throw new InformationException('Only pending payouts can be marked as paid.');
        }

        $affiliate = $this->getAffiliateRepository()->find($payout->getAffiliateId());
        if (!$affiliate instanceof Affiliate) {
            throw new InformationException('Affiliate account not found.');
        }

        $client = $this->findClientById($affiliate->getClientId());

        $this->di['em']->getConnection()->transactional(function () use ($payout, $client, $transactionReference, $adminNote): void {
            $now = new \DateTimeImmutable();

            if ($payout->getMethod() === Affiliate::PAYOUT_METHOD_CREDIT) {
                if (!$client instanceof ClientEntity) {
                    throw new InformationException('Client account not found for credit payout.');
                }

                $baseAmount = (float) $payout->getAmount();
                $creditAmount = $baseAmount;
                $baseCurrency = $this->getBaseCurrencyCode();
                $clientCurrency = $client->getCurrency();

                if ($clientCurrency === null || trim($clientCurrency) === '') {
                    $client->setCurrency($baseCurrency);
                    $this->di['em']->flush();
                    $clientCurrency = $baseCurrency;
                }

                if ($clientCurrency !== $baseCurrency) {
                    $currencyService = $this->di['mod_service']('currency');
                    $currencyEntity = $currencyService->getCurrencyRepository()->findOneByCode($clientCurrency);
                    if ($currencyEntity !== null) {
                        $creditAmount = round($baseAmount * (float) $currencyEntity->getConversionRate(), 2);
                    }
                } else {
                    $creditAmount = round($baseAmount, 2);
                }

                $clientService = $this->di['mod_service']('client');
                $clientService->addFunds(
                    $client,
                    $creditAmount,
                    sprintf('Affiliate payout #%d', (int) $payout->getId()),
                    [
                        'type' => 'affiliate_payout',
                        'rel_id' => $payout->getId(),
                    ]
                );
            }

            $commissions = $this->getCommissionRepository()->findByPayoutId((int) $payout->getId());
            foreach ($commissions as $commission) {
                $commission->setStatus(AffiliateCommission::STATUS_PAID)
                    ->setPaidAt($now)
                    ->setUpdatedAt($now);
            }

            $payout->setStatus(AffiliatePayout::STATUS_PAID)
                ->setTransactionReference($transactionReference !== null && trim($transactionReference) !== '' ? trim($transactionReference) : $payout->getTransactionReference())
                ->setAdminNote($adminNote !== null && trim($adminNote) !== '' ? trim($adminNote) : $payout->getAdminNote())
                ->setProcessedAt($now)
                ->setUpdatedAt($now);

            $this->di['em']->flush();
        });

        if ($client instanceof ClientEntity) {
            $this->sendAffiliateEmail('mod_affiliate_payout_paid', $client, [
                'affiliate' => $this->toAffiliateApiArray($affiliate),
                'payout' => $payout->toApiArray(),
            ]);
        }

        return $payout;
    }

    public function rejectPayout(AffiliatePayout $payout, ?string $adminNote = null): AffiliatePayout
    {
        if ($payout->getStatus() !== AffiliatePayout::STATUS_PENDING) {
            throw new InformationException('Only pending payouts can be rejected.');
        }

        $this->di['em']->getConnection()->transactional(function () use ($payout, $adminNote): void {
            $now = new \DateTimeImmutable();

            $commissions = $this->getCommissionRepository()->findByPayoutId((int) $payout->getId());
            foreach ($commissions as $commission) {
                $commission->setPayoutId(null)->setUpdatedAt($now);
            }

            $payout->setStatus(AffiliatePayout::STATUS_REJECTED)
                ->setAdminNote($adminNote !== null && trim($adminNote) !== '' ? trim($adminNote) : $payout->getAdminNote())
                ->setProcessedAt($now)
                ->setUpdatedAt($now);

            $this->di['em']->flush();
        });

        return $payout;
    }

    public function getAffiliateStats(Affiliate $affiliate): array
    {
        $affiliateId = (int) $affiliate->getId();
        $clicks = $this->getClickRepository()->countByAffiliateId($affiliateId);
        $referrals = $this->getReferralRepository()->countByAffiliateId($affiliateId);
        $pending = $this->getCommissionRepository()->sumAmountByAffiliateAndStatus($affiliateId, AffiliateCommission::STATUS_PENDING);
        $approvedAvailable = $this->getCommissionRepository()->sumAmountByAffiliateAndStatus($affiliateId, AffiliateCommission::STATUS_APPROVED, true);
        $approvedTotal = $this->getCommissionRepository()->sumAmountByAffiliateAndStatus($affiliateId, AffiliateCommission::STATUS_APPROVED, false);
        $paid = $this->getCommissionRepository()->sumAmountByAffiliateAndStatus($affiliateId, AffiliateCommission::STATUS_PAID);
        $conversionRate = $clicks > 0 ? round(($referrals / $clicks) * 100, 2) : 0.0;

        return [
            'clicks' => $clicks,
            'referrals' => $referrals,
            'conversion_rate' => $conversionRate,
            'pending_amount' => round($pending, 2),
            'available_amount' => round($approvedAvailable, 2),
            'approved_amount' => round($approvedTotal, 2),
            'paid_amount' => round($paid, 2),
            'total_earned' => round($pending + $approvedTotal + $paid, 2),
            'currency' => $this->getBaseCurrencyCode(),
            'has_pending_payout' => $this->getPayoutRepository()->hasPendingByAffiliateId($affiliateId),
        ];
    }

    public function getAdminOverviewStats(): array
    {
        return [
            'total_affiliates' => $this->getAffiliateRepository()->countByStatus(),
            'active_affiliates' => $this->getAffiliateRepository()->countByStatus(Affiliate::STATUS_ACTIVE),
            'pending_affiliates' => $this->getAffiliateRepository()->countByStatus(Affiliate::STATUS_PENDING),
            'total_clicks' => $this->getClickRepository()->countAll(),
            'total_referrals' => $this->getReferralRepository()->countAll(),
            'pending_commissions' => round($this->getCommissionRepository()->sumAmountByStatus(AffiliateCommission::STATUS_PENDING), 2),
            'approved_commissions' => round($this->getCommissionRepository()->sumAmountByStatus(AffiliateCommission::STATUS_APPROVED), 2),
            'paid_commissions' => round($this->getCommissionRepository()->sumAmountByStatus(AffiliateCommission::STATUS_PAID), 2),
            'pending_payouts_count' => $this->getPayoutRepository()->countByStatus(AffiliatePayout::STATUS_PENDING),
            'pending_payouts_amount' => round($this->getPayoutRepository()->sumAmountByStatus(AffiliatePayout::STATUS_PENDING), 2),
            'currency' => $this->getBaseCurrencyCode(),
        ];
    }

    public function toAffiliateApiArray(Affiliate $affiliate, bool $includeStats = false): array
    {
        $data = $affiliate->toApiArray();
        $data['referral_url'] = $this->getReferralUrl($affiliate);

        $client = $this->findClientById($affiliate->getClientId());
        if ($client instanceof ClientEntity) {
            $data['client'] = [
                'id' => $client->getId(),
                'first_name' => $client->getFirstName(),
                'last_name' => $client->getLastName(),
                'email' => $client->getEmail(),
                'company' => $client->getCompany(),
            ];
        } else {
            $data['client'] = null;
        }

        if ($includeStats) {
            $data['stats'] = $this->getAffiliateStats($affiliate);
        }

        return $data;
    }

    public function toReferralApiArray(AffiliateReferral $referral, bool $maskClientEmail = false): array
    {
        $data = $referral->toApiArray();
        $client = $this->findClientById($referral->getReferredClientId());
        if ($client instanceof ClientEntity) {
            $email = (string) $client->getEmail();
            $data['referred_client'] = [
                'id' => $client->getId(),
                'first_name' => $client->getFirstName(),
                'last_name' => $maskClientEmail ? mb_substr((string) $client->getLastName(), 0, 1) . '.' : $client->getLastName(),
                'email' => $maskClientEmail ? $this->maskEmail($email) : $email,
            ];
        } else {
            $data['referred_client'] = null;
        }

        return $data;
    }

    public function toCommissionApiArray(AffiliateCommission $commission): array
    {
        $data = $commission->toApiArray();
        $affiliate = $this->getAffiliateRepository()->find($commission->getAffiliateId());
        if ($affiliate instanceof Affiliate) {
            $data['affiliate_code'] = $affiliate->getCode();
            $data['affiliate_client_id'] = $affiliate->getClientId();
        }

        return $data;
    }

    public function toPayoutApiArray(AffiliatePayout $payout): array
    {
        $data = $payout->toApiArray();
        $affiliate = $this->getAffiliateRepository()->find($payout->getAffiliateId());
        if ($affiliate instanceof Affiliate) {
            $data['affiliate_code'] = $affiliate->getCode();
            $data['affiliate_client_id'] = $affiliate->getClientId();
            $client = $this->findClientById($affiliate->getClientId());
            if ($client instanceof ClientEntity) {
                $data['client'] = [
                    'id' => $client->getId(),
                    'first_name' => $client->getFirstName(),
                    'last_name' => $client->getLastName(),
                    'email' => $client->getEmail(),
                ];
            }
        }

        return $data;
    }

    // -------------------------------------------------------------------------
    // Promotional Banners Management
    // -------------------------------------------------------------------------

    public function ensureSampleBanners(): void
    {
        $config = $this->di['mod_config']('affiliate');
        $htmlSeeded = is_array($config) && !empty($config['banners_seeded']);
        $imageSeeded = is_array($config) && !empty($config['image_banners_seeded']);
        if ($htmlSeeded && $imageSeeded) {
            return;
        }

        $connection = $this->di['em']->getConnection();
        $existingCount = (int) $connection->fetchOne(
            'SELECT COUNT(id) FROM extension_meta WHERE extension = :ext AND meta_key = :key',
            ['ext' => 'mod_affiliate', 'key' => 'banner']
        );

        if ($existingCount === 0) {
            foreach ($this->getDefaultSampleBanners() as $sample) {
                $meta = (new ExtensionMeta())
                    ->setExtension('mod_affiliate')
                    ->setMetaKey('banner')
                    ->setMetaValue((string) json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->di['em']->persist($meta);
            }
            $this->di['em']->flush();
        } elseif (!$imageSeeded) {
            foreach ($this->getDefaultSampleImageBanners() as $sample) {
                $meta = (new ExtensionMeta())
                    ->setExtension('mod_affiliate')
                    ->setMetaKey('banner')
                    ->setMetaValue((string) json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $this->di['em']->persist($meta);
            }
            $this->di['em']->flush();
        }

        $extensionService = $this->di['mod_service']('extension');
        $currentConfig = $extensionService->getConfig('mod_affiliate');
        if (!is_array($currentConfig)) {
            $currentConfig = [];
        }
        $currentConfig['ext'] = 'mod_affiliate';
        $currentConfig['banners_seeded'] = '1';
        $currentConfig['image_banners_seeded'] = '1';
        $extensionService->setConfig($currentConfig);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDefaultSampleImageBanners(): array
    {
        return [
            [
                'title' => 'Square / Sidebar Banner',
                'dimensions' => '300x250',
                'image_url' => '/modules/Affiliate/assets/banners/banner-300x250.png',
                'alt_text' => '{company_name} - Web Hosting',
                'html_code' => '',
                'sort_order' => 1,
                'active' => true,
            ],
            [
                'title' => 'Social Share Image',
                'dimensions' => '1200x628',
                'image_url' => '/modules/Affiliate/assets/banners/banner-1200x628.png',
                'alt_text' => '{company_name} - Hosting & Cloud Services',
                'html_code' => '',
                'sort_order' => 2,
                'active' => true,
            ],
            [
                'title' => 'Leaderboard Banner',
                'dimensions' => '728x90',
                'image_url' => '/modules/Affiliate/assets/banners/banner-728x90.png',
                'alt_text' => '{company_name} - Reliable Web Hosting',
                'html_code' => '',
                'sort_order' => 3,
                'active' => true,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDefaultSampleBanners(): array
    {
        return $this->getDefaultSampleImageBanners();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getBanners(bool $onlyActive = false, ?Affiliate $affiliate = null): array
    {
        $this->ensureSampleBanners();

        /** @var ExtensionMeta[] $rows */
        $rows = $this->di['em']->getRepository(ExtensionMeta::class)->findBy(
            ['extension' => 'mod_affiliate', 'metaKey' => 'banner'],
            ['id' => 'ASC']
        );

        $referralUrl = $affiliate instanceof Affiliate
            ? $this->getReferralUrl($affiliate)
            : $this->di['url']->link('affiliate/ref/YOUR_CODE');
        $referralCode = $affiliate instanceof Affiliate ? $affiliate->getCode() : 'YOUR_CODE';
        $companyName = $this->getCompanyName();

        $banners = [];
        foreach ($rows as $row) {
            $decoded = json_decode((string) $row->getMetaValue(), true);
            if (!is_array($decoded)) {
                continue;
            }

            $isActive = (bool) ($decoded['active'] ?? true);
            if ($onlyActive && !$isActive) {
                continue;
            }

            $rawImageUrl = (string) ($decoded['image_url'] ?? '');
            $rawHtmlCode = (string) ($decoded['html_code'] ?? '');
            $resolvedImageUrl = $rawImageUrl !== '' ? $this->resolveBannerImageUrl($rawImageUrl) : '';
            $isImageBanner = ($resolvedImageUrl !== '' && trim($rawHtmlCode) === '');
            $rawDimensions = (string) ($decoded['dimensions'] ?? '');
            $dimensionsLabel = preg_replace('/\s*x\s*/i', ' × ', trim($rawDimensions)) ?: $rawDimensions;

            $format = 'HTML';
            if ($isImageBanner) {
                $pathPart = (string) parse_url($resolvedImageUrl, PHP_URL_PATH);
                $ext = strtoupper(pathinfo($pathPart, PATHINFO_EXTENSION));
                $format = in_array($ext, ['PNG', 'JPG', 'JPEG', 'WEBP', 'GIF'], true) ? ($ext === 'JPEG' ? 'JPG' : $ext) : 'IMG';
            }

            $banner = [
                'id' => (int) $row->getId(),
                'title' => (string) ($decoded['title'] ?? 'Banner'),
                'dimensions' => $rawDimensions,
                'dimensions_label' => $dimensionsLabel,
                'format' => $format,
                'image_url' => $rawImageUrl,
                'resolved_image_url' => $resolvedImageUrl,
                'is_image_banner' => $isImageBanner,
                'alt_text' => (string) ($decoded['alt_text'] ?? ''),
                'html_code' => $rawHtmlCode,
                'sort_order' => (int) ($decoded['sort_order'] ?? 10),
                'active' => $isActive,
            ];
            $banner['embed_code'] = $this->renderBannerEmbedCode($banner, $referralUrl, $referralCode, $companyName);
            $banners[] = $banner;
        }

        usort($banners, static fn (array $a, array $b): int => ($a['sort_order'] <=> $b['sort_order']) ?: ($a['id'] <=> $b['id']));

        return $banners;
    }

    /**
     * Validate and save an uploaded banner image file under public/affiliate/banners/.
     *
     * @return array{image_url: string, resolved_image_url: string, dimensions: string}
     */
    public function uploadBannerImage(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            throw new InformationException('Image upload failed or no file was selected.');
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::MAX_BANNER_BYTES) {
            throw new InformationException('Banner image must be smaller than 5 MB.');
        }

        $filesystem = $this->getFilesystem();
        $bytes = $filesystem->readFile($file->getPathname());
        if ($bytes === '' || strlen($bytes) > self::MAX_BANNER_BYTES) {
            throw new InformationException('Banner image must be smaller than 5 MB.');
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if (!is_array($imageInfo) || $imageInfo[0] <= 0 || $imageInfo[1] <= 0 || ($imageInfo[0] * $imageInfo[1]) > self::MAX_BANNER_PIXELS) {
            throw new InformationException('Uploaded file is not a valid image.');
        }

        $allowedMimeTypes = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        $mime = $imageInfo['mime'];
        if (!isset($allowedMimeTypes[$mime])) {
            throw new InformationException('Only PNG, JPG, WEBP, and GIF banner images are allowed.');
        }

        $targetDir = Path::join(PATH_ROOT, 'public', 'affiliate', 'banners');
        $indexGuard = Path::join($targetDir, 'index.html');
        if (!$filesystem->exists($indexGuard)) {
            $filesystem->dumpFile($indexGuard, '');
        }

        $filename = 'banner-' . bin2hex(random_bytes(8)) . '.' . $allowedMimeTypes[$mime];
        $targetPath = Path::join($targetDir, $filename);
        $filesystem->dumpFile($targetPath, $bytes);

        $relativeUrl = '/public/affiliate/banners/' . $filename;

        return [
            'image_url' => $relativeUrl,
            'resolved_image_url' => $this->resolveBannerImageUrl($relativeUrl),
            'dimensions' => sprintf('%dx%d', (int) $imageInfo[0], (int) $imageInfo[1]),
        ];
    }

    public function resolveBannerImageUrl(string $imageUrl): string
    {
        $imageUrl = trim($imageUrl);
        if ($imageUrl === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $imageUrl) === 1) {
            return $imageUrl;
        }

        return $this->di['url']->get(ltrim($imageUrl, '/'));
    }

    public function createBanner(array $data): int
    {
        $payload = $this->validateAndNormalizeBannerPayload($data);
        $meta = (new ExtensionMeta())
            ->setExtension('mod_affiliate')
            ->setMetaKey('banner')
            ->setMetaValue((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $this->di['em']->persist($meta);
        $this->di['em']->flush();

        return (int) $meta->getId();
    }

    public function updateBanner(int $id, array $data): bool
    {
        $meta = $this->requireBannerMeta($id);
        $existing = json_decode((string) $meta->getMetaValue(), true);
        if (!is_array($existing)) {
            $existing = [];
        }
        $previousImageUrl = (string) ($existing['image_url'] ?? '');

        $merged = array_merge($existing, $data);
        $payload = $this->validateAndNormalizeBannerPayload($merged);
        $meta->setMetaValue((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->di['em']->flush();

        if ($previousImageUrl !== '' && $previousImageUrl !== $payload['image_url']) {
            $this->cleanupUploadedBannerFileIfUnused($previousImageUrl, $id);
        }

        return true;
    }

    public function deleteBanner(int $id): bool
    {
        $meta = $this->requireBannerMeta($id);
        $existing = json_decode((string) $meta->getMetaValue(), true);
        $previousImageUrl = is_array($existing) ? (string) ($existing['image_url'] ?? '') : '';

        $this->di['em']->remove($meta);
        $this->di['em']->flush();

        if ($previousImageUrl !== '') {
            $this->cleanupUploadedBannerFileIfUnused($previousImageUrl, $id);
        }

        return true;
    }

    public function renderBannerEmbedCode(array $banner, string $referralUrl, string $referralCode, ?string $companyName = null): string
    {
        $companyName ??= $this->getCompanyName();
        $safeRefUrl = htmlspecialchars($referralUrl, ENT_QUOTES, 'UTF-8');
        $safeRefCode = htmlspecialchars($referralCode, ENT_QUOTES, 'UTF-8');
        $safeCompany = htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8');

        $htmlCode = trim((string) ($banner['html_code'] ?? ''));
        if ($htmlCode !== '') {
            return strtr($htmlCode, [
                '{referral_url}' => $safeRefUrl,
                '{referral_code}' => $safeRefCode,
                '{company_name}' => $safeCompany,
            ]);
        }

        $imageUrl = trim((string) ($banner['resolved_image_url'] ?? $banner['image_url'] ?? ''));
        if ($imageUrl !== '') {
            $resolvedUrl = $this->resolveBannerImageUrl($imageUrl);
            $safeImageUrl = htmlspecialchars($resolvedUrl, ENT_QUOTES, 'UTF-8');
            $rawAlt = trim((string) ($banner['alt_text'] ?? $banner['title'] ?? $companyName));
            $resolvedAlt = strtr($rawAlt, ['{company_name}' => $companyName]);
            $safeAlt = htmlspecialchars($resolvedAlt, ENT_QUOTES, 'UTF-8');

            $dimAttr = '';
            $dimensions = trim((string) ($banner['dimensions'] ?? ''));
            if (preg_match('/^(\d{2,4})\s*x\s*(\d{2,4})$/i', $dimensions, $m) === 1) {
                $dimAttr = sprintf(' width="%d" height="%d"', (int) $m[1], (int) $m[2]);
            }

            return sprintf(
                '<a href="%s" target="_blank" rel="sponsored noopener noreferrer"><img src="%s"%s alt="%s" loading="lazy" style="max-width: 100%%; height: auto;"></a>',
                $safeRefUrl,
                $safeImageUrl,
                $dimAttr,
                $safeAlt
            );
        }

        return sprintf(
            '<a href="%s" target="_blank" rel="noopener sponsored">%s</a>',
            $safeRefUrl,
            htmlspecialchars((string) ($banner['title'] ?? $companyName), ENT_QUOTES, 'UTF-8')
        );
    }

    // -------------------------------------------------------------------------
    // Typed Module Event Listeners
    // -------------------------------------------------------------------------

    #[AsEventListener]
    public function onAfterClientSignUp(AfterClientSignUpEvent $event): void
    {
        if ($event->clientId <= 0) {
            return;
        }

        try {
            $this->attachReferralToClient($event->clientId);
        } catch (\Throwable $e) {
            $this->logError('Affiliate onAfterClientSignUp error: {message}', $e);
        }
    }

    #[AsEventListener]
    public function onAfterAdminClientDelete(AfterAdminClientDeleteEvent $event): void
    {
        if ($event->clientId <= 0) {
            return;
        }

        try {
            $affiliate = $this->getAffiliateRepository()->findOneByClientId($event->clientId);
            if ($affiliate instanceof Affiliate) {
                $this->deleteAffiliate($affiliate);
            }

            $referral = $this->getReferralRepository()->findOneByReferredClientId($event->clientId);
            if ($referral instanceof AffiliateReferral && $referral->getStatus() !== AffiliateReferral::STATUS_INVALID) {
                $referral->setStatus(AffiliateReferral::STATUS_INVALID);
                $this->di['em']->flush();
            }
        } catch (\Throwable $e) {
            $this->logError('Affiliate onAfterAdminClientDelete error: {message}', $e);
        }
    }

    #[AsEventListener]
    public function onAfterAdminInvoicePaymentReceived(AfterAdminInvoicePaymentReceivedEvent $event): void
    {
        if ($event->invoiceId <= 0) {
            return;
        }

        try {
            $this->processPaidInvoice($event->invoiceId);
        } catch (\Throwable $e) {
            $this->logError('Affiliate onAfterAdminInvoicePaymentReceived error: {message}', $e);
        }
    }

    #[AsEventListener]
    public function onAfterAdminInvoiceRefund(AfterAdminInvoiceRefundEvent $event): void
    {
        if ($event->invoiceId <= 0) {
            return;
        }

        try {
            $this->reverseCommissionsForInvoice($event->invoiceId);
        } catch (\Throwable $e) {
            $this->logError('Affiliate onAfterAdminInvoiceRefund error: {message}', $e);
        }
    }

    #[AsEventListener]
    public function onAfterAdminCronRun(AfterAdminCronRunEvent $event): void
    {
        try {
            $this->maturePendingCommissions();
        } catch (\Throwable $e) {
            $this->logError('Affiliate onAfterAdminCronRun error: {message}', $e);
        }
    }

    // -------------------------------------------------------------------------
    // Internal Helpers
    // -------------------------------------------------------------------------

    /**
     * @return array{code: string, click_id: int}|null
     */
    public function readReferralCookie(): ?array
    {
        $raw = null;
        if ($this->di !== null && isset($this->di['request']) && $this->di['request'] instanceof Request) {
            $raw = $this->di['request']->cookies->get(self::COOKIE_NAME);
        }
        if (!is_string($raw) || $raw === '') {
            $raw = $_COOKIE[self::COOKIE_NAME] ?? null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $parts = explode('|', $raw);
        if (count($parts) !== 3) {
            return null;
        }

        [$code, $clickId, $signature] = $parts;
        $expected = hash_hmac('sha256', $code . '|' . $clickId, $this->getSigningSecret());
        if (!hash_equals($expected, $signature)) {
            return null;
        }

        return [
            'code' => $code,
            'click_id' => (int) $clickId,
        ];
    }

    private function setReferralCookie(string $code, int $clickId, int $days): void
    {
        $payload = $code . '|' . $clickId;
        $signature = hash_hmac('sha256', $payload, $this->getSigningSecret());
        $value = $payload . '|' . $signature;
        $expires = time() + ($days * 86400);

        $isSecure = false;
        if ($this->di !== null && isset($this->di['request']) && $this->di['request'] instanceof Request) {
            $isSecure = (bool) Config::getProperty('security.force_https', false) || $this->di['request']->isSecure();
            $this->di['request']->cookies->set(self::COOKIE_NAME, $value);
        }
        $_COOKIE[self::COOKIE_NAME] = $value;

        if ($this->di !== null && isset($this->di['cookie_queue']) && $this->di['cookie_queue'] instanceof CookieQueue) {
            $this->di['cookie_queue']->queue(self::COOKIE_NAME, $value, $expires, '/', null, $isSecure, true, 'Lax');
        }
    }

    private function clearReferralCookie(): void
    {
        unset($_COOKIE[self::COOKIE_NAME]);
        $isSecure = false;
        if ($this->di !== null && isset($this->di['request']) && $this->di['request'] instanceof Request) {
            $isSecure = (bool) Config::getProperty('security.force_https', false) || $this->di['request']->isSecure();
            $this->di['request']->cookies->remove(self::COOKIE_NAME);
        }

        if ($this->di !== null && isset($this->di['cookie_queue']) && $this->di['cookie_queue'] instanceof CookieQueue) {
            $this->di['cookie_queue']->queue(self::COOKIE_NAME, '', time() - 3600, '/', null, $isSecure, true, 'Lax');
        }
    }

    private function requireBannerMeta(int $id): ExtensionMeta
    {
        $meta = $this->di['em']->getRepository(ExtensionMeta::class)->findOneBy([
            'id' => $id,
            'extension' => 'mod_affiliate',
            'metaKey' => 'banner',
        ]);

        if (!$meta instanceof ExtensionMeta) {
            throw new InformationException('Affiliate banner not found.');
        }

        return $meta;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAndNormalizeBannerPayload(array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new InformationException('Banner title is required.');
        }

        $imageUrl = trim((string) ($data['image_url'] ?? ''));
        $htmlCode = trim((string) ($data['html_code'] ?? ''));

        if ($imageUrl === '' && $htmlCode === '') {
            throw new InformationException('Please provide either a Banner Image URL or Custom HTML Code.');
        }

        if ($imageUrl !== '') {
            if (strpbrk($imageUrl, "\r\n") !== false || (!str_starts_with($imageUrl, '/') && preg_match('#^https?://#i', $imageUrl) !== 1)) {
                throw new InformationException('Banner Image URL must start with https://, http://, or /.');
            }
        }

        if ($htmlCode !== '') {
            $htmlCode = $this->sanitizeBannerHtml($htmlCode);
            if ($htmlCode === '' && $imageUrl === '') {
                throw new InformationException('Custom HTML Code did not contain any allowed HTML elements.');
            }
        }

        return [
            'title' => mb_substr($title, 0, 150),
            'dimensions' => mb_substr(trim((string) ($data['dimensions'] ?? '')), 0, 30),
            'image_url' => mb_substr($imageUrl, 0, 500),
            'alt_text' => mb_substr(trim((string) ($data['alt_text'] ?? '')), 0, 200),
            'html_code' => $htmlCode,
            'sort_order' => (int) ($data['sort_order'] ?? 10),
            'active' => !isset($data['active']) || $this->toBool($data['active']),
        ];
    }

    private function sanitizeBannerHtml(string $html): string
    {
        $sentinelUrl = 'https://affiliate-referral-placeholder.invalid/';
        $prepared = str_replace("\0", '', $html);
        $prepared = (string) preg_replace('#<script\b[^>]*>.*?</script>#is', '', $prepared);
        $prepared = (string) preg_replace('#<style\b[^>]*>.*?</style>#is', '', $prepared);
        $prepared = str_replace('{referral_url}', $sentinelUrl, $prepared);

        $config = HtmlSanitizerFactory::createAdapterConfig()
            ->allowLinkSchemes(['http', 'https'])
            ->allowMediaSchemes(['http', 'https'])
            ->allowAttribute('class', '*')
            ->allowAttribute('style', '*')
            ->allowAttribute('target', ['a'])
            ->allowAttribute('rel', ['a'])
            ->allowAttribute('loading', ['img']);

        $sanitized = trim((new HtmlSanitizer($config))->sanitize($prepared));
        $sanitized = (string) preg_replace('/expression\s*\(|javascript\s*:/i', '', $sanitized);

        return str_replace($sentinelUrl, '{referral_url}', $sanitized);
    }

    private function cleanupUploadedBannerFileIfUnused(string $imageUrl, int $excludeMetaId): void
    {
        if (preg_match('#^/public/affiliate/banners/(banner-[a-f0-9]{16}\.(?:png|jpg|webp|gif))$#', $imageUrl, $m) !== 1) {
            return;
        }

        /** @var ExtensionMeta[] $rows */
        $rows = $this->di['em']->getRepository(ExtensionMeta::class)->findBy([
            'extension' => 'mod_affiliate',
            'metaKey' => 'banner',
        ]);
        foreach ($rows as $row) {
            if ((int) $row->getId() === $excludeMetaId) {
                continue;
            }
            $decoded = json_decode((string) $row->getMetaValue(), true);
            if (is_array($decoded) && ($decoded['image_url'] ?? '') === $imageUrl) {
                return;
            }
        }

        $filesystem = $this->getFilesystem();
        $filePath = Path::join(PATH_ROOT, 'public', 'affiliate', 'banners', $m[1]);
        if ($filesystem->exists($filePath)) {
            $filesystem->remove($filePath);
        }
    }

    private function getFilesystem(): Filesystem
    {
        if ($this->di !== null && isset($this->di['filesystem']) && $this->di['filesystem'] instanceof Filesystem) {
            return $this->di['filesystem'];
        }

        return new Filesystem();
    }

    private function getCompanyName(): string
    {
        try {
            $company = $this->di['mod_service']('system')->getCompany();
            $name = trim((string) ($company['name'] ?? ''));
            if ($name !== '') {
                return $name;
            }
        } catch (\Throwable) {
        }

        return 'Our Hosting';
    }

    private function extractOrderRelKey(InvoiceItem $item): int
    {
        if ($item->getOrderId() !== null && $item->getOrderId() > 0) {
            return $item->getOrderId();
        }

        $relId = $item->getRelId();
        if ($relId !== null && is_numeric($relId) && (int) $relId > 0) {
            return (int) $relId;
        }

        return 0;
    }

    private function findClientById(int $clientId): ?ClientEntity
    {
        return $this->di['em']->getRepository(ClientEntity::class)->find($clientId);
    }

    private function validateAffiliateStatus(string $status): string
    {
        $status = strtolower(trim($status));
        if (!in_array($status, Affiliate::ALLOWED_STATUSES, true)) {
            throw new InformationException('Invalid affiliate status.');
        }

        return $status;
    }

    private function validateOptionalPayoutMethod(mixed $method, bool $enforceEnabledConfig = false): ?string
    {
        if ($method === null || trim((string) $method) === '') {
            return null;
        }

        $method = strtolower(trim((string) $method));
        if (!in_array($method, Affiliate::ALLOWED_PAYOUT_METHODS, true)) {
            throw new InformationException('Invalid payout method.');
        }

        if ($enforceEnabledConfig) {
            $config = $this->getConfig();
            if ($method === Affiliate::PAYOUT_METHOD_CREDIT && !$this->toBool($config['allow_credit_payout'] ?? true)) {
                throw new InformationException('Account credit payouts are currently disabled.');
            }
            if ($method === Affiliate::PAYOUT_METHOD_MANUAL && !$this->toBool($config['allow_manual_payout'] ?? true)) {
                throw new InformationException('Manual payouts are currently disabled.');
            }
        }

        return $method;
    }

    private function applyCommissionOverride(Affiliate $affiliate, array $data): void
    {
        $type = isset($data['commission_type']) ? strtolower(trim((string) $data['commission_type'])) : '';
        $rawValue = $data['commission_value'] ?? null;

        if ($type === '' || $rawValue === null || $rawValue === '') {
            $affiliate->setCommissionType(null)->setCommissionValue(null);

            return;
        }

        if (!in_array($type, Affiliate::ALLOWED_COMMISSION_TYPES, true)) {
            throw new InformationException('Invalid commission type.');
        }

        if (!is_numeric($rawValue) || (float) $rawValue < 0) {
            throw new InformationException('Commission value must be a non-negative number.');
        }

        $value = (float) $rawValue;
        if ($type === Affiliate::COMMISSION_TYPE_PERCENTAGE && $value > 100) {
            throw new InformationException('Percentage commission cannot exceed 100%.');
        }

        $affiliate->setCommissionType($type)
            ->setCommissionValue(number_format($value, 4, '.', ''));
    }

    private function getSigningSecret(): string
    {
        $salt = '';

        try {
            $salt = (string) Config::getProperty('info.salt', '');
        } catch (\Throwable) {
        }

        return hash('sha256', 'fossbilling_affiliate_cookie|' . $salt);
    }

    private function hashIp(string $ip): string
    {
        return hash('sha256', trim($ip) . '|' . $this->getSigningSecret());
    }

    /**
     * @return int[]
     */
    private function parseExcludedProductIds(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function maskEmail(string $email): string
    {
        if (!str_contains($email, '@')) {
            return '***';
        }

        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible . '***@' . $domain;
    }

    private function sendAffiliateEmail(string $templateCode, ClientEntity $client, array $vars = []): void
    {
        try {
            $emailService = $this->di['mod_service']('email');
            $emailService->sendTemplate(array_merge($vars, [
                'code' => $templateCode,
                'to_client' => $client->getId(),
            ]));
        } catch (\Throwable $e) {
            $this->logError("Affiliate email ({$templateCode}) send error: {message}", $e);
        }
    }

    private function logError(string $message, \Throwable $exception): void
    {
        if ($this->di !== null && isset($this->di['logger'])) {
            $this->di['logger']->error($message, ['message' => $exception->getMessage()]);

            return;
        }

        error_log(strtr($message, ['{message}' => $exception->getMessage()]));
    }
}
