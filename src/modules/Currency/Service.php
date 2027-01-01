<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Currency;

use Box\Mod\Cron\Event\BeforeAdminCronRunEvent;
use Box\Mod\Currency\Entity\Currency;
use Box\Mod\Currency\Event\AfterAdminDeleteCurrencyEvent;
use Box\Mod\Currency\Event\BeforeAdminDeleteCurrencyEvent;
use Box\Mod\Currency\Exception\RateNotFoundException;
use Box\Mod\Currency\Repository\CurrencyRepository;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Exception\InformationException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Intl\Currencies;
use Symfony\Contracts\Cache\ItemInterface;
use Twig\Extra\Intl\IntlExtension;

class Service implements InjectionAwareInterface
{
    private const string AMOUNT_PLACEHOLDER = '{amount}';
    private const int MAX_FRACTION_DIGITS = 6;

    protected ?\Pimple\Container $di = null;
    protected ?CurrencyRepository $currencyRepository = null;
    private ?IntlExtension $intlExtension = null;
    /** @var array<string, array{format_pattern: ?string, fraction_digits: ?int}> */
    private array $formattingCache = [];

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        $this->currencyRepository = $this->di['em']->getRepository(Currency::class);
        $this->formattingCache = [];
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getCurrencyRepository(): CurrencyRepository
    {
        if ($this->currencyRepository === null) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }

            $this->currencyRepository = $this->di['em']->getRepository(Currency::class);
        }

        return $this->currencyRepository;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View currencies'),
                'description' => __trans('Allows the staff member to view available currencies and their details.'),
            ],
            'create' => [
                'type' => 'bool',
                'display_name' => __trans('Create Currencies'),
                'description' => __trans('Allows the staff member to add new currencies to the system.'),
            ],
            'edit' => [
                'type' => 'bool',
                'display_name' => __trans('Edit Currencies'),
                'description' => __trans('Allows the staff member to update currency conversion rates and display formatting.'),
            ],
            'delete' => [
                'type' => 'bool',
                'display_name' => __trans('Delete Currencies'),
                'description' => __trans('Allows the staff member to remove currencies from the system.'),
            ],
            'set_default' => [
                'type' => 'bool',
                'display_name' => __trans('Set Default Currency'),
                'description' => __trans('Allows the staff member to change the system default currency.'),
            ],
            'update_rates' => [
                'type' => 'bool',
                'display_name' => __trans('Update Currency Rates'),
                'description' => __trans('Allows the staff member to refresh all currency conversion rates.'),
            ],
            'manage_settings' => [],
        ];
    }

    /**
     * Convert an amount from a foreign currency to the system's default
     * currency using the current conversion rate.
     *
     * @param string    $fromCurrencyCode Currency code of the amount to convert (e.g., 'USD')
     * @param float|int $amount           Amount in the foreign currency
     *
     * @return float Amount converted to the default currency
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If default currency cannot be found
     */
    public function toBaseCurrency(string $fromCurrencyCode, float|int $amount): float
    {
        $defaultCurrency = $this->currencyRepository->findDefault();

        if ($defaultCurrency === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found.');
        }

        if ($defaultCurrency->getCode() === $fromCurrencyCode) {
            return (float) $amount;
        }

        $rate = $this->getBaseCurrencyRate($fromCurrencyCode);

        return $amount * $rate;
    }

    /**
     * Get the conversion rate to convert from a specified currency to the default currency.
     *
     * @param string $fromCurrencyCode Currency code to get the base rate for (e.g., 'USD')
     *
     * @return float Conversion rate to convert from the specified currency to the default currency
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If currency not found or rate is zero
     */
    public function getBaseCurrencyRate(string $fromCurrencyCode): float
    {
        $rate = $this->currencyRepository->getRateByCode($fromCurrencyCode);

        if ($rate === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('Currency not found.');
        }

        if ($rate === 0.0) {
            throw new \FOSSBilling\Core\Exception\BaseException('Currency conversion rate cannot be zero.');
        }

        return 1 / $rate;
    }

    /**
     * Get the currency associated with a client by their ID.
     * If the client does not have a specific currency set, returns the default currency.
     *
     * @param int $clientId Client ID
     *
     * @return Currency Currency entity for the client's currency or the default currency if client
     *                  has no specific currency set
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If default currency cannot be found
     */
    public function getCurrencyByClientId(int $clientId): Currency
    {
        $currencyCode = $this->currencyRepository->getClientCurrencyCode($clientId);

        if ($currencyCode === null) {
            $defaultCurrency = $this->currencyRepository->findDefault();
            if ($defaultCurrency === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found.');
            }

            return $defaultCurrency;
        }

        $currency = $this->currencyRepository->findOneByCode($currencyCode);
        if ($currency instanceof Currency) {
            return $currency;
        }

        $defaultCurrency = $this->currencyRepository->findDefault();
        if ($defaultCurrency === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found.');
        }

        return $defaultCurrency;
    }

    /**
     * Set a specific currency as the default currency for the system.
     * This will update the default flag in the database.
     *
     * @param Currency $currency Currency entity to set as default
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If currency code is invalid or if the currency cannot be found after clearing the identity map
     */
    public function setAsDefault(Currency $currency): bool
    {
        if ($currency->isDefault()) {
            return true;
        }

        if (!$currency->getCode()) {
            throw new \FOSSBilling\Core\Exception\BaseException('Currency code not provided.');
        }

        // Store currency code before clearing identity map (entity will be detached)
        $currencyCode = $currency->getCode();

        $em = $this->di['em'];

        $this->currencyRepository->clearDefaultFlags();
        $em->clear(Currency::class);
        $em->clear(Currency::class);

        $currency = $this->currencyRepository->findOneByCode($currencyCode);
        if (!$currency instanceof Currency) {
            throw new \FOSSBilling\Core\Exception\BaseException("Currency with code {$currencyCode} not found after clearing identity map.");
        }

        $currency
            ->setIsDefault(true)
            ->setIsRateManual(false);
        $em->persist($currency);
        $em->flush();

        $this->di['logger']->info('Set currency {currency_code} as default.', ['currency_code' => $currency->getCode()]);

        return true;
    }

    /**
     * Check if automatic currency rate updates via Cron are enabled based on the module configuration.
     */
    public function isCronEnabled(): bool
    {
        $config = $this->di['mod_config']('currency');

        return ($config['sync_rate'] ?? 'auto') !== 'never';
    }

    /**
     * Add a new currency to the system with the specified code and conversion rate.
     * If the conversion rate is not provided, it will attempt to fetch it automatically.
     *
     * @param string            $currencyCode   The ISO currency code (e.g., 'USD')
     * @param string|float|null $conversionRate The conversion rate to the default currency (optional)
     * @param bool              $isRateManual   Whether bulk rate synchronization should preserve this rate
     *
     * @return string The code of the newly created currency
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If currency code is invalid or if fetching the conversion rate fails
     */
    public function createCurrency(
        string $currencyCode,
        string|float|null $conversionRate = 1.0,
        bool $isRateManual = false,
    ): string {
        if ($isRateManual && ($conversionRate === null || $conversionRate === '')) {
            throw new InformationException('A conversion rate is required when manual override is enabled.');
        }

        if ($conversionRate === null || $conversionRate === '') {
            try {
                $conversionRate = $this->getRate(null, $currencyCode);
            } catch (\Exception $e) {
                // If rate fetch fails, log a warning and use a default rate of 1.0
                $this->di['logger']->warning('Failed to fetch conversion rate for {currency_code}: {exception}. Using default rate of 1.0.', ['currency_code' => $currencyCode, 'exception' => $e]);
                $conversionRate = 1.0;
            }

            try {
                $conversionRate = $this->normalizeConversionRate($conversionRate);
            } catch (InformationException) {
                // A fetched rate that would round to zero is unusable, so fall back to 1.0 rather than persisting zero.
                $this->di['logger']->warning('Fetched conversion rate for {currency_code} would round to zero. Using default rate of 1.0.', ['currency_code' => $currencyCode]);
                $conversionRate = 1.0;
            }
        } else {
            if (!is_numeric($conversionRate) || $conversionRate <= 0) {
                throw new \FOSSBilling\Core\Exception\BaseException('Currency conversion rate must be a positive number.');
            }

            $conversionRate = $this->normalizeConversionRate($conversionRate);
        }

        $currency = new Currency($currencyCode);
        $currency
            ->setConversionRate($conversionRate)
            ->setIsRateManual($isRateManual);

        $em = $this->di['em'];
        $em->persist($currency);
        $em->flush();

        $this->di['logger']->info('Added new currency {currency_code}.', ['currency_code' => $currency->getCode()]);

        return $currency->getCode();
    }

    /**
     * Remove a currency from the system. The default currency cannot be removed.
     *
     * @param string $currencyCode Currency code to remove
     *
     * @throws InformationException                      If trying to remove the default currency
     * @throws \FOSSBilling\Core\Exception\BaseException If currency code is invalid
     */
    public function removeCurrency(string $currencyCode): bool
    {
        $currency = $this->currencyRepository->findOneByCode($currencyCode);

        if (!$currency instanceof Currency) {
            throw new \FOSSBilling\Core\Exception\BaseException('Currency not found.');
        }

        if ($currency->isDefault()) {
            throw new InformationException('Cannot remove the default currency.');
        }

        $this->di['event_dispatcher']->dispatch(new BeforeAdminDeleteCurrencyEvent($currencyCode));

        $em = $this->di['em'];
        $em->remove($currency);
        $em->flush();

        $this->di['event_dispatcher']->dispatch(new AfterAdminDeleteCurrencyEvent($currencyCode));

        $this->di['logger']->info('Removed currency {currency_code}.', ['currency_code' => $currency->getCode()]);

        return true;
    }

    /**
     * Update an existing currency with new values.
     *
     * @param string            $currencyCode   Currency code to update
     * @param string|float|null $conversionRate Conversion rate (optional)
     * @param array{
     *     format_pattern?: mixed,
     *     fraction_digits?: mixed
     * } $formatting Formatting values to update; omitted keys are left unchanged
     * @param bool|null $isRateManual Whether bulk rate synchronization should preserve this rate; null leaves it unchanged
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If currency not found
     * @throws InformationException                      If a provided value is invalid
     */
    public function updateCurrency(
        string $currencyCode,
        string|float|null $conversionRate = null,
        array $formatting = [],
        ?bool $isRateManual = null,
    ): bool {
        $model = $this->currencyRepository->findOneByCode($currencyCode);
        if (!$model instanceof Currency) {
            throw new \FOSSBilling\Core\Exception\BaseException('Currency not found.');
        }

        $updateFormatPattern = array_key_exists('format_pattern', $formatting);
        $updateFractionDigits = array_key_exists('fraction_digits', $formatting);
        $formatPattern = $updateFormatPattern ? $this->normalizeFormatPattern($formatting['format_pattern']) : null;
        $fractionDigits = $updateFractionDigits ? $this->normalizeFractionDigits($formatting['fraction_digits']) : null;

        if ($isRateManual === true && $model->isDefault()) {
            throw new InformationException('The default currency cannot use a manual rate override.');
        }

        if ($conversionRate !== null) {
            if (!is_numeric($conversionRate) || $conversionRate <= 0) {
                throw new InformationException('Currency conversion rate is invalid.', null, 151);
            }
            $model->setConversionRate($this->normalizeConversionRate($conversionRate));
        }

        if ($updateFormatPattern) {
            $model->setFormatPattern($formatPattern);
        }

        if ($updateFractionDigits) {
            $model->setFractionDigits($fractionDigits);
        }

        if ($isRateManual !== null) {
            $model->setIsRateManual($isRateManual);
        }

        $em = $this->di['em'];
        $em->persist($model);
        $em->flush();

        unset($this->formattingCache[$currencyCode]);
        $this->di['logger']->info('Updated currency {model_code}.', ['model_code' => $model->getCode()]);

        return true;
    }

    /**
     * Format a currency amount using Twig IntlExtra semantics and optional per-currency overrides.
     *
     * Call-site attributes take precedence over the stored fraction digit override.
     */
    public function formatCurrency(mixed $amount, string $currencyCode, array $attributes = [], ?string $locale = null): string
    {
        $formatting = $this->getFormattingOverrides($currencyCode);
        $intl = $this->intlExtension ??= new IntlExtension();

        if ($formatting['format_pattern'] === null) {
            $attributes = $this->applyFractionDigits($attributes, $formatting['fraction_digits']);

            return $intl->formatCurrency($amount, $currencyCode, $attributes, $locale);
        }

        $attributes = $this->applyFractionDigits($attributes, $this->resolveFractionDigits($currencyCode, $formatting['fraction_digits']));
        $formattedAmount = $intl->formatNumber($amount, $attributes, 'decimal', 'default', $locale);

        return str_replace(self::AMOUNT_PLACEHOLDER, $formattedAmount, $formatting['format_pattern']);
    }

    public function formatNumber(mixed $amount, string $currencyCode, array $attributes = [], ?string $locale = null): string
    {
        $formatting = $this->getFormattingOverrides($currencyCode);
        $attributes = $this->applyFractionDigits($attributes, $this->resolveFractionDigits($currencyCode, $formatting['fraction_digits']));
        $intl = $this->intlExtension ??= new IntlExtension();

        return $intl->formatNumber($amount, $attributes, 'decimal', 'default', $locale);
    }

    // Rejects positive rates that would persist as zero: the column is
    // DECIMAL(13,6) and setters format with '%.6f' (e.g. 0.0000001 -> 0.0).
    private function normalizeConversionRate(string|float $conversionRate): float
    {
        $rate = (float) $conversionRate;

        if ((float) sprintf('%.6f', $rate) <= 0) {
            throw new InformationException('Currency conversion rate is too small and would round to zero.', null, 151);
        }

        return $rate;
    }

    private function normalizeFormatPattern(mixed $formatPattern): ?string
    {
        if ($formatPattern !== null && !is_string($formatPattern)) {
            throw new InformationException('Currency format pattern must be plain text.');
        }

        $formatPattern = trim($formatPattern ?? '');
        if ($formatPattern === '') {
            return null;
        }

        if (mb_strlen($formatPattern) > 100) {
            throw new InformationException('Currency format pattern cannot exceed 100 characters.');
        }

        if (substr_count($formatPattern, self::AMOUNT_PLACEHOLDER) !== 1) {
            throw new InformationException('Currency format pattern must contain exactly one {amount} placeholder.');
        }

        if (preg_match('/[\x00-\x1F\x7F]/u', $formatPattern) === 1) {
            throw new InformationException('Currency format pattern must be a single line of plain text.');
        }

        return $formatPattern;
    }

    private function normalizeFractionDigits(mixed $fractionDigits): ?int
    {
        if ($fractionDigits === null || $fractionDigits === '') {
            return null;
        }

        if (!is_int($fractionDigits) && !is_string($fractionDigits)) {
            throw new InformationException('Currency fraction digits must be a whole number between 0 and 6.');
        }

        $normalized = filter_var($fractionDigits, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 0,
                'max_range' => self::MAX_FRACTION_DIGITS,
            ],
        ]);

        if ($normalized === false) {
            throw new InformationException('Currency fraction digits must be a whole number between 0 and 6.');
        }

        return $normalized;
    }

    /**
     * @return array{format_pattern: ?string, fraction_digits: ?int}
     */
    private function getFormattingOverrides(string $currencyCode): array
    {
        if (isset($this->formattingCache[$currencyCode])) {
            return $this->formattingCache[$currencyCode];
        }

        $currency = $this->currencyRepository->findOneByCode($currencyCode);
        if (!$currency instanceof Currency) {
            return $this->formattingCache[$currencyCode] = [
                'format_pattern' => null,
                'fraction_digits' => null,
            ];
        }

        return $this->formattingCache[$currencyCode] = [
            'format_pattern' => $currency->getFormatPattern(),
            'fraction_digits' => $currency->getFractionDigits(),
        ];
    }

    private function applyFractionDigits(array $attributes, ?int $fractionDigits): array
    {
        if ($fractionDigits !== null && !array_key_exists('fraction_digit', $attributes)) {
            $attributes['fraction_digit'] = $fractionDigits;
        }

        return $attributes;
    }

    private function resolveFractionDigits(string $currencyCode, ?int $fractionDigits): ?int
    {
        if ($fractionDigits !== null) {
            return $fractionDigits;
        }

        return Currencies::exists($currencyCode) ? Currencies::getFractionDigits($currencyCode) : null;
    }

    /**
     * Update conversion rates for all currencies based on the default currency.
     * This will fetch the latest rates from the configured provider and update all
     * non-default currencies accordingly.
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If default currency cannot be found or fetching rates fails
     * @throws RateNotFoundException                     If a currency has no conversion rate; the other rates are saved first
     */
    public function updateCurrencyRates(): bool
    {
        $defaultCurrency = $this->currencyRepository->findDefault();

        if ($defaultCurrency === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found. Cannot update rates.');
        }

        $em = $this->di['em'];
        $all = $this->currencyRepository->findAll();
        $updatedCount = 0;
        $missingRate = null;

        foreach ($all as $currency) {
            if ($currency->isDefault()) {
                $rate = 1.0;
            } elseif ($currency->isRateManual()) {
                continue;
            } else {
                try {
                    $rate = $this->getRate($defaultCurrency->getCode(), $currency->getCode());
                } catch (RateNotFoundException $e) {
                    // One unsupported code must not freeze the other rates.
                    $this->di['logger']->warning('Skipped currency rate update for {currency_code}: the provider returned no rate.', ['currency_code' => $currency->getCode()]);
                    $missingRate ??= $e;

                    continue;
                }

                if ((float) sprintf('%.6f', $rate) <= 0) {
                    $this->di['logger']->warning('Skipped currency rate update for {currency_code}: fetched rate would round to zero.', ['currency_code' => $currency->getCode()]);

                    continue;
                }
            }

            $currency->setConversionRate($rate);
            ++$updatedCount;
        }

        $em->flush();

        $this->di['logger']->info('Updated {updated_count} currency rates.', ['updated_count' => $updatedCount]);

        if ($missingRate !== null) {
            throw $missingRate;
        }

        return true;
    }

    /**
     * Get the conversion rate from a source currency to a target currency.
     * If the source currency is not specified, it will use the default currency as the source.
     *
     * Handles selecting the right function to query the data sources & passing the correct parameters.
     *
     * @param string|null $fromCurrencyCode Source currency code
     * @param string      $toCurrencyCode   Target currency code to get the conversion rate for
     *
     * @return float Conversion rate from the source currency to the target currency
     *
     * @throws \FOSSBilling\Core\Exception\BaseException If default currency cannot be found or rate fetching fails
     * @throws InformationException                      If API configuration is invalid
     * @throws RateNotFoundException                     If the provider has no rate for the target currency
     */
    protected function getRate(?string $fromCurrencyCode, string $toCurrencyCode): float
    {
        // Automatically select the default currency if the from currency is not specified
        if ($fromCurrencyCode === null || $fromCurrencyCode === '') {
            $defaultCurrency = $this->currencyRepository->findDefault();
            if ($defaultCurrency === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found.');
            }
            $fromCurrencyCode = $defaultCurrency->getCode();
        }

        $config = $this->di['mod_config']('currency');
        $validFor = match ($config['sync_rate'] ?? 'auto') {
            '1h' => 3600,
            '10m' => 600,
            '5m' => 300,
            '1m' => 60,
            'never' => 0,
            default => 86_400, // Intentionally matches '1d', 'auto', and anything else
        };

        $provider = $config['provider'] ?? '';

        if ($provider === 'currency_data_api') {
            if (empty($config['currencydata_key'])) {
                throw new InformationException('You must configure your API key to use Currency Data API as an exchange rate data source.');
            }
            $rates = $this->getCurrencyDataRates($fromCurrencyCode, $validFor, $config['currencydata_key']);
        } elseif ($provider === 'currencylayer') {
            if (empty($config['currencylayer_key'])) {
                throw new InformationException('You must configure your API key to use currencylayer as an exchange rate data source.');
            }
            $rates = $this->getCurrencyLayerRates($fromCurrencyCode, $validFor, $config['currencylayer_key']);
        } else {
            $key = $config['exchangerate_api_key'] ?? ''; // No key is OK here, we will just use the open API
            if (($config['sync_rate'] ?? 'auto') === 'auto') {
                $rates = $this->getExchangeRateAPIRates($fromCurrencyCode, 0, $key);
            } else {
                $rates = $this->getExchangeRateAPIRates($fromCurrencyCode, $validFor, $key);
            }
        }

        if (isset($rates[$toCurrencyCode]) && is_numeric($rates[$toCurrencyCode])) {
            return floatval($rates[$toCurrencyCode]);
        }

        throw new RateNotFoundException($toCurrencyCode);
    }

    /**
     * Gets the rates from https://www.exchangerate-api.com.
     * Handles both their open API endpoint as well as the authenticated ones.
     * Implements smart caching using their API provided next update time and will also alert us if the open endpoint goes EOL.
     */
    protected function getExchangeRateAPIRates(string $from, int $validFor, string $key): array
    {
        $result = $this->di['cache']->get("exchangerate.api.$from.$key.$validFor", function (ItemInterface $item) use ($from, $validFor, $key): array {
            $from_currency = urlencode($from);

            if (!empty($key)) {
                $key = urlencode($key);
                $requestUrl = "https://v6.exchangerate-api.com/v6/$key/latest/$from_currency";
            } else {
                $requestUrl = "https://open.er-api.com/v6/latest/$from_currency";
            }

            $httpClient = $this->di['http_client'];
            $response = $httpClient->request('GET', $requestUrl);
            $array = $response->toArray();

            if ($array['result'] !== 'success') {
                $item->expiresAfter(15 * 60 * 60); // Try again in 15 min
                $this->di['logger']->error('ExchangeRate-API Gave an error: ' . $array['error-type']);

                throw new \FOSSBilling\Core\Exception\BaseException('There was an error when fetching currency rates from ExchangeRate-API. See the error log for details.');
            }

            if ($validFor === 0) {
                // ExchangeRate-API is great and will tell us exactly when the data will next have an update, so we will use that for the cache expiration when "auto" is the sync mode.
                $item->expiresAt(new \DateTimeImmutable($array['time_next_update_utc']));
            } else {
                $item->expiresAfter($validFor);
            }

            return $array;
        });

        // Their open access API endpoint has a specific param to inform of if it ever goes EOL, so let's monitor that and trigger an error to alert us if it's deprecated
        if (array_key_exists('time_eol_unix', $result) && $result['time_eol_unix'] !== 0) {
            trigger_error('ExchangeRate-API has deprecated their open endpoint. Investigate!', E_USER_DEPRECATED); // Should be sent via error reporting, making monitoring this easy
        }

        // Different array key between the open and authenticated endpoint, but otherwise it's the same structure.
        if (!empty($key)) {
            return $result['conversion_rates'] ?? [];
        }

        return $result['rates'] ?? [];
    }

    /**
     * Gets the rates from https://apilayer.com/marketplace/currency_data-api.
     * Fetches a complete list off currencies and then caches that result for the specified period.
     * Normalizes the return array.
     */
    protected function getCurrencyDataRates(string $from, int $validFor, string $key): array
    {
        $result = $this->di['cache']->get("currency.data.api.$from.$key.$validFor", function (ItemInterface $item) use ($from, $validFor, $key): array {
            $item->expiresAfter($validFor);

            $from_currency = urlencode($from);

            $httpClient = $this->di['http_client'];
            $response = $httpClient->request('GET', 'https://api.apilayer.com/currency_data/live', [
                'query' => [
                    'source' => $from_currency,
                ],
                'headers' => [
                    'Content-Type' => 'text/plain',
                    'apikey' => $key,
                ],
            ]);
            $array = $response->toArray();

            if ($array['success'] !== true) {
                $this->di['logger']->error($array['error']['info']);

                throw new \FOSSBilling\Core\Exception\BaseException('There was an error when fetching currency rates from Currency Data API. See the error log for details.');
            }

            return $array;
        });

        return $this->processApiLayerFormat($result, $from);
    }

    /**
     * Gets the rates from https://currencylayer.com/.
     * Fetches a complete list off currencies and then caches that result for the specified period.
     * Normalizes the return array.
     */
    protected function getCurrencyLayerRates(string $from, int $validFor, string $key): array
    {
        $result = $this->di['cache']->get("currencylayer.$from.$key.$validFor", function (ItemInterface $item) use ($from, $validFor, $key): array {
            $item->expiresAfter($validFor);

            $from_currency = urlencode($from);

            $httpClient = $this->di['http_client'];
            $response = $httpClient->request('GET', 'https://api.currencylayer.com/live', [
                'query' => [
                    'access_key' => $key,
                    'source' => $from_currency,
                ],
            ]);
            $array = $response->toArray();

            if ($array['success'] !== true) {
                $this->di['logger']->error($array['error']['info']);

                throw new \FOSSBilling\Core\Exception\BaseException('There was an error when fetching currency rates from currencylayer. See the error log for details.');
            }

            return $array;
        });

        return $this->processApiLayerFormat($result, $from);
    }

    /**
     * Normalizes the response from Currency Data API / currencylayer.
     */
    private function processApiLayerFormat(array $result, string $from): array
    {
        $rates = [];
        $prefixLen = strlen($from);
        foreach ($result['quotes'] as $key => $rate) {
            if (!is_numeric($rate)) {
                continue;
            }
            // All values are prefixed with our 'from' currency (EX: 'USDAUD'), so strip that off before storing it.
            $strippedName = substr((string) $key, $prefixLen);
            $rates[$strippedName] = $rate;
        }

        return $rates;
    }

    /**
     * If enabled, automatically call _getRate to fetch exchange rates whenever CRON jobs are run.
     */
    #[AsEventListener]
    public function updateRatesBeforeAdminCronRun(BeforeAdminCronRunEvent $event): void
    {
        try {
            if ($this->isCronEnabled()) {
                $this->updateCurrencyRates();
            }
        } catch (\Exception $e) {
            $this->di['logger']->error($e->getMessage());
        }
    }
}
