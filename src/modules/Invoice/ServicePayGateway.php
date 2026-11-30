<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Invoice;

use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Repository\PayGatewayRepository;
use Doctrine\DBAL\LockMode;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\RowLock;
use FOSSBilling\Core\Sanitizer\GatewaySvgSanitizer;
use FOSSBilling\Core\Extension\Contract\Payment\CheckoutUrls;
use FOSSBilling\Core\Extension\Contract\Payment\ContextAware;
use FOSSBilling\Core\Extension\Contract\Payment\Gateway;
use FOSSBilling\Core\Extension\Contract\Payment\SupportsSubscriptions;
use FOSSBilling\Core\Extension\Contract\Payment\ValidatesSettings;
use FOSSBilling\Extension\ExtensionType;
use FOSSBilling\Extension\Manifest;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

class ServicePayGateway implements InjectionAwareInterface
{
    private const int MAX_LOGO_BYTES = 2 * 1024 * 1024;
    private const int MAX_LOGO_PIXELS = 4_000_000;

    /**
     * Sent by the admin UI in place of a secret config field's value to mean
     * "keep the currently stored value". Blank input means the same thing;
     * this sentinel exists only for clients that can't send an empty string.
     */
    public const string CREDENTIAL_KEEP_SENTINEL = '__KEEP__';

    protected ?\Pimple\Container $di = null;

    protected PayGatewayRepository $payGatewayRepository;

    public function __construct(private ?Filesystem $filesystem = null)
    {
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
        $this->payGatewayRepository = $di['em']->getRepository(PayGateway::class);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getPayGatewayRepository(): PayGatewayRepository
    {
        return $this->payGatewayRepository;
    }

    /**
     * @return mixed[]
     */
    public function getPairs(): array
    {
        $sql = 'SELECT id, gateway, name
            FROM pay_gateway';

        $rows = $this->di['em']->getConnection()->fetchAllAssociative($sql);
        $result = [];
        foreach ($rows as $row) {
            $result[$row['id']] = $row['name'];
        }

        return $result;
    }

    /**
     * @return mixed[]
     */
    public function getAvailable(): array
    {
        $sql = 'SELECT id, gateway, name
            FROM pay_gateway';

        $rows = $this->di['em']->getConnection()->fetchAllAssociative($sql);
        $exists = [];
        foreach ($rows as $row) {
            $exists[$row['gateway']] = $row['name'];
        }

        $adapters = [];
        foreach ($this->di['extension_locator']->listInstalled(ExtensionType::Gateway) as $adapter) {
            if (!array_key_exists($adapter, $exists)) {
                $adapters[] = $adapter;
            }
        }

        return $adapters;
    }

    public function install($code): bool
    {
        $available = $this->getAvailable();
        if (!in_array($code, $available)) {
            throw new \FOSSBilling\Core\Exception\BaseException('Payment gateway is not available for installation.');
        }

        $new = new PayGateway();
        $new->setName($code);
        $new->setGateway($code);
        $new->setEnabled(false);
        $new->setAcceptedCurrencies(null);
        $new->setTestMode(false);
        $new->setConfig(null);
        $this->di['em']->persist($new);
        $this->di['em']->flush();

        $this->di['logger']->info('Installed new payment gateway {code}', ['code' => $code]);

        return true;
    }

    public function toApiArray(PayGateway $model, $deep = false, $identity = null): array
    {
        [$single, $recurrent] = $this->_getAllowTuple($model);

        $result = [
            'id' => $model->getId(),
            'code' => $model->getGateway(),
            'title' => $model->getName(),
            'allow_single' => $model->isAllowSingle(),
            'allow_recurrent' => $model->isAllowRecurrent(),
            'accepted_currencies' => $this->getAcceptedCurrencies($model),
        ];

        if ($identity instanceof \Box\Mod\Staff\Entity\Admin) {
            $config = $model->getConfig() ?? [];
            $secretFields = $this->getSecretFields($model);
            foreach ($secretFields as $field) {
                $value = $config[$field] ?? null;
                $config[$field] = null;
                $config[$field . '_set'] = $value !== null && $value !== '';
            }

            $result['supports_one_time_payments'] = $single;
            $result['supports_subscriptions'] = $recurrent;
            $result['config'] = $config;
            $result['secret_fields'] = $secretFields;
            $result['form'] = $this->getFormElements($model);
            $result['description'] = $this->getDescription($model);
            $result['enabled'] = $model->isEnabled();
            $result['test_mode'] = $model->isTestMode();
            $result['callback'] = $this->getCallbackUrl($model);
            $result['custom_logo_url'] = $this->getCustomLogoUrl($model);
            $result['custom_logo_avif_url'] = $this->getCustomLogoUrl($model, true);
        }

        return $result;
    }

    /**
     * Config field names for this gateway whose stored values must be hidden in
     * the API and admin UI: the settings its manifest marks `secret`.
     *
     * @return string[]
     */
    public function getSecretFields(PayGateway $model): array
    {
        $secrets = [];
        try {
            $settings = $this->manifestFor($model)->settings;
            foreach ($settings as $field) {
                if (!empty($field['secret'])) {
                    $secrets[] = (string) $field['name'];
                }
            }
        } catch (\Throwable) {
            // The gateway is not installed as a new bundle; fall back to legacy adapters.
            try {
                $class = $this->getAdapterClassName($model);
                if (is_callable($class . '::getSecretFields')) {
                    $declared = $class::getSecretFields();
                    $secrets = array_merge($secrets, $declared);
                }
            } catch (\FOSSBilling\Core\Exception\BaseException) {
                // Gateway adapter could not be resolved; fall back to the form's own 'secret' flags below.
            }
            // Legacy form secret flags
            try {
                $form = $this->getAdapterConfig($model)['form'] ?? [];
                if (is_array($form)) {
                    foreach ($form as $name => $element) {
                        $options = $element[1] ?? [];
                        if (!empty($options['secret'])) {
                            $secrets[] = (string) $name;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        return array_values(array_unique([...$secrets, ...$this->secretCodec()->names($model->getConfig() ?? [])]));
    }

    private function secretCodec(): \FOSSBilling\Core\Security\SecretFields
    {
        return new \FOSSBilling\Core\Security\SecretFields($this->di['crypt']);
    }

    public function migrateConfigSecrets(bool $onlyPlaintext = false): void
    {
        foreach ($this->getPayGatewayRepository()->findAll() as $model) {
            $stored = $model->getConfig() ?? [];

            try {
                $fields = $this->getSecretFields($model);
            } catch (\FOSSBilling\Core\Exception\BaseException) {
                $this->di['logger']->warning('Credential encryption deferred for unavailable gateway adapter #{id}', ['id' => $model->getId()]);

                continue;
            }
            // Plaintext rows are the durable deferred work. Cron retries them after an adapter returns.
            $protected = $onlyPlaintext
                ? array_replace($stored, $this->secretCodec()->store(array_filter($stored, is_string(...)), $fields))
                : $this->secretCodec()->store($stored, $fields);
            if ($protected !== $stored) {
                $model->setConfig($protected);
            }
        }
        $this->di['em']->flush();
    }

    public function copy(PayGateway $model): int
    {
        $new = new PayGateway();
        $new->setName($model->getName() . ' (Copy)');
        $new->setGateway($model->getGateway());
        $new->setEnabled(false);
        $new->setAcceptedCurrencies($model->getAcceptedCurrencies());
        $new->setTestMode($model->isTestMode());
        $new->setConfig($model->getConfig());
        $new->setCustomLogo($model->getCustomLogo());
        $this->di['em']->persist($new);
        $this->di['em']->flush();
        $newId = (int) $new->getId();
        $this->di['logger']->info('Copied payment gateway #{gateway_id} - {gateway}', ['gateway_id' => $newId, 'gateway' => $model->getGateway()]);

        return $newId;
    }

    public function update(PayGateway $model, array $data, ?UploadedFile $file = null): bool
    {
        $existingConfig = $model->getConfig() ?? [];
        $mergedConfig = $existingConfig;
        $secretFields = [];
        if (isset($data['config']) && is_array($data['config'])) {
            $secretFields = $this->getSecretFields($model);
            foreach ($data['config'] as $key => $value) {
                $mergedConfig[$key] = in_array($key, $secretFields, true)
                    ? $this->normalizeSecretValue($key, $value, $existingConfig[$key] ?? null, $model)
                    : $value;
            }
            if (array_key_exists('fee', $data['config'])) {
                $mergedConfig['fee'] = ServiceGatewayFees::clean(is_array($data['config']['fee']) ? $data['config']['fee'] : []);
            }
        }

        $customLogo = $model->getCustomLogo();
        $logoChanged = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['remove_custom_logo'] ?? false) || $file !== null || (!empty($data['logo_url']));
        if (\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['remove_custom_logo'] ?? false)) {
            $customLogo = null;
        } elseif ($file !== null) {
            $customLogo = $this->storeUploadedLogo($file);
        } elseif (array_key_exists('logo_url', $data) && $data['logo_url'] !== '') {
            $customLogo = $this->importGatewayLogo($data['logo_url']);
        }

        $this->withGatewayTransaction(function () use ($model, $data, $customLogo, $logoChanged, $mergedConfig): void {
            $replacementId = isset($data['replacement_id']) && $data['replacement_id'] !== '' ? (int) $data['replacement_id'] : null;
            if ($model->getId() !== null) {
                $this->lockGatewayRows([$model->getId(), $replacementId]);
                $this->di['em']->refresh($model, LockMode::PESSIMISTIC_WRITE);
            }
            $wasEnabled = $model->isEnabled();
            $newEnabled = isset($data['enabled']) ? (bool) $data['enabled'] : $wasEnabled;
            $newTestMode = isset($data['test_mode']) ? (bool) $data['test_mode'] : $model->isTestMode();
            if ($newEnabled) {
                $this->validateGatewayConfig($model, $this->secretCodec()->reveal($mergedConfig), $newTestMode);
            }
            // Validate and move unpaid invoices before disabling the gateway.
            // Any failure rolls back both migration and gateway configuration.
            if ($wasEnabled && !$newEnabled) {
                $this->moveUnpaidInvoicesLocked((int) $model->getId(), $replacementId);
            }

            $model->setName($data['title'] ?? $model->getName());
            if ($logoChanged) {
                $model->setCustomLogo($customLogo);
            }
            if (isset($data['config']) && is_array($data['config'])) {
                $model->setConfig($this->secretCodec()->store($mergedConfig, $this->getSecretFields($model)));
            }
            if (isset($data['accepted_currencies']) && is_array($data['accepted_currencies'])) {
                $model->setAcceptedCurrencies($data['accepted_currencies']);
            }
            $model->setEnabled($newEnabled);
            $model->setAllowSingle((bool) ($data['allow_single'] ?? $model->isAllowSingle()));
            $model->setAllowRecurrent((bool) ($data['allow_recurrent'] ?? $model->isAllowRecurrent()));
            $model->setTestMode($newTestMode);
            $this->di['em']->flush();
        });

        $this->di['logger']->info('Updated payment gateway {model_gateway}', ['model_gateway' => $model->getGateway()]);

        return true;
    }

    /**
     * Move a gateway's unpaid invoices to an enabled replacement, re-pricing
     * each one's fee line. Throws when unpaid invoices exist without a valid
     * replacement.
     */
    public function moveUnpaidInvoices(int $gatewayId, ?int $replacementId): void
    {
        $this->withGatewayTransaction(fn () => $this->moveUnpaidInvoicesLocked($gatewayId, $replacementId));
    }

    private function withGatewayTransaction(callable $action): void
    {
        $connection = $this->di['em']->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
        $isolation = $mysql ? $connection->getTransactionIsolation() : null;
        if ($connection->isTransactionActive()) {
            if ($mysql && $isolation !== \Doctrine\DBAL\TransactionIsolationLevel::READ_COMMITTED) {
                throw new \FOSSBilling\Core\Exception\InformationException('Gateway changes require a fresh READ COMMITTED transaction. Retry the whole operation outside the current transaction.');
            }
            $this->di['em']->wrapInTransaction($action);

            return;
        }
        if ($mysql) {
            $connection->setTransactionIsolation(\Doctrine\DBAL\TransactionIsolationLevel::READ_COMMITTED);
        }

        try {
            $this->di['em']->wrapInTransaction($action);
        } finally {
            if ($mysql) {
                $connection->setTransactionIsolation($isolation);
            }
        }
    }

    private function moveUnpaidInvoicesLocked(int $gatewayId, ?int $replacementId): void
    {
        $this->lockGatewayRows([$gatewayId, $replacementId]);
        $invoiceRepository = $this->di['em']->getRepository(Invoice::class);
        $invoices = $invoiceRepository->findUnpaidByGatewayId($gatewayId);
        if ($invoices === []) {
            return;
        }

        $replacement = $replacementId !== null && $replacementId !== $gatewayId
            ? $this->di['em']->getRepository(PayGateway::class)->find($replacementId)
            : null;
        if ($replacement instanceof PayGateway) {
            $this->di['em']->refresh($replacement, LockMode::PESSIMISTIC_WRITE);
        }
        if (!$replacement instanceof PayGateway || !$replacement->isEnabled()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Choose an enabled gateway for the unpaid invoices of this gateway.');
        }

        $feesService = $this->di['mod_service']('Invoice', 'GatewayFees');
        foreach ($invoices as $invoice) {
            $moveInvoice = function () use ($invoiceRepository, $invoice, $gatewayId, $replacement, $feesService): void {
                $state = $invoiceRepository->lockAndGetState((int) $invoice->getId());
                if ($state === null || $state['status'] !== Invoice::STATUS_UNPAID) {
                    return;
                }
                // A plain refresh can reuse an older MySQL transaction snapshot.
                $this->di['em']->refresh($invoice, LockMode::PESSIMISTIC_WRITE);
                // Selection may precede a concurrent payment or gateway change.
                if ($invoice->getStatus() !== Invoice::STATUS_UNPAID || $invoice->getGateway()?->getId() !== $gatewayId) {
                    return;
                }
                if (PendingPayments::forInvoice($this->di['em']->getConnection(), (int) $invoice->getId()) !== null) {
                    throw new \FOSSBilling\Core\Exception\InformationException('A payment is still clearing on this gateway. Retry the gateway change after it settles.');
                }
                $invoice->setGateway($replacement);
                $this->di['em']->persist($invoice);
                $this->di['em']->flush();
                $feesService->apply($invoice, $replacement);
            };
            $moveInvoice();
        }

        $this->di['logger']->info('Moved {count} unpaid invoices from gateway #{gateway_id} to gateway #{replacement_id}', ['count' => count($invoices), 'gateway_id' => $gatewayId, 'replacement_id' => $replacementId]);
    }

    /** Gateway rows precede invoice locks; every updater uses the same ID order. */
    private function lockGatewayRows(array $ids): void
    {
        $ids = array_unique(array_filter($ids, static fn (?int $id): bool => $id !== null && $id > 0));
        sort($ids, SORT_NUMERIC);
        $connection = $this->di['em']->getConnection();
        foreach ($ids as $id) {
            $connection->fetchOne('SELECT id FROM pay_gateway WHERE id = ?' . RowLock::suffix($connection), [$id]);
        }
    }

    /**
     * Validate that a gateway's settings would be accepted, before persisting
     * an "enabled" update: the manifest's `settings` schema is checked first
     * (required fields for the chosen enabled/test-mode combination), then
     * the adapter's own ValidatesSettings capability, if it implements one,
     * gets a chance to enforce cross-field rules the schema can't express.
     *
     * This replaces the old `new $class($config)` inside a try/catch, which
     * offered no useful error beyond whatever the constructor happened to
     * throw.
     */
    private function validateGatewayConfig(PayGateway $model, array $config, bool $testMode): void
    {
        $class = $this->getAdapterClassName($model);
        if (!class_exists($class)) {
            return;
        }

        try {
            try {
                $manifest = $this->manifestFor($model);
                $this->validateSettingsAgainstSchema($manifest->settings, $config, $testMode);

                $instance = new $class($config);
                if ($instance instanceof ValidatesSettings) {
                    $instance->validateSettings($config);
                }
            } catch (\FOSSBilling\Core\Extension\Contract\Payment\Exception $e) {
                throw new \FOSSBilling\Core\Exception\BaseException($e->getMessage(), null, 819);
            }

            // BC for legacy adapters (PayPalEmail, PayPalAutoPay) which validate via constructor.
            $adapterConfig = $config;
            $adapterConfig['test_mode'] = $testMode;
            new $class($adapterConfig);
        } catch (\Payment_Exception $e) {
            throw new \FOSSBilling\Core\Exception\BaseException($e->getMessage(), null, 819);
        } catch (\Throwable $e) {
            throw new \FOSSBilling\Core\Exception\BaseException('Payment gateway configuration error: ' . $e->getMessage(), null, 819);
        }
    }

    /**
     * @param list<array<string, mixed>> $fields
     */
    private function validateSettingsAgainstSchema(array $fields, array $config, bool $testMode): void
    {
        $context = ['enabled' => true, 'test_mode' => $testMode];

        foreach ($fields as $field) {
            $name = (string) $field['name'];
            $value = $config[$name] ?? null;

            if ($this->isSettingsFieldRequired($field, $context) && ($value === null || $value === '')) {
                throw new \FOSSBilling\Core\Exception\BaseException('Payment gateway configuration error: :field is required', [':field' => $field['label'] ?? $name]);
            }
        }
    }

    /**
     * @param array<string, mixed> $field
     * @param array<string, bool>  $context
     */
    private function isSettingsFieldRequired(array $field, array $context): bool
    {
        if (isset($field['required_when']) && is_array($field['required_when'])) {
            foreach ($field['required_when'] as $key => $expected) {
                if (($context[$key] ?? null) !== $expected) {
                    return false;
                }
            }

            return true;
        }

        return (bool) ($field['required'] ?? false);
    }

    /**
     * Returns the value to store for a secret config field. Blank, whitespace-only
     * or {@see CREDENTIAL_KEEP_SENTINEL} inputs preserve the existing value;
     * everything else replaces it. A successful rotation is logged (the value
     * itself is never logged).
     */
    private function normalizeSecretValue(string $field, mixed $incoming, mixed $existing, PayGateway $model): mixed
    {
        if ($incoming === null || !is_scalar($incoming)) {
            return $existing;
        }

        $incoming = (string) $incoming;

        if (trim($incoming) === '' || $incoming === self::CREDENTIAL_KEEP_SENTINEL) {
            return $existing;
        }

        if ($incoming !== $existing) {
            $adminId = $this->di['loggedin_admin']->getId() ?? 'unknown';
            $this->di['logger']->info('Rotated {field} for payment gateway {gateway_id} by admin {admin_id}', ['field' => $field, 'gateway_id' => (string) $model->getId(), 'admin_id' => (string) $adminId]);
        }

        return $incoming;
    }

    public function delete(PayGateway $model): bool
    {
        $id = (int) $model->getId();

        if ($this->di['em']->getRepository(Invoice::class)->existsByGatewayId($id)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove payment gateway with existing invoices');
        }

        if ($this->di['em']->getRepository(Subscription::class)->existsByGatewayId($id)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove payment gateway with existing subscriptions');
        }

        if ($this->di['em']->getRepository(Transaction::class)->existsByGatewayId($id)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove payment gateway with existing transactions');
        }

        // These rows are only caches with no standalone meaning once their
        // gateway is gone. The entity mappings declare onDelete CASCADE, but
        // the schema has never had real foreign keys, so nothing cascades
        // for them - delete them explicitly to avoid orphaned rows.
        $connection = $this->di['em']->getConnection();
        $connection->executeStatement('DELETE FROM pay_gateway_customer WHERE pay_gateway_id = ?', [$id]);
        $connection->executeStatement('DELETE FROM pay_gateway_product WHERE pay_gateway_id = ?', [$id]);

        $this->di['em']->remove($model);
        $this->di['em']->flush();
        $this->di['logger']->info('Removed payment gateway {id}', ['id' => $id]);

        return true;
    }

    /**
     * @return mixed[]
     */
    public function getActive(array $data): array
    {
        $format = $data['format'] ?? null;

        $gateways = $this->payGatewayRepository->findEnabledOrderedByIdDesc();
        $result = [];
        foreach ($gateways as $gtw) {
            if ($format == 'pairs') {
                $result[$gtw->getId()] = $gtw->getName();
            } else {
                $gateway = $this->toApiArray($gtw);
                $config = $this->getAdapterConfig($gtw);

                if (!empty($config['logo'])) {
                    $gateway['logo'] = $config['logo'];
                    $gateway['logo']['logo'] = $this->resolveGatewayLogo($config['logo'], $gtw->getGateway());
                } else {
                    // Templates read gtw.logo.logo/height/width unconditionally,
                    // so always provide the key even when the adapter ships no logo.
                    $gateway['logo'] = [
                        'logo' => $this->resolveGatewayLogo([], $gtw->getGateway()),
                        'height' => '50px',
                        'width' => '50px',
                    ];
                }

                if (($customLogoUrl = $this->getCustomLogoUrl($gtw)) !== null) {
                    // Custom images keep their aspect ratio; width follows the adapter size, height capped in templates.
                    $height = $gateway['logo']['height'] ?? '50px';
                    $width = $gateway['logo']['width'] ?? '150px';
                    $gateway['logo'] = ['logo' => $customLogoUrl, 'avif' => $this->getCustomLogoUrl($gtw, true), 'height' => $height, 'width' => $width, 'custom' => true];
                }

                $result[] = $gateway;
            }
        }

        return $result;
    }


    private function getCustomLogoUrl(PayGateway $model, bool $avif = false): ?string
    {
        $filename = $model->getCustomLogo();
        if ($avif) {
            if ($filename === null || !str_ends_with($filename, '.png')) {
                return null;
            }
            $filename = substr($filename, 0, -4) . '.avif';
        }
        if ($filename === null || !preg_match('/\A[a-f0-9]{64}\.(?:png|jpg|webp|avif|svg)\z/', $filename)
            || !$this->filesystem->exists(Path::join(PATH_ROOT, 'public', 'gateways', 'custom', $filename))) {
            return null;
        }

        return $this->di['url']->link('/public/gateways/custom/' . $filename);
    }

    /** Import once; client pages always use the stored local image. */
    private function importGatewayLogo(mixed $url): string
    {
        if (!is_string($url) || strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)
            || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            throw new \FOSSBilling\Core\Exception\InformationException('Enter a valid HTTP or HTTPS image URL without credentials.');
        }

        $client = new NoPrivateNetworkHttpClient($this->di['http_client']);
        $response = null;

        try {
            $response = $client->request('GET', $url, [
                'max_redirects' => 3,
                'timeout' => 5,
                'max_duration' => 10,
                'on_progress' => static function (int $downloaded, int $size): void {
                    if ($downloaded > self::MAX_LOGO_BYTES || $size > self::MAX_LOGO_BYTES) {
                        throw new TransportException('Payment gateway image is too large.');
                    }
                },
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new \FOSSBilling\Core\Exception\InformationException('Could not download the payment gateway image.');
            }
            $bytes = '';
            foreach ($client->stream($response) as $chunk) {
                $bytes .= $chunk->getContent();
                if (strlen($bytes) > self::MAX_LOGO_BYTES) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Payment gateway images must be no larger than 2 MB.');
                }
            }
        } catch (ExceptionInterface) {
            throw new \FOSSBilling\Core\Exception\InformationException('Could not download the payment gateway image. Use a publicly accessible image URL, no larger than 2 MB.');
        } finally {
            $response?->cancel();
        }

        return $this->storeGatewayLogo($bytes);
    }

    private function storeUploadedLogo(UploadedFile $file): string
    {
        if (!$file->isValid()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Payment gateway image upload failed.');
        }
        if ($file->getSize() > self::MAX_LOGO_BYTES) {
            throw new \FOSSBilling\Core\Exception\InformationException('Payment gateway images must be no larger than 2 MB.');
        }

        return $this->storeGatewayLogo($this->filesystem->readFile($file->getPathname()));
    }

    private function storeGatewayLogo(string $bytes): string
    {
        if (strlen($bytes) > self::MAX_LOGO_BYTES) {
            throw new \FOSSBilling\Core\Exception\InformationException('Payment gateway images must be no larger than 2 MB.');
        }

        $avif = null;
        $image = @getimagesizefromstring($bytes);
        $extension = $image === false ? null : match ($image['mime']) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
            default => null,
        };
        if ($image === false) {
            $bytes = GatewaySvgSanitizer::sanitize($bytes);
            $extension = 'svg';
        } elseif ($extension === null || $image[0] <= 0 || $image[1] <= 0 || $image[0] * $image[1] > self::MAX_LOGO_PIXELS) {
            throw new \FOSSBilling\Core\Exception\InformationException('Use a PNG, JPEG, WebP, AVIF, or SVG image with no more than 4 million pixels.');
        } else {
            [$bytes, $extension, $avif] = $this->normalizeRasterLogo($bytes, $extension);
        }
        if (strlen($bytes) > self::MAX_LOGO_BYTES || ($avif !== null && strlen($avif) > self::MAX_LOGO_BYTES)) {
            throw new \FOSSBilling\Core\Exception\InformationException('The processed payment gateway image exceeds 2 MB. Use a smaller image.');
        }

        // Gateway copies share stored images.
        $basename = hash('sha256', $bytes);
        $filename = $basename . '.' . $extension;
        $this->filesystem->dumpFile(Path::join(PATH_ROOT, 'public', 'gateways', 'custom', $filename), $bytes);
        if ($avif !== null) {
            $this->filesystem->dumpFile(Path::join(PATH_ROOT, 'public', 'gateways', 'custom', $basename . '.avif'), $avif);
        }

        return $filename;
    }

    /** @return array{string, string, ?string} PNG fallback (or unsupported original), extension, optional AVIF. */
    private function normalizeRasterLogo(string $bytes, string $extension): array
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
            return [$bytes, $extension, null];
        }
        $type = match ($extension) {
            'png' => IMG_PNG,
            'jpg' => IMG_JPG,
            'webp' => IMG_WEBP,
            'avif' => IMG_AVIF,
            default => throw new \LogicException('Unsupported raster image format.'),
        };
        if (!(imagetypes() & $type) || !(imagetypes() & IMG_PNG)) {
            return [$bytes, $extension, null];
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new \FOSSBilling\Core\Exception\InformationException('Could not decode the payment gateway image.');
        }
        imagepalettetotruecolor($image);
        imagesavealpha($image, true);
        $png = $this->encodeRasterLogo($image, 'imagepng', 6);
        $avif = function_exists('imageavif') && (imagetypes() & IMG_AVIF)
            ? $this->encodeRasterLogo($image, 'imageavif', 80)
            : null;

        return [$png, 'png', $avif];
    }

    private function encodeRasterLogo(\GdImage $image, string $encoder, int $quality): string
    {
        ob_start();

        try {
            if (!@$encoder($image, null, $quality) || ob_get_length() === 0) {
                throw new \FOSSBilling\Core\Exception\InformationException('Could not process the payment gateway image.');
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function resolveGatewayLogo(array $logoConfig, ?string $gateway = null): string
    {
        $filename = $logoConfig['logo'] ?? $logoConfig['file'] ?? 'default.png';
        $encodedFilename = implode('/', array_map(rawurlencode(...), explode('/', $filename)));

        if ($gateway !== null && $gateway !== '') {
            // New self-contained extensions first.
            try {
                $extensionPath = Path::join(ExtensionType::Gateway->pathFor($gateway), $filename);
                if ($this->filesystem->exists($extensionPath)) {
                    return $this->di['url']->link(sprintf('/extensions/%s/%s/%s', ExtensionType::Gateway->value, $gateway, $encodedFilename));
                }
            } catch (\Throwable) {
            }
            $nestedPath = Path::join(PATH_LIBRARY, 'Payment', 'Adapter', $gateway, $filename);
            if ($this->filesystem->exists($nestedPath)) {
                return $this->di['url']->link("/library/Payment/Adapter/{$gateway}/{$encodedFilename}");
            }
        }

        $libraryPath = Path::join(PATH_LIBRARY, 'Payment', 'Adapter', $filename);
        $publicPath = Path::join(PATH_ROOT, 'public', 'gateways', $filename);

        if ($this->filesystem->exists($libraryPath)) {
            return $this->di['url']->link("/library/Payment/Adapter/{$encodedFilename}");
        }

        if ($this->filesystem->exists($publicPath)) {
            return $this->di['url']->link("/public/gateways/{$encodedFilename}");
        }

        return $this->di['url']->link('/public/gateways/default.png');
    }

    public function canPerformRecurrentPayment(PayGateway $model): bool
    {
        return $model->isAllowRecurrent();
    }

    public function canPerformSinglePayment(PayGateway $model): bool
    {
        return $model->isAllowSingle();
    }

    /**
     * Whether the gateway settles payments through explicit admin approval
     * instead of a verifiable gateway callback.
     *
     * Read from the gateway's manifest rather than from its class, so a
     * misconfigured automated gateway (missing API keys) still reports its
     * capability. An unknown or unreadable gateway defaults to automated handling.
     */
    public static function isManualApprovalGateway(?string $code): bool
    {
        if ($code === null || preg_match('/\A[A-Za-z0-9_]+\z/', $code) !== 1) {
            return false;
        }

        try {
            return Manifest::fromDirectory(ExtensionType::Gateway->pathFor($code), $code, ExtensionType::Gateway)->manualApproval;
        } catch (\FOSSBilling\Core\Exception\InformationException) {
            return false;
        }
    }

    public function getPaymentAdapter(PayGateway $pg, ?Invoice $model = null, $optional = []): object
    {
        $config = $this->secretCodec()->reveal($pg->getConfig() ?? []);
        $config['test_mode'] = $pg->isTestMode();
        $config['gateway_id'] = (int) $pg->getId();

        $class = $this->getAdapterClassName($pg);

        if (!class_exists($class)) {
            throw new \FOSSBilling\Core\Exception\BaseException('Payment gateway :adapter was not found.', [':adapter' => $class]);
        }

        // New contract gateways receive return/cancel/callback via CheckoutRequest::$urls,
        // not smuggled settings. Old adapters (PayPalEmail, PayPalAutoPay) still
        // need them in the constructor array until migrated.
        if (is_a($class, Gateway::class, true)) {
            $adapter = new $class($config);

            // Gateways built against the payment contract get the narrow context.
            // Those still using the container get it until they are migrated.
            if ($adapter instanceof ContextAware) {
                $adapter->setContext(new PaymentContext($this->di));
            } elseif (method_exists($adapter, 'setDi')) {
                $adapter->setDi($this->di);
            }

            return $adapter;
        }

        // Legacy path below.
        $defaults = [];
        $defaults['auto_redirect'] = $optional['auto_redirect'] ?? false;
        $defaults['return_url'] = $this->getReturnUrl($pg, $model);
        $defaults['cancel_url'] = $this->getCancelUrl($pg, $model);
        $defaults['notify_url'] = $this->getCallbackUrl($pg, $model);
        $defaults['redirect_url'] = $this->getCallbackRedirect($pg, $model);
        $defaults['continue_shopping_url'] = $this->di['url']->link('/order');
        $defaults['single_page'] = true;
        if ($model instanceof Invoice) {
            $defaults['thankyou_url'] = $this->getPaymentReturnUrl($model, 'thankyou');
            $defaults['invoice_url'] = $this->di['url']->link("/invoice/{$model->getHash()}");
        }
        $defaults['logo'] = null;

        $config = array_merge($config, $defaults);

        $adapter = new $class($config);

        if (method_exists($adapter, 'setDi')) {
            $adapter->setDi($this->di);
        }

        return $adapter;
    }

    /**
     * The return/cancel/callback URLs a Gateway-typed adapter receives via
     * CheckoutRequest::$urls for a specific checkout.
     */
    public function getCheckoutUrls(PayGateway $pg, Invoice $model): CheckoutUrls
    {
        return new CheckoutUrls(
            return: $this->getReturnUrl($pg, $model),
            cancel: $this->getCancelUrl($pg, $model),
            callback: $this->getCallbackRedirect($pg, $model),
        );
    }

    /**
     * @return mixed[]
     */
    private function legacyUrlConfig(PayGateway $pg, ?Invoice $model, array $optional): array
    {
        $defaults = [];
        $defaults['auto_redirect'] = $optional['auto_redirect'] ?? false;
        $defaults['return_url'] = $this->getReturnUrl($pg, $model);
        $defaults['cancel_url'] = $this->getCancelUrl($pg, $model);
        $defaults['notify_url'] = $this->getCallbackUrl($pg, $model);
        $defaults['redirect_url'] = $this->getCallbackRedirect($pg, $model);
        $defaults['continue_shopping_url'] = $this->di['url']->link('/order');
        $defaults['single_page'] = true;
        if ($model instanceof Invoice) {
            $defaults['thankyou_url'] = $this->getPaymentReturnUrl($model, 'thankyou');
            $defaults['invoice_url'] = $this->di['url']->link("/invoice/{$model->getHash()}");
        }
        $defaults['logo'] = null;

        return $defaults;
    }

    /**
     * Whether this gateway can take a recurring payment and, separately, can
     * take a one-time payment. `supports_one_time_payments` no longer gates
     * anything — implementing Gateway (or, on the legacy path, `getHtml()`)
     * is itself the claim that one-time payments work. `supports_subscriptions`
     * is `instanceof SupportsSubscriptions`, checked against the class
     * without constructing it, so listing gateways never has to run one.
     */
    private function _getAllowTuple(PayGateway $model): array
    {
        $class = $this->getAdapterClassName($model);
        $recurrent = class_exists($class) && is_a($class, SupportsSubscriptions::class, true);

        return [true, $recurrent];
    }

    public function getAdapterConfig(PayGateway $pg): array
    {
        $class = $this->getAdapterClassName($pg);

        if (!class_exists($class)) {
            throw new \FOSSBilling\Core\Exception\BaseException('Payment gateway :adapter was not found', [':adapter' => $pg->getGateway()]);
        }

        $manifest = $this->manifestFor($pg);

        return [
            'description' => $manifest->description,
            'form' => $manifest->settings,
            'logo' => $manifest->logo,
            'embeddable' => $manifest->embeddable,
        ];
    }

    private function manifestFor(PayGateway $pg): Manifest
    {
        return $this->di['extension_locator']->manifest(ExtensionType::Gateway, (string) $pg->getGateway());
    }

    public function getAdapterClassName(PayGateway $pg): string
    {
        $gateway = $pg->getGateway();
        if ($gateway === null || $gateway === '') {
            throw new \FOSSBilling\Core\Exception\BaseException('Payment gateway :adapter was not found', [':adapter' => '']);
        }

        return $this->di['extension_locator']->resolveClass(ExtensionType::Gateway, $gateway);
    }

    public function getAcceptedCurrencies(PayGateway $model): array
    {
        $accepted = $model->getAcceptedCurrencies();
        if ($accepted === null) {
            $currencyService = $this->di['mod_service']('currency');
            /** @var \Box\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
            $currencyRepository = $currencyService->getCurrencyRepository();

            return array_keys($currencyRepository->getPairs());
        }

        return $accepted;
    }

    public function getFormElements(PayGateway $model): array
    {
        $config = $this->getAdapterConfig($model);
        if (isset($config['form']) && is_array($config['form'])) {
            return $config['form'];
        }

        return [];
    }

    public function getDescription(PayGateway $model): ?string
    {
        $config = $this->getAdapterConfig($model);

        return $config['description'] ?? null;
    }

    public function getCallbackUrl(PayGateway $pg, ?Invoice $model = null): string
    {
        $p = [
            'gateway_id' => $pg->getId(),
        ];
        if ($model instanceof Invoice) {
            $p['invoice_id'] = $model->getId();
        }

        return SYSTEM_URL . 'ipn.php?' . http_build_query($p);
    }

    private function getReturnUrl(PayGateway $pg, ?Invoice $model = null): string
    {
        return $this->getPaymentReturnUrl($model, 'ok');
    }

    private function getCancelUrl(PayGateway $pg, ?Invoice $model = null): string
    {
        return $this->getPaymentReturnUrl($model, 'cancel');
    }

    private function getPaymentReturnUrl(?Invoice $model, string $status): string
    {
        $params = ['status' => $status];
        if ($model instanceof Invoice) {
            $params['hash'] = $model->getHash();
        }

        return $this->di['url']->link('/invoice/payment-return', $params);
    }

    private function getCallbackRedirect(PayGateway $pg, ?Invoice $model = null): string
    {
        $p = [
            'gateway_id' => $pg->getId(),
        ];

        if ($model instanceof Invoice) {
            $p['invoice_id'] = $model->getId();
            $p['invoice_hash'] = $model->getHash();
            $p['redirect'] = 1;
        }

        return SYSTEM_URL . 'ipn.php?' . http_build_query($p);
    }
}
