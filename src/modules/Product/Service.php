<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Product;

use Box\Mod\Cart\Entity\CartProduct;
use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\ProductCategory;
use Box\Mod\Product\Entity\ProductPayment;
use Box\Mod\Product\Entity\ProductPaymentPeriod;
use Box\Mod\Product\Entity\Promo;
use Box\Mod\Product\Entity\PromoRedemption;
use Box\Mod\Product\Repository\ProductCategoryRepository;
use Box\Mod\Product\Repository\ProductPaymentRepository;
use Box\Mod\Product\Repository\ProductRepository;
use Box\Mod\Product\Repository\PromoRedemptionRepository;
use Box\Mod\Product\Repository\PromoRepository;
use Box\Mod\Servicedomain\Entity\Tld;
use Box\Mod\Staff\Entity\Admin;
use Doctrine\ORM\QueryBuilder;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Pagination\Options;
use FOSSBilling\Core\Period;
use FOSSBilling\Core\Validation\NonNegativeIntegerValidator;

class Service implements InjectionAwareInterface
{
    final public const string CUSTOM = 'custom';
    final public const string LICENSE = 'license';
    final public const string ADDON = 'addon';
    final public const string DOMAIN = 'domain';
    final public const string DOWNLOADABLE = 'downloadable';
    final public const string HOSTING = 'hosting';
    final public const string VPS = 'vps';
    final public const string APIKEY = 'apikey';

    final public const string SETUP_AFTER_ORDER = 'after_order';
    final public const string SETUP_AFTER_PAYMENT = 'after_payment';
    final public const string SETUP_MANUAL = 'manual';

    final public const string STACKING_BEST_SINGLE = 'best_single';
    final public const string STACKING_STACK_ALL = 'stack_all_eligible';
    final public const string STACKING_PRIORITY_FIRST = 'priority_first';

    /**
     * Internal cart-item config key carrying a staff-set unit price override.
     * Stamped server-side after prepareCartProductConfig() (like the cart
     * family token) so it can never be smuggled in through a client request;
     * addItem() strips any incoming value first. Honored for every product
     * type except domains, which are always re-priced from the TLD table -
     * matching the admin single-order flow.
     */
    final public const string PRICE_OVERRIDE_KEY = '__price_override';

    protected ?\Pimple\Container $di = null;
    protected ?ProductRepository $productRepository = null;
    protected ?ProductCategoryRepository $productCategoryRepository = null;
    protected ?ProductPaymentRepository $productPaymentRepository = null;
    protected ?PromoRepository $promoRepository = null;
    protected ?PromoRedemptionRepository $promoRedemptionRepository = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getPromoRedemptionRepository(): PromoRedemptionRepository
    {
        if ($this->promoRedemptionRepository === null) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }

            $this->promoRedemptionRepository = $this->di['em']->getRepository(PromoRedemption::class);
        }

        return $this->promoRedemptionRepository;
    }

    public function getPromoRepository(): PromoRepository
    {
        if ($this->promoRepository === null) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }

            $this->promoRepository = $this->di['em']->getRepository(Promo::class);
        }

        return $this->promoRepository;
    }

    public function getProductRepository(): ProductRepository
    {
        if ($this->productRepository === null) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }

            $this->productRepository = $this->di['em']->getRepository(Product::class);
        }

        return $this->productRepository;
    }

    public function getProductCategoryRepository(): ProductCategoryRepository
    {
        if ($this->productCategoryRepository === null) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }

            $this->productCategoryRepository = $this->di['em']->getRepository(ProductCategory::class);
        }

        return $this->productCategoryRepository;
    }

    public function getProductPaymentRepository(): ProductPaymentRepository
    {
        if ($this->productPaymentRepository === null) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }

            $this->productPaymentRepository = $this->di['em']->getRepository(ProductPayment::class);
        }

        return $this->productPaymentRepository;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View products'),
                'description' => __trans('Allows the staff member to view products, categories, and promotions.'),
            ],
            'manage_products' => [
                'type' => 'bool',
                'display_name' => __trans('Manage products'),
                'description' => __trans('Allows the staff member to create, update, and delete products.'),
            ],
            'manage_categories' => [
                'type' => 'bool',
                'display_name' => __trans('Manage product categories'),
                'description' => __trans('Allows the staff member to create, update, and delete product categories.'),
            ],
            'manage_promos' => [
                'type' => 'bool',
                'display_name' => __trans('Manage promotions'),
                'description' => __trans('Allows the staff member to create, update, and delete promotional codes.'),
            ],
        ];
    }

    public function getPairs($data): array
    {
        return $this->getProductRepository()->getPairs($data);
    }

    public function toApiArray(Product $model, $deep = true, $identity = null): array
    {
        $config = $model->getConfig() ?? [];
        $pricing = $this->getProductPricingArray($model);
        $starting_from = $this->getStartingFromPrice($model);
        $isAdmin = $identity instanceof Admin;
        $addons = $this->getAddonsApiArray($model, $isAdmin);

        $result = [
            'id' => $model->getId(),
            'product_category_id' => $model->getProductCategory()?->getId(),
            'type' => $model->getType(),
            'title' => $model->getTitle(),
            'slug' => $model->getSlug(),
            'description' => $model->getDescription(),
            'unit' => $this->getProductUnit($model),
            'priority' => $model->getPriority(),
            'pricing' => $isAdmin ? $pricing : $this->getPublicPricing($pricing),
            'config' => $this->formatConfigForApi($isAdmin ? $config : $this->getPublicConfig($config)),
            'addons' => $addons,

            'price_starting_from' => $starting_from,
            'icon_url' => $model->getIconUrl(),

            // stock control
            'allow_quantity_select' => $model->isAllowQuantitySelect(),

            // Exposed publicly so the order form can be fetched during guest checkout.
            'form_id' => $model->getFormId(),

            // Exposed publicly so the XML sitemap can render accurate <lastmod>
            // values without falling back to the current date.
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
        ];

        if ($isAdmin) {
            $result['suspension_grace_days'] = $model->getSuspensionGraceDays();
            $result['addons'] = $addons;
            $result['quantity_in_stock'] = $model->getQuantityInStock();
            $result['stock_control'] = $model->isStockControl();
            $result['upgrades'] = $this->getUpgradablePairs($model);
            $result['status'] = $model->getStatus();
            $result['hidden'] = $model->isHidden();
            $result['setup'] = $model->getSetup();
            $productCategory = $model->getProductCategory();
            if ($productCategory instanceof ProductCategory) {
                $result['category'] = [
                    'id' => $productCategory->getId(),
                    'title' => $productCategory->getTitle(),
                ];
            }
        }

        return $result;
    }

    private function getPublicConfig(array $config): array
    {
        $publicConfigKeys = [
            'allow_domain_register',
            'allow_domain_transfer',
            'allow_domain_own',
            'allow_subdomain',
            'subdomain_base_domain',
        ];

        return array_intersect_key($config, array_flip($publicConfigKeys));
    }

    /**
     * Serializes a product config for API output, encoding an empty config
     * as a JSON object (`{}`) instead of an array (`[]`).
     */
    private function formatConfigForApi(array $config): array|object
    {
        return $config === [] ? (object) $config : $config;
    }

    private function getPublicPricing(array $pricing): array
    {
        foreach ($pricing as $key => $value) {
            if ($key === 'registrar') {
                unset($pricing[$key]);

                continue;
            }

            if (is_array($value)) {
                $pricing[$key] = $this->getPublicPricing($value);
            }
        }

        return $pricing;
    }

    public function getTypes(): array
    {
        $data = [
            self::CUSTOM => 'Custom',
            self::LICENSE => 'License',
            self::DOWNLOADABLE => 'Downloadable',
            self::HOSTING => 'Hosting',
            self::DOMAIN => 'Domain',
        ];

        // attach service modules
        $extensionService = $this->di['mod_service']('extension');
        $list = $extensionService->getInstalledMods();
        foreach ($list as $mod) {
            if (str_starts_with((string) $mod, 'service')) {
                $n = substr((string) $mod, strlen('service'));
                $data[$n] = ucfirst($n);
            }
        }

        return $data;
    }

    public function getMainDomainProduct(): ?Product
    {
        return $this->getProductRepository()->findMainDomainProduct();
    }

    public function getCartProductTitle(Product $product, ?array $config = null): string
    {
        $service = $this->getProductModuleService($product);
        if (method_exists($service, 'getCartProductTitle')) {
            return $service->getCartProductTitle($product, $config ?? []);
        }

        return (string) $product->getTitle();
    }

    public function validateSelectedAddonsForProduct(Product $product, array $addons): void
    {
        $validAddons = $product->getAddons();
        if (empty($validAddons)) {
            $validAddons = [];
        }

        foreach ($addons as $addonId => $properties) {
            if (!($properties['selected'] ?? false)) {
                continue;
            }

            $addon = $this->getAddonById((int) $addonId);
            if (!$addon instanceof Product || $addon->getStatus() !== 'enabled' || !in_array((int) $addonId, $validAddons)) {
                throw new \FOSSBilling\Core\Exception\InformationException('One or more of your selected add-ons are invalid for the associated product.');
            }

            $requestedQuantity = max(1, (int) ($properties['quantity'] ?? 1));
            if ($requestedQuantity > 1 && !$addon->isAllowQuantitySelect()) {
                throw new \FOSSBilling\Core\Exception\InformationException('One or more of your selected add-ons are invalid for the associated product.');
            }
        }
    }

    public function prepareCartProductConfig(Product $product, array $config): array
    {
        $service = $this->getProductModuleService($product);

        // Strip client-supplied keys the product-type service hasn't declared as
        // client-settable and that aren't order-form fields, preventing
        // mass-assignment of admin-controlled fields (e.g. hosting_plan_id,
        // server_id) via the cart/add_item endpoint. Order-form fields also
        // cannot reopen admin-controlled product config keys, including
        // service-read keys that are absent from the stored product config.
        if (method_exists($service, 'clientSettableConfigKeys')) {
            $allowedKeys = array_merge(
                $service->clientSettableConfigKeys(),
                array_diff($this->getOrderFormFieldNames($product), $this->getAdminControlledConfigKeys($product, $service))
            );
            $config = $this->stripUnauthorizedConfigKeys($config, $allowedKeys);
        }

        if (method_exists($service, 'attachOrderConfig')) {
            $config = $service->attachOrderConfig($product, $config);
        }

        if (method_exists($service, 'validateOrderData')) {
            $service->validateOrderData($config, $product);
        }

        if (method_exists($service, 'validateCustomForm')) {
            $service->validateCustomForm($config, $this->getProductValidationData($product));
        }

        return $config;
    }

    /**
     * Names of the fields of the order form attached to the product. Clients fill
     * these in when ordering, so they are client-settable for any product type.
     *
     * @return list<string>
     */
    private function getOrderFormFieldNames(Product $product): array
    {
        return $this->getFormFieldNames($product->getFormId());
    }

    /**
     * @return list<string>
     */
    private function getFormFieldNames(?int $formId): array
    {
        if (!$formId) {
            return [];
        }

        try {
            $form = $this->di['mod_service']('formbuilder')->getForm($formId);
        } catch (\FOSSBilling\Core\Exception\InformationException) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (array $field): mixed => $field['name'] ?? null,
            $form['fields'] ?? []
        ), is_string(...)));
    }

    /**
     * @return list<string>
     */
    private function getAdminControlledConfigKeys(Product $product, object $service): array
    {
        $keys = array_map(strval(...), array_keys($product->getConfig() ?? []));
        if (method_exists($service, 'adminControlledConfigKeys')) {
            $keys = array_merge($keys, $service->adminControlledConfigKeys());
        }

        return array_values(array_unique($keys));
    }

    /**
     * Reject an attached order form whose fields collide with admin-controlled
     * product config keys, since those answers would be stripped at cart time.
     *
     * @throws \FOSSBilling\Core\Exception\InformationException
     */
    public function assertOrderFormFieldsCompatible(Product $product): void
    {
        $formId = $product->getFormId();
        if (!$formId) {
            return;
        }

        $conflicts = $this->findConflictingFormFieldNames($product, $this->getFormFieldNames((int) $formId));
        if ($conflicts !== []) {
            throw new \FOSSBilling\Core\Exception\InformationException('Order form fields conflict with product configuration keys: :fields', [':fields' => implode(', ', $conflicts)]);
        }
    }

    /**
     * Reject a form field name that collides with an admin-controlled config
     * key of any product currently using the form.
     *
     * @throws \FOSSBilling\Core\Exception\InformationException
     */
    public function assertFormFieldNameCompatible(int $formId, string $fieldName): void
    {
        $products = $this->getProductRepository()->findBy(['formId' => $formId]);

        foreach ($products as $product) {
            if (!$product instanceof Product) {
                continue;
            }

            if ($this->findConflictingFormFieldNames($product, [$fieldName]) === []) {
                continue;
            }

            throw new \FOSSBilling\Core\Exception\InformationException('Field name ":field" conflicts with a configuration key of product ":product".', [':field' => $fieldName, ':product' => (string) $product->getTitle()]);
        }
    }

    /**
     * @param list<string> $fieldNames
     *
     * @return list<string>
     */
    private function findConflictingFormFieldNames(Product $product, array $fieldNames, ?object $service = null): array
    {
        $type = $product->getType();
        if ($type === null || $type === '') {
            return [];
        }

        $service ??= $this->getProductModuleService($product);
        if (!method_exists($service, 'clientSettableConfigKeys')) {
            return [];
        }

        return array_values(array_intersect($fieldNames, $this->getAdminControlledConfigKeys($product, $service)));
    }

    /**
     * Remove top-level keys from the client-supplied cart config that are not
     * in the service's `clientSettableConfigKeys()` allowlist.
     *
     * @param array<string, mixed> $config      client-supplied cart config
     * @param list<string>         $allowedKeys service-defined allowlist of client-settable keys
     *
     * @return array<string, mixed>
     */
    private function stripUnauthorizedConfigKeys(array $config, array $allowedKeys): array
    {
        $allowedKeys = array_flip($allowedKeys);

        foreach (array_keys($config) as $key) {
            if (!isset($allowedKeys[$key])) {
                unset($config[$key]);
            }
        }

        return $config;
    }

    /**
     * @return array<mixed, array<'active'|'allow_register'|'allow_transfer'|'min_years'|'periods'|'price_registration'|'price_renew'|'price_transfer'|'registrar'|'tld', mixed>>
     */
    public function getDomainPricingArray(): array
    {
        return $this->di['em']->getRepository(Tld::class)->getActivePricing();
    }

    public function getProductPricingArray(Product $product): array
    {
        if ($product->getType() === self::DOMAIN) {
            return $this->getDomainPricingArray();
        }

        $productPayment = $product->getProductPayment();
        if ($productPayment instanceof ProductPayment) {
            return $this->toProductPaymentApiArray($productPayment);
        }

        throw new \FOSSBilling\Core\Exception\BaseException('Product pricing could not be determined.');
    }

    public function getProductUnit(Product $product): string
    {
        if ($product->getType() === self::DOMAIN) {
            return 'year';
        }

        return $product->getUnit();
    }

    public function isRecurrentProductPricing(Product $product): bool
    {
        $pricing = $this->getProductPricingArray($product);

        return isset($pricing['type']) && $pricing['type'] == ProductPayment::RECURRENT;
    }

    public function isProductPeriodEnabled(Product $product, string $period): bool
    {
        $pricing = $this->getProductPricingArray($product);
        if (($pricing['type'] ?? null) == ProductPayment::RECURRENT) {
            return (bool) ($pricing['recurrent'][$period]['enabled'] ?? false);
        }

        return true;
    }

    public function getRelatedProductDiscount(Product $product, array $items, ?array $config = null): float
    {
        if ($product->getType() === self::DOMAIN) {
            return $this->getDomainRelatedDiscount($items, $config ?? []);
        }

        return 0.0;
    }

    public function getPaymentTypes(): array
    {
        return [
            ProductPayment::FREE => 'Free',
            ProductPayment::ONCE => 'One time',
            ProductPayment::RECURRENT => 'Recurrent',
        ];
    }

    public function createProduct($title, $type, $categoryId = null): int
    {
        $priority = $this->getProductRepository()->getMaxPriority();

        $productPayment = $this->createDefaultProductPayment();

        $slug = $this->generateUniqueProductSlug($title);

        $model = new Product();
        $model
            ->setProductPayment($productPayment)
            ->setProductCategory($categoryId !== null ? $this->findProductCategoryById((int) $categoryId) : null)
            ->setStatus('disabled')
            ->setTitle($title)
            ->setSlug($slug)
            ->setType($type)
            ->setSetup(self::SETUP_AFTER_PAYMENT)
            ->setPriority($priority + 10);

        $this->di['em']->persist($model);
        $this->di['em']->flush();
        $productId = $model->getId();
        $this->di['logger']->info('Created new product #{model_id}', ['model_id' => $model->getId()]);

        return (int) $productId;
    }

    public function updateProduct(Product $model, $data): bool
    {
        $this->validateIconUrl($data['icon_url'] ?? $model->getIconUrl());

        if (array_key_exists('suspension_grace_days', $data)) {
            $graceDays = NonNegativeIntegerValidator::validate(
                $data['suspension_grace_days'],
                'Suspension grace days must be a non-negative integer.',
            );
            $model->setSuspensionGraceDays($graceDays);
        }

        // pricing
        if (isset($data['pricing'])) {
            $types = $this->getPaymentTypes();

            if (!isset($data['pricing']['type']) || !array_key_exists($data['pricing']['type'], $types)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Pricing type is required');
            }
            $productPayment = $this->requireProductPayment($model->getProductPayment());
            $this->applyPricingToProductPayment($productPayment, $data['pricing']);
            $this->di['em']->flush();
        }

        if (isset($data['config']) && is_array($data['config'])) {
            $current = $model->getConfig() ?? [];
            $c = array_merge($current, $data['config']);
            $model->setConfig($c);
        }

        $form_id = $data['form_id'] ?? $model->getFormId();

        if (array_key_exists('product_category_id', $data)) {
            $categoryId = $data['product_category_id'];
            $model->setProductCategory(empty($categoryId) ? null : $this->findProductCategoryById((int) $categoryId));
        }

        $model->setFormId(empty($form_id) ? null : (int) $form_id);
        $model->setIconUrl($data['icon_url'] ?? $model->getIconUrl());
        $model->setStatus((string) ($data['status'] ?? $model->getStatus()));
        $model->setHidden((bool) ($data['hidden'] ?? $model->isHidden()));
        $model->setSlug($data['slug'] ?? $model->getSlug());
        $model->setSetup((string) ($data['setup'] ?? $model->getSetup()));
        // remove empty value in data['upgrades];
        if (is_array($data['upgrades'] ?? null)) {
            $upgrades = array_values(array_filter($data['upgrades']));
            if (empty($upgrades)) {
                $model->setUpgrades(null);
            } else {
                $model->setUpgrades($upgrades);
            }
        }
        if (is_array($data['addons'] ?? null)) {
            $addons = array_values(array_filter($data['addons']));
            if (empty($addons)) {
                $model->setAddons(null);
            } else {
                $model->setAddons($addons);
            }
        }

        $model->setTitle($data['title'] ?? $model->getTitle());
        $model->setStockControl((bool) ($data['stock_control'] ?? $model->isStockControl()));
        $model->setAllowQuantitySelect((bool) ($data['allow_quantity_select'] ?? $model->isAllowQuantitySelect()));
        $model->setQuantityInStock((int) ($data['quantity_in_stock'] ?? $model->getQuantityInStock()));
        $model->setDescription($data['description'] ?? $model->getDescription());
        $model->setPlugin($data['plugin'] ?? $model->getPlugin());
        $model->setUpdatedAt(new \DateTimeImmutable());

        $this->assertOrderFormFieldsCompatible($model);

        $this->di['em']->flush();

        $this->di['logger']->info('Updated product #{model_id} configuration', ['model_id' => $model->getId()]);

        return true;
    }

    public function updatePriority($data): bool
    {
        foreach ($data['priority'] as $id => $p) {
            $model = $this->getProductRepository()->find((int) $id);
            if ($model instanceof Product) {
                $model->setPriority((int) $p);
                $model->setUpdatedAt(new \DateTimeImmutable());
            }
        }

        $this->di['em']->flush();

        $this->di['logger']->info('Changed product priorities');

        return true;
    }

    public function updateConfig(Product $model, $data): bool
    {
        /* add new config value */
        $config = $model->getConfig() ?? [];

        if (isset($data['config']) && is_array($data['config'])) {
            $config = array_intersect_key($config, $data['config']);
            foreach ($data['config'] as $key => $val) {
                $config[$key] = $val;
                if (isset($config[$key]) && empty($val) && !is_numeric($val)) {
                    unset($config[$key]);
                }
            }
        }

        if (
            isset($data['new_config_name'])
            && isset($data['new_config_value'])
            && !empty($data['new_config_name'])
            && !empty($data['new_config_value'])
        ) {
            $config[$data['new_config_name']] = $data['new_config_value'];
        }

        $model->setConfig($config);
        $model->setUpdatedAt(new \DateTimeImmutable());
        $this->assertOrderFormFieldsCompatible($model);
        $this->di['em']->flush();

        $this->di['logger']->info('Updated product #{model_id} configuration', ['model_id' => $model->getId()]);

        return true;
    }

    /**
     * @return mixed[]
     */
    public function getAddons(): array
    {
        return $this->getProductRepository()->getAddonPairs();
    }

    public function createAddon($title, $description = null, $setup = null, $status = null, $iconUrl = null): ?int
    {
        $this->validateIconUrl($iconUrl);

        $productPayment = $this->createDefaultProductPayment();

        $slug = $this->generateUniqueProductSlug($title);

        $model = new Product();
        $model
            ->setProductPayment($productPayment)
            ->setProductCategory(null)
            ->setStatus($status ?? 'disabled')
            ->setTitle($title)
            ->setSlug($slug)
            ->setType(self::CUSTOM)
            ->setSetup($setup ?? self::SETUP_AFTER_PAYMENT)
            ->setIsAddon(true)
            ->setIconUrl($iconUrl)
            ->setDescription($description);

        $this->di['em']->persist($model);
        $this->di['em']->flush();
        $productId = $model->getId();

        $this->di['logger']->info('Created new addon #{product_id}', ['product_id' => $productId]);

        return $productId;
    }

    public function deleteProduct(Product $product): bool
    {
        $orderService = $this->di['mod_service']('order');
        if ($orderService->productHasOrders($product)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove product which has active orders.');
        }
        $id = $product->getId();
        $this->di['em']->remove($product);
        $this->di['em']->flush();
        $this->di['logger']->info('Deleted product #{id}', ['id' => $id]);

        return true;
    }

    public function getPaginatedProducts(array $data, $identity = null): array
    {
        return $this->di['pager']->paginateMappedQuery(
            $this->getProductSearchQueryBuilder($data),
            Options::fromArray($data),
            fn (Product $product): array => $this->toApiArray($product, false, $identity),
        );
    }

    /**
     * @return mixed[]
     */
    public function getProductCategoryPairs(array $data = []): array
    {
        return $this->getProductCategoryRepository()->getPairs();
    }

    /**
     * Category pairs for the public catalog: only categories that contain at
     * least one enabled, visible, non-addon product.
     *
     * @return array<int, string|null>
     */
    public function getEnabledVisibleProductCategoryPairs(): array
    {
        return $this->getProductCategoryRepository()->getEnabledVisiblePairs();
    }

    public function updateCategory(ProductCategory $productCategory, $title = null, $description = null, $icon_url = null, $priority = null): bool
    {
        $this->validateIconUrl($icon_url);

        // Only touch supplied fields so a priority-only update (or any partial
        // API call) never erases the rest - matches updateProduct(), which
        // falls back to current values for omitted fields. The admin form
        // always submits every field, so clearing one still works via ''.
        if ($title !== null) {
            $productCategory->setTitle($title);
        }
        if ($icon_url !== null) {
            $productCategory->setIconUrl($icon_url);
        }
        if ($description !== null) {
            $productCategory->setDescription($description);
        }
        if ($priority !== null && $priority !== '') {
            $productCategory->setPriority((int) $priority);
        }
        $productCategory->setUpdatedAt(new \DateTimeImmutable());
        $this->di['em']->flush();

        $this->di['logger']->info('Updated product category #{category_id}', ['category_id' => $productCategory->getId()]);

        return true;
    }

    public function updateCategoryPriority($data): bool
    {
        // Validate everything up front so one bad value can't half-apply a
        // reorder: non-integer input is rejected instead of casting to 0.
        // The is_int/is_string guards come first because filter_var() would
        // otherwise coerce booleans and floats (true and 1.0 both validate as 1).
        $priorities = [];
        foreach ($data['priority'] as $id => $p) {
            if (!is_int($p) && (!is_string($p) || filter_var($p, FILTER_VALIDATE_INT) === false)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Priority must be an integer.');
            }
            $priorities[(int) $id] = (int) $p;
        }

        foreach ($priorities as $id => $p) {
            $model = $this->getProductCategoryRepository()->find($id);
            if ($model instanceof ProductCategory) {
                $model->setPriority($p);
                $model->setUpdatedAt(new \DateTimeImmutable());
            }
        }

        $this->di['em']->flush();

        $this->di['logger']->info('Changed product category priorities');

        return true;
    }

    public function createCategory($title, $description = null, $icon_url = null, $priority = null): ?int
    {
        $this->validateIconUrl($icon_url);

        if ($priority === null || $priority === '') {
            $priority = $this->getProductCategoryRepository()->getMaxPriority() + 10;
        }

        $model = (new ProductCategory())
            ->setTitle($title)
            ->setDescription($description)
            ->setIconUrl($icon_url)
            ->setPriority((int) $priority);
        $this->di['em']->persist($model);
        $this->di['em']->flush();
        $id = $model->getId();

        $this->di['logger']->info('Created new product category #{id}', ['id' => $id]);

        return $id;
    }

    public function removeProductCategory(ProductCategory $category): bool
    {
        if ($this->getProductRepository()->hasProductsInCategory((int) $category->getId())) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove product category with products');
        }
        $id = $category->getId();
        $this->di['em']->remove($category);
        $this->di['em']->flush();

        $this->di['logger']->info('Deleted product category #{id}', ['id' => $id]);

        return true;
    }

    public function getProductSearchQueryBuilder(array $data): QueryBuilder
    {
        return $this->getProductRepository()->getSearchQueryBuilder($data);
    }

    public function toProductCategoryApiArray(ProductCategory $model, $deep = true, $identity = null): array
    {
        $min_price = 0;
        $products = [];
        $pr = $this->getCategoryProducts($model);

        $type = null; // identified by first product in category
        foreach ($pr as $p) {
            $pa = $this->toApiArray($p, false, $identity);
            if (reset($pr) == $p) {
                $type = $p->getType();
            }
            $products[] = $pa;
            $startingPrice = $pa['price_starting_from'] ?? 0;

            if ($min_price == 0) {
                $min_price = $startingPrice;
            } elseif ($startingPrice < $min_price) {
                $min_price = $startingPrice;
            }
        }

        return [
            'id' => $model->getId(),
            'title' => $model->getTitle(),
            'description' => $model->getDescription(),
            'icon_url' => $model->getIconUrl(),
            'priority' => $model->getPriority(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
            'price_starting_from' => $min_price,
            'type' => $type,
            'products' => $products,
        ];
    }

    /**
     * @param int $id
     */
    public function findOneActiveById($id): ?Product
    {
        return $this->getProductRepository()->findActiveById((int) $id);
    }

    /**
     * @param string $slug
     */
    public function findOneActiveBySlug($slug): ?Product
    {
        return $this->getProductRepository()->findActiveBySlug((string) $slug);
    }

    public function getPaginatedProductCategories(array $data, $identity = null): array
    {
        return $this->di['pager']->paginateMappedQuery(
            $this->getProductCategorySearchQueryBuilder($data),
            Options::fromArray($data),
            fn (ProductCategory $category): array => $this->toProductCategoryApiArray($category, true, $identity),
        );
    }

    /**
     * Lean id/title/priority rows for the admin category table, ordered by
     * priority. Deliberately not paginated and without product details - every
     * category must be visible for bulk reordering, and the table only needs
     * these three fields. Use toProductCategoryApiArray()/category_get for
     * full category details.
     *
     * @return list<array{id: int|null, title: string|null, priority: int|null}>
     */
    public function getAdminCategoryList(array $data = []): array
    {
        $categories = $this->getProductCategoryRepository()->getAdminSearchQueryBuilder($data)->getQuery()->getResult();

        return array_map(static fn (ProductCategory $category): array => [
            'id' => $category->getId(),
            'title' => $category->getTitle(),
            'priority' => $category->getPriority(),
        ], $categories);
    }

    public function getStartingFromPrice(Product $model)
    {
        if ($model->getType() == self::DOMAIN) {
            return $this->getStartingDomainPrice();
        }

        $productPayment = $model->getProductPayment();
        if ($productPayment instanceof ProductPayment) {
            return $this->getStartingPrice($productPayment);
        }

        return null;
    }

    /**
     * @return mixed[]
     */
    public function getUpgradablePairs(Product $model): array
    {
        $ids = $model->getUpgrades();
        $pids = $this->getProductTitlesByIds($ids);
        unset($pids[$model->getId()]);

        return $pids;
    }

    public function getUpgradablePairsByProductId(int $productId): array
    {
        return $this->getUpgradablePairs($this->findProductById($productId));
    }

    public function canUpgradeTo(Product $model, Product $new): bool
    {
        if ($model->getId() === $new->getId()) {
            return false;
        }

        $pairs = $this->getUpgradablePairs($model);

        return array_key_exists($new->getId(), $pairs);
    }

    public function assertUpgradeAllowedByIds(int $productId, int $upgradeProductId): void
    {
        $product = $this->findProductById($productId);
        $allowedUpgrades = $this->getUpgradablePairsByProductId($productId);

        if (array_key_exists($upgradeProductId, $allowedUpgrades)) {
            return;
        }

        $upgrade = $this->findProductById($upgradeProductId);

        throw new \FOSSBilling\Core\Exception\InformationException('Sorry, but ":product" is not allowed to be upgraded to ":upgrade"', [':product' => $product->getTitle() ?? 'unknown', ':upgrade' => $upgrade->getTitle() ?? 'unknown']);
    }

    /**
     * @return mixed[]
     */
    public function getProductTitlesByIds($ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $result = [];
        foreach ($this->getProductRepository()->findByIds($this->normalizeProductIds((array) $ids)) as $product) {
            $productId = $product->getId();
            if ($productId === null) {
                continue;
            }

            $result[$productId] = $product->getTitle();
        }

        return $result;
    }

    public function getCategoryProducts(ProductCategory $model)
    {
        return $this->getProductRepository()->findEnabledVisibleByCategoryId((int) $model->getId());
    }

    public function getProductCategorySearchQueryBuilder(array $data): QueryBuilder
    {
        return $this->getProductCategoryRepository()->getEnabledVisibleSearchQueryBuilder();
    }

    public function findProductCategoryById(int $id): ProductCategory
    {
        $category = $this->getProductCategoryRepository()->findById($id);
        if (!$category instanceof ProductCategory) {
            throw new \FOSSBilling\Core\Exception\InformationException('Category not found');
        }

        return $category;
    }

    public function toProductPaymentApiArray(ProductPayment $model): array
    {
        $periods = [];
        foreach ($model->getPeriods() as $periodEntity) {
            $periods[$periodEntity->getCode()] = [
                'price' => $periodEntity->getPrice(),
                'setup' => $periodEntity->getSetupPrice(),
                'enabled' => $periodEntity->isEnabled(),
                'title' => $periodEntity->getPeriod()->getTitle(),
            ];
        }

        return [
            'type' => $model->getType(),
            ProductPayment::FREE => ['price' => 0, 'setup' => 0],
            ProductPayment::ONCE => ['price' => $model->getOncePrice(), 'setup' => $model->getOnceSetupPrice()],
            ProductPayment::RECURRENT => $periods,
        ];
    }

    public function getStartingDomainPrice(): float
    {
        $pricing = $this->getDomainPricingArray();
        $registrationPrices = array_column($pricing, 'price_registration');

        return $registrationPrices === [] ? 0.0 : (float) min($registrationPrices);
    }

    public function getStartingPrice(ProductPayment $model)
    {
        if ($model->getType() == ProductPayment::FREE) {
            return 0;
        }

        if ($model->getType() == ProductPayment::ONCE) {
            return $model->getOncePrice();
        }

        if ($model->getType() == ProductPayment::RECURRENT) {
            $p = [];

            foreach ($model->getPeriods() as $periodEntity) {
                if ($periodEntity->isEnabled()) {
                    $p[] = $periodEntity->getPrice();
                }
            }

            if ($p) {
                return min($p);
            }

            return null;
        }

        return null;
    }

    public function getAddonById(int $id): ?Product
    {
        return $this->getProductRepository()->findEnabledAddonById($id);
    }

    /**
     * @return list<array{product: Product, config: array}>
     */
    public function getSelectedAddonsForCart(Product $parentProduct, array $addons): array
    {
        $selectedAddons = [];
        foreach ($addons as $id => $addonConfig) {
            if (!isset($addonConfig['selected']) || !(bool) $addonConfig['selected']) {
                continue;
            }

            $addon = $this->getAddonById($id);
            if (!$addon instanceof Product) {
                $this->di['logger']->warning('Addon not found by id {id}', ['id' => $id]);

                continue;
            }

            if ($this->isRecurrentProductPricing($addon)) {
                $required = [
                    'period' => 'Addon period parameter not passed',
                ];
                $this->di['validator']->checkRequiredParamsForArray($required, $addonConfig);

                if (!$this->isProductPeriodEnabled($addon, (string) $addonConfig['period'])) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Selected billing period is invalid for the selected add-on');
                }
            }

            $addonConfig['quantity'] = $addon->isAllowQuantitySelect() ? max(1, (int) ($addonConfig['quantity'] ?? 1)) : 1;
            $addonConfig['parent_id'] = $parentProduct->getId();
            $selectedAddons[] = [
                'product' => $addon,
                'config' => $addonConfig,
            ];
        }

        return $selectedAddons;
    }

    public function isStockAvailable(Product|int $product, $qty): bool
    {
        $resolvedProduct = $this->resolveStockProduct($product);
        if ($resolvedProduct->isStockControl()) {
            return $resolvedProduct->getQuantityInStock() >= (int) $qty;
        }

        return true;
    }

    public function reduceStock(Product|int $product, $qty): bool
    {
        $resolvedProduct = $this->resolveStockProduct($product);
        if (!$resolvedProduct->isStockControl()) {
            return true;
        }

        $quantity = (int) $qty;
        if ($quantity <= 0) {
            // Subtracting a non-positive quantity would leave stock unchanged or inflate it.
            return true;
        }

        // A single statement, otherwise concurrent orders both read the same quantity and each
        // subtract from it, overselling the product. Zero rows means stock ran out meanwhile.
        $updated = $this->getProductRepository()->decrementStockIfAvailable(
            (int) $resolvedProduct->getId(),
            $quantity,
            new \DateTimeImmutable()
        );

        if ($updated === 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('Product :id is out of stock.', [':id' => $resolvedProduct->getId()], 831);
        }

        // The statement above bypassed the entity, so bring the in-memory copy back in line.
        $this->di['em']->refresh($resolvedProduct);

        return true;
    }

    public function reserveStockForOrder(Order $order): void
    {
        $productId = (int) $order->getProductId();
        if ($productId <= 0) {
            return;
        }

        $resolvedProduct = $this->findProductById($productId);
        $quantity = $order->getQuantity() ?? 1;
        if (!$resolvedProduct->isStockControl() || $quantity <= 0) {
            return;
        }

        $this->reduceStock($resolvedProduct, $quantity);

        $orderService = $this->di['mod_service']('Order');
        $orderService->updateOrderMeta($order, [
            \Box\Mod\Order\Service::META_STOCK_RESERVED_QTY => (string) $quantity,
        ]);
    }

    // Activation leaves the reservation meta untouched, so cancelling an order that already
    // went active does not restock it here - only never-activated reservations get released.
    public function releaseReservedStockForOrder(Order $order, string $reason): void
    {
        $orderId = (int) $order->getId();
        if ($orderId <= 0) {
            return;
        }

        $orderService = $this->di['mod_service']('Order');
        $metaRepository = $orderService->getOrderMetaRepository();

        // Unlike reserveStockForOrder(), callers of this method (order/invoice cancellation and
        // deletion) don't already run inside a transaction, so the meta delete and the stock
        // increment it authorizes need their own to avoid losing stock to a crash between them.
        $this->di['em']->wrapInTransaction(function () use ($order, $orderId, $reason, $metaRepository): void {
            $meta = $metaRepository->findOneByOrderIdAndName($orderId, \Box\Mod\Order\Service::META_STOCK_RESERVED_QTY);
            if ($meta === null) {
                return;
            }

            $quantity = (int) $meta->getValue();

            $deleted = $metaRepository->deleteByOrderIdAndName($orderId, \Box\Mod\Order\Service::META_STOCK_RESERVED_QTY);
            if ($deleted === 0 || $quantity <= 0) {
                // A concurrent release already claimed this reservation.
                return;
            }

            $productId = (int) $order->getProductId();
            if ($productId <= 0) {
                return;
            }

            $this->getProductRepository()->incrementStock($productId, $quantity, new \DateTimeImmutable());

            $resolvedProduct = $this->getProductRepository()->find($productId);
            if ($resolvedProduct instanceof Product) {
                // The statement above bypassed the entity, so bring the in-memory copy back in line.
                $this->di['em']->refresh($resolvedProduct);
            }

            $this->di['logger']->info('Released stock reservation for order #{order_id} ({reason})', ['order_id' => $orderId, 'reason' => $reason]);
        });
    }

    public function releaseReservedStockForInvoice(Invoice $invoice, string $reason): void
    {
        $invoiceId = (int) $invoice->getId();
        if ($invoiceId <= 0) {
            return;
        }

        $orderService = $this->di['mod_service']('Order');
        foreach ($orderService->getOrderRepository()->findByUnpaidInvoiceId($invoiceId) as $order) {
            $this->releaseReservedStockForOrder($order, $reason);
        }
    }

    private function getPeriods(Promo $model): array
    {
        return $this->getPromoSourceArray($model)['periods'] ?? [];
    }

    private function getProducts(Promo $model): array
    {
        return $this->getPromoSourceArray($model)['products'] ?? [];
    }

    /**
     * @return mixed[]
     */
    private function getAddonsApiArray(Product $model, bool $isAdmin = false): array
    {
        $addons = [];
        foreach ($this->getProductAddons($model, $isAdmin) as $addon) {
            $d = $this->toAddonArray($addon, true, $isAdmin);
            $addons[] = $d;
        }

        return $addons;
    }

    /**
     * @return mixed[]
     */
    public function getProductAddons(Product $model, bool $includeUnavailable = false): array
    {
        $ids = $this->normalizeProductIds($model->getAddons() ?? []);

        if ($ids === []) {
            return [];
        }

        return $this->getProductRepository()->findAddonsByIds($ids, (int) $model->getId(), $includeUnavailable);
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array<int, array{id: int, title: ?string, type: ?string, plugin: ?string}>
     */
    public function getProductSnapshotMap(array $ids): array
    {
        $result = [];
        foreach ($this->getProductRepository()->findByIds($this->normalizeProductIds($ids)) as $product) {
            $productId = $product->getId();
            if ($productId === null) {
                continue;
            }

            $result[$productId] = [
                'id' => $productId,
                'title' => $product->getTitle(),
                'type' => $product->getType(),
                'plugin' => $product->getPlugin(),
            ];
        }

        return $result;
    }

    public function getRelatedProductDiscountByProductId(int $productId, array $items, ?array $config = null): float
    {
        return $this->getRelatedProductDiscount($this->findProductById($productId), $items, $config);
    }

    public function getCartProductTitleById(int $productId, ?array $config = null): string
    {
        return $this->getCartProductTitle($this->findProductById($productId), $config);
    }

    public function getProductDiscountById(int $productId, Promo $promo, ?array $config = null, bool $allowPriceOverride = false)
    {
        return $this->getProductDiscount($this->findProductById($productId), $promo, $config, $allowPriceOverride);
    }

    /**
     * @return array{
     *   product_id: int,
     *   form_id: ?int,
     *   type: ?string,
     *   quantity: int|float|string,
     *   unit: string,
     *   price: float|int|string,
     *   setup_price: float|int|string,
     *   title: string,
     *   config: array
     * }
     */
    public function getCartProductViewData(CartProduct $item, bool $allowPriceOverride = false): array
    {
        $productId = $item->getProductId();
        $configValue = $item->getConfig();
        $product = $this->findProductById((int) $productId);
        $config = $configValue ?? [];
        $line = $this->getProductOrderLineConfig($product, $config, $allowPriceOverride);

        return [
            'product_id' => (int) $product->getId(),
            'form_id' => $product->getFormId(),
            'type' => $product->getType(),
            'quantity' => $line['quantity'],
            'unit' => $this->getProductUnit($product),
            'price' => $line['price'],
            'setup_price' => $line['setup_price'],
            'title' => $this->getCartProductTitle($product, $config),
            'config' => $config,
        ];
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array<int, ?string>
     */
    public function getProductPluginMap(array $ids): array
    {
        $result = [];
        foreach ($this->getProductSnapshotMap($ids) as $productId => $product) {
            $result[$productId] = $product['plugin'];
        }

        return $result;
    }

    public function getProductPluginById(int $id): ?string
    {
        return $this->getProductPluginMap([$id])[$id] ?? null;
    }

    public function toAddonArray(Product $model, $deep = true, bool $isAdmin = false): array
    {
        $productPayment = $this->requireProductPayment($model->getProductPayment());
        $pricing = $this->toProductPaymentApiArray($productPayment);
        $config = $model->getConfig() ?? [];

        $result = [
            'id' => $model->getId(),
            'type' => $model->getType(),
            'title' => $model->getTitle(),
            'slug' => $model->getSlug(),
            'description' => $model->getDescription(),
            'unit' => $this->getProductUnit($model),
            'plugin' => $model->getPlugin(),
            'allow_quantity_select' => $model->isAllowQuantitySelect(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
            'icon_url' => $model->getIconUrl(),

            'pricing' => $isAdmin ? $pricing : $this->getPublicPricing($pricing),
            'config' => $this->formatConfigForApi($isAdmin ? $config : $this->getPublicConfig($config)),
        ];

        if (!$isAdmin) {
            unset($result['plugin'], $result['created_at'], $result['updated_at']);
        }

        return $result;
    }

    /*
     * Product Promotion Functions
     */
    public function getPromoSearchQueryBuilder(array $data): QueryBuilder
    {
        return $this->getPromoRepository()->getSearchQueryBuilder($data);
    }

    public function createPromo($code, $type, $value, $products, $periods, $clientGroups, $requiresProducts, $data): int
    {
        if ($this->getPromoRepository()->findOneBy(['code' => $code]) instanceof Promo) {
            throw new \FOSSBilling\Core\Exception\InformationException('This promotion code already exists.');
        }

        $promo = new Promo();
        $promo->setCode($code);
        $this->applyPromoDataToEntity($promo, [
            ...$data,
            'type' => $type,
            'value' => $value,
            'products' => $products,
            'periods' => $periods,
            'client_groups' => $clientGroups,
            'requires_products' => $requiresProducts,
        ]);

        $this->di['em']->persist($promo);
        $this->di['em']->flush();
        $promoId = (int) $promo->getId();

        $this->di['logger']->info('Created new promotion code {promo_code}', ['promo_code' => $promo->getCode()]);

        return $promoId;
    }

    public function duplicatePromo(Promo $model): int
    {
        $promo = new Promo();
        $promo
            ->setCode($this->generateUniquePromoCode($model->getCode()))
            ->setDescription($model->getDescription())
            ->setType($model->getType())
            ->setValue($model->getValue())
            ->setActive(false)
            ->setFreeSetup($model->isFreeSetup())
            ->setOncePerClient($model->isOncePerClient())
            ->setRecurring($model->isRecurring())
            ->setUsed(0)
            ->setMaxUses($model->getMaxUses())
            ->setAutoApply($model->isAutoApply())
            ->setPriority($model->getPriority())
            ->setStackable($model->isStackable())
            ->setProducts($model->getProducts())
            ->setPeriods($model->getPeriods())
            ->setClientGroups($model->getClientGroups())
            ->setRequiresProducts($model->getRequiresProducts())
            ->setStartAt($model->getStartAt() !== null ? clone $model->getStartAt() : null)
            ->setEndAt($model->getEndAt() !== null ? clone $model->getEndAt() : null);

        $this->di['em']->persist($promo);
        $this->di['em']->flush();
        $promoId = (int) $promo->getId();

        $this->di['logger']->info('Duplicated promotion code {model_code} into new promotion code {promo_code}', ['model_code' => $model->getCode(), 'promo_code' => $promo->getCode()]);

        return $promoId;
    }

    public function findActivePromoByCode($code): ?Promo
    {
        return $this->getPromoRepository()->findActiveByCode((string) $code);
    }

    public function findPromoById(int $id): Promo
    {
        $promo = $this->getPromoRepository()->find($id);
        if (!$promo instanceof Promo) {
            throw new \FOSSBilling\Core\Exception\InformationException('Promo not found');
        }

        return $promo;
    }

    public function promoCanBeApplied(Promo $promo): bool
    {
        $promoData = $this->getPromoSourceArray($promo);

        if (empty($promoData['active'])) {
            return false;
        }

        $maxUses = (int) ($promoData['maxuses'] ?? 0);
        $used = (int) ($promoData['used'] ?? 0);
        if ($maxUses > 0 && $maxUses <= $used) {
            return false;
        }

        if (!empty($promoData['start_at']) && (strtotime((string) $promoData['start_at']) - time() > 0)) {
            return false;
        }

        if (!empty($promoData['end_at']) && (strtotime((string) $promoData['end_at']) - time() < 0)) {
            return false;
        }

        return true;
    }

    public function isPromoAvailableForClientGroup(Promo $promo, ?Client $client = null): bool
    {
        $promoData = $this->getPromoSourceArray($promo);
        $clientGroups = ($promoData['client_groups'] ?? []);

        if (empty($clientGroups)) {
            return true;
        }

        if ($client === null) {
            try {
                $client = $this->di['loggedin_client'];
            } catch (\Exception) {
                $client = null;
            }
        }

        if (is_null($client)) {
            return false;
        }

        $groupIds = $client->getGroupIds();
        if ($groupIds === []) {
            return false;
        }

        foreach ($groupIds as $groupId) {
            if (in_array($groupId, $clientGroups)) {
                return true;
            }
        }

        return false;
    }

    public function canClientUsePromo(Client $client, Promo $promo): bool
    {
        if (!$this->promoCanBeApplied($promo)) {
            return false;
        }

        $promoData = $this->getPromoSourceArray($promo);
        if (empty($promoData['once_per_client'])) {
            return true;
        }

        return !$this->clientHasActivePromoApplication($client, $promo);
    }

    public function usePromo(Promo $promo): void
    {
        $promoId = (int) ($this->getPromoSourceArray($promo)['id'] ?? 0);
        $affectedRows = $this->getPromoRepository()->incrementUsageIfAvailable($promoId, new \DateTimeImmutable());
        if ($affectedRows === 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('This promo code has reached its maximum number of uses.');
        }
    }

    public function reservePromoForOrder(Promo $promo, Order $order): void
    {
        $this->usePromo($promo);
        $promoData = $this->getPromoSourceArray($promo);

        $order->setPromoRecurring(!empty($promoData['recurring']));
        $order->setPromoUsed(1);
        $this->di['em']->persist($order);
    }

    public function getPromoDiscountTitle(Promo $promo, string $currency): string
    {
        $api_guest = $this->di['api_guest'];
        $promoData = $this->getPromoSourceArray($promo);

        return match ($promoData['type'] ?? null) {
            Promo::ABSOLUTE => __trans('Promotional Code: :code - :value Discount', [
                ':code' => $promoData['code'] ?? '',
                ':value' => $api_guest->currency_format(['code' => $currency, 'price' => $promoData['value'] ?? 0]),
            ]),
            Promo::PERCENTAGE => __trans('Promotional Code: :code - :value%', [
                ':code' => $promoData['code'] ?? '',
                ':value' => $promoData['value'] ?? 0,
            ]),
            default => __trans('Promotional Code: :code', [':code' => $promoData['code'] ?? '']),
        };
    }

    /**
     * @param list<Order> $orders
     */
    public function createCheckoutPromoRedemptions(
        Promo $promo,
        Client $client,
        array $orders,
        ?Invoice $invoice,
        string $status,
    ): void {
        if ($orders === []) {
            return;
        }

        foreach ($orders as $order) {
            $discount = $order->getDiscount() === null ? null : (float) $order->getDiscount();
            $currency = $order->getCurrency();
            $createdAt = $order->getCreatedAt()?->format('Y-m-d H:i:s');

            $redemption = $this->newPromoRedemption(
                $promo,
                $client,
                $order,
                $invoice,
                PromoRedemption::PHASE_CHECKOUT,
                $discount,
                $currency,
                $createdAt,
                $status,
            );

            $this->di['em']->persist($redemption);
        }

        $this->di['em']->flush();
    }

    /**
     * Multi-promo variant of createCheckoutPromoRedemptions().
     *
     * @param list<Promo>                   $promos                   promos applied to every order in $orders
     * @param list<Order>                   $orders
     * @param array<int, array<int, float>> $discountsByOrderAndPromo optional per-order, per-promo discount
     *                                                                amounts ([orderId => [promoId => amount]]).
     *                                                                Falls back to the order total discount for
     *                                                                single-promo calls, matching the legacy behavior.
     */
    public function createCheckoutPromoRedemptionsForPromos(
        array $promos,
        Client $client,
        array $orders,
        ?Invoice $invoice,
        string $status,
        array $discountsByOrderAndPromo = [],
    ): void {
        if ($promos === [] || $orders === []) {
            return;
        }

        $singlePromo = count($promos) === 1;
        foreach ($orders as $order) {
            $orderId = (int) $order->getId();
            $currency = $order->getCurrency();
            $createdAt = $order->getCreatedAt()?->format('Y-m-d H:i:s');

            foreach ($promos as $promo) {
                $promoId = (int) $promo->getId();
                $discount = $discountsByOrderAndPromo[$orderId][$promoId]
                    ?? ($singlePromo && $order->getDiscount() !== null ? (float) $order->getDiscount() : 0.0);

                $redemption = $this->newPromoRedemption(
                    $promo,
                    $client,
                    $order,
                    $invoice,
                    PromoRedemption::PHASE_CHECKOUT,
                    $discount,
                    $currency,
                    $createdAt,
                    $status,
                );

                $this->di['em']->persist($redemption);
            }
        }

        $this->di['em']->flush();
    }

    /**
     * Reserve usage counters for several promos against one order.
     *
     * The order keeps the highest-value promo as its primary promo_id for
     * backward compatibility (renewal lookups, reporting); every promo gets
     * its own checkout redemption row. promo_recurring follows the primary
     * promo only, so a one-time primary never renews just because a stacked
     * promo is recurring - stacked recurring promos carry forward through
     * their own checkout redemptions instead.
     *
     * @param list<Promo> $promos value-ordered, highest first
     */
    public function reservePromosForOrder(array $promos, Order $order): void
    {
        if ($promos === []) {
            return;
        }

        foreach ($promos as $promo) {
            $this->usePromo($promo);
        }

        $primary = $promos[0];
        $order->setPromoId((int) $primary->getId());
        $order->setPromoRecurring($primary->isRecurring());
        $order->setPromoUsed(1);
        $this->di['em']->persist($order);
    }

    /**
     * Release promo reservations left behind by a failed checkout.
     *
     * A normal checkout runs through the shared Doctrine transaction, so a
     * rollback removes these rows before this method finds them. The cleanup
     * remains useful when an older integration persists a reservation outside
     * that transaction. Only active checkout reservations are eligible; if none
     * remain, there is no safe usage counter adjustment to make.
     *
     * @param list<int> $orderIds      order IDs from the failed checkout
     * @param int       $reservedCount number of successful reservations
     */
    public function compensateCheckoutPromoFailure(Promo $promo, array $orderIds, int $reservedCount): void
    {
        if ($reservedCount <= 0 || $orderIds === []) {
            return;
        }

        $promoId = (int) ($this->getPromoSourceArray($promo)['id'] ?? 0);
        if ($promoId <= 0) {
            return;
        }

        $redemptionRepository = $this->getPromoRedemptionRepository();
        $promoRepository = $this->getPromoRepository();
        $this->di['em']->wrapInTransaction(function () use ($redemptionRepository, $promoRepository, $promo, $orderIds, $promoId): void {
            $redemptions = $redemptionRepository->findBy([
                'promo' => $promo,
                'clientOrderId' => $orderIds,
                'phase' => PromoRedemption::PHASE_CHECKOUT,
                'status' => PromoRedemption::STATUS_RESERVED,
            ]);
            if ($redemptions === []) {
                // The checkout transaction may already have rolled back these
                // rows. Do not decrement from the caller's count when there is
                // nothing left to remove.
                return;
            }

            foreach ($redemptions as $redemption) {
                $this->di['em']->remove($redemption);
            }
            $this->di['em']->flush();

            $promoRepository->decrementUsage($promoId, count($redemptions), new \DateTimeImmutable());
        });
    }

    public function getPromoStackingMode(): string
    {
        try {
            $mode = $this->di['mod_service']('system')->getParamValue('promo_stacking_mode', self::STACKING_BEST_SINGLE);
        } catch (\Exception) {
            return self::STACKING_BEST_SINGLE;
        }

        return match ($mode) {
            self::STACKING_STACK_ALL,
            self::STACKING_PRIORITY_FIRST => $mode,
            default => self::STACKING_BEST_SINGLE,
        };
    }

    /**
     * Find automatic promotions eligible for the given client and product lines.
     *
     * @param list<array{product: Product, config?: array}> $lines product lines to test applicability against
     *
     * @return list<array{promo: Promo, discount: float}> eligible promos with their total discount
     *                                                    across all applicable lines (base currency)
     */
    public function findEligibleAutoPromos(Client $client, array $lines, bool $allowPriceOverride = false): array
    {
        if ($lines === []) {
            return [];
        }

        $eligible = [];
        foreach ($this->getPromoRepository()->findAutoApplyPromos() as $promo) {
            if (!$this->promoCanBeApplied($promo)) {
                continue;
            }

            if (!$this->isPromoAvailableForClientGroup($promo, $client)) {
                continue;
            }

            if (!$this->canClientUsePromo($client, $promo)) {
                continue;
            }

            if (!$this->isPromoCartConditionMet($promo, $lines)) {
                continue;
            }

            $discount = 0.0;
            foreach ($lines as $line) {
                $product = $line['product'];
                $config = $line['config'] ?? [];
                if (!$this->isPromoApplicableToProduct($promo, $product, $config)) {
                    continue;
                }

                $discount += (float) $this->getProductDiscount($product, $promo, $config, $allowPriceOverride);
            }

            if ($discount <= 0) {
                continue;
            }

            $eligible[] = ['promo' => $promo, 'discount' => $discount];
        }

        return $eligible;
    }

    /**
     * Narrow eligible automatic promos down to the ones that actually apply,
     * according to the configured stacking mode.
     *
     * @param list<array{promo: Promo, discount: float}> $eligible
     *
     * @return list<Promo>
     */
    public function resolvePromosToApply(array $eligible): array
    {
        if ($eligible === []) {
            return [];
        }

        usort($eligible, static fn (array $a, array $b): int => $b['promo']->getPriority() <=> $a['promo']->getPriority()
            ?: $b['discount'] <=> $a['discount']);

        $mode = $this->getPromoStackingMode();

        if ($mode === self::STACKING_PRIORITY_FIRST) {
            return [$eligible[0]['promo']];
        }

        if ($mode === self::STACKING_BEST_SINGLE) {
            $best = $eligible[0];
            foreach ($eligible as $candidate) {
                if ($candidate['discount'] > $best['discount']) {
                    $best = $candidate;
                }
            }

            return [$best['promo']];
        }

        // STACKING_STACK_ALL: every stackable promo applies, plus at most one
        // non-stackable promo (the most valuable one).
        $result = [];
        $bestNonStackable = null;
        foreach ($eligible as $candidate) {
            if ($candidate['promo']->isStackable()) {
                $result[] = $candidate['promo'];

                continue;
            }

            if ($bestNonStackable === null || $candidate['discount'] > $bestNonStackable['discount']) {
                $bestNonStackable = $candidate;
            }
        }

        if ($bestNonStackable !== null) {
            $result[] = $bestNonStackable['promo'];
        }

        // Highest-value promo first so it becomes the order's primary promo.
        $discounts = [];
        foreach ($eligible as $candidate) {
            $discounts[(int) $candidate['promo']->getId()] = $candidate['discount'];
        }

        usort($result, static fn (Promo $a, Promo $b): int => ($discounts[(int) $b->getId()] ?? 0.0) <=> ($discounts[(int) $a->getId()] ?? 0.0));

        return $result;
    }

    /**
     * Convenience wrapper: eligible automatic promos narrowed by stacking mode.
     *
     * @param list<array{product: Product, config?: array}> $lines
     *
     * @return list<Promo>
     */
    public function resolveAutoPromosForLines(Client $client, array $lines, bool $allowPriceOverride = false): array
    {
        return $this->resolvePromosToApply($this->findEligibleAutoPromos($client, $lines, $allowPriceOverride));
    }

    /**
     * Resolve an admin-supplied promo reference (code wins over id).
     *
     * Returns null when neither is given. Throws when a given reference does
     * not resolve to a usable promo.
     */
    public function resolvePromoReference(?string $code, ?int $id): ?Promo
    {
        if ($code !== null && trim($code) !== '') {
            $promo = $this->findActivePromoByCode(trim($code));
            if (!$promo instanceof Promo) {
                throw new \FOSSBilling\Core\Exception\InformationException('The promo code has expired or does not exist');
            }

            return $promo;
        }

        if ($id !== null && $id > 0) {
            $promo = $this->findPromoById($id);
            if (!$this->promoCanBeApplied($promo)) {
                throw new \FOSSBilling\Core\Exception\InformationException('The promo code has expired or does not exist');
            }

            return $promo;
        }

        return null;
    }

    /**
     * Release reserved checkout redemptions for one promo on one order (used
     * when an admin removes a promo from an unpaid invoice). Only reserved
     * rows are eligible; usage counters are decremented accordingly.
     *
     * @return int number of released redemptions
     */
    public function releaseCheckoutPromoRedemptions(Order $order, Promo $promo, string $reason, ?Invoice $invoice = null): int
    {
        $criteria = [
            'clientOrderId' => (int) $order->getId(),
            'promo' => $promo,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_RESERVED,
        ];
        if ($invoice instanceof Invoice) {
            $criteria['invoiceId'] = (int) $invoice->getId();
        }

        $redemptions = $this->getPromoRedemptionRepository()->findBy($criteria);
        if ($redemptions === []) {
            return 0;
        }

        $count = count($redemptions);
        $this->releasePromoRedemptions($redemptions, $reason);

        return $count;
    }

    /**
     * Recurring promos previously applied to an order at checkout, excluding
     * the order's primary promo.
     *
     * @return list<Promo>
     */
    public function findCommittedCheckoutPromosForOrder(Order $order, ?int $excludePromoId = null): array
    {
        $redemptions = $this->getPromoRedemptionRepository()->findBy([
            'clientOrderId' => (int) $order->getId(),
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ]);

        $promos = [];
        foreach ($redemptions as $redemption) {
            $promo = $redemption->getPromo();
            if (!$promo instanceof Promo) {
                continue;
            }

            $promoId = (int) $promo->getId();
            if ($excludePromoId !== null && $promoId === $excludePromoId) {
                continue;
            }

            if (!$promo->isRecurring()) {
                continue;
            }

            $promos[$promoId] = $promo;
        }

        return array_values($promos);
    }

    /**
     * @return array{
     *     promo: Promo,
     *     discount_amount: float,
     *     title: string,
     *     currency: string
     * }|null
     */
    public function getRenewalPromoAdjustment(Order $order, float $price, float $quantity): ?array
    {
        return $this->getRenewalPromoAdjustments($order, $price, $quantity)[0] ?? null;
    }

    /**
     * Renewal adjustments for the order's primary promo plus any additional
     * recurring promos stacked onto it at checkout. The total is capped at the
     * order total.
     *
     * @return list<array{
     *     promo: Promo,
     *     discount_amount: float,
     *     title: string,
     *     currency: string
     * }>
     */
    public function getRenewalPromoAdjustments(Order $order, float $price, float $quantity): array
    {
        $orderTotal = $price * $quantity;
        if ($orderTotal <= 0) {
            return [];
        }

        // Additional stacked promos are valued first so the primary promo can
        // be charged with the remainder of the historical order discount.
        // Gated on the primary promo id alone (not promo_recurring): a
        // one-time primary must not renew itself, but recurring promos
        // stacked beside it still carry forward through their own checkout
        // redemptions. Orders without a primary promo cannot have stacked
        // promos (applying promos always records a primary), so skip the
        // lookup entirely then.
        $additionalAmounts = [];
        $additionalPromos = $order->getPromoId() !== null
            ? $this->findCommittedCheckoutPromosForOrder($order, $order->getPromoId())
            : [];
        foreach ($additionalPromos as $promo) {
            $discountAmount = $this->getRecurringPromoDiscountForOrder($order, $promo);
            if ($discountAmount !== null && $discountAmount > 0) {
                $additionalAmounts[(int) $promo->getId()] = ['promo' => $promo, 'discount' => $discountAmount];
            }
        }

        $adjustments = [];
        $allocated = 0.0;

        $primary = $this->getPrimaryRenewalPromoAdjustment($order, $price, $quantity, array_sum(array_column($additionalAmounts, 'discount')));
        if ($primary !== null) {
            $adjustments[] = $primary;
            $allocated += $primary['discount_amount'];
        }

        foreach ($additionalAmounts as $entry) {
            $remaining = $orderTotal - $allocated;
            if ($remaining <= 0) {
                break;
            }

            $discountAmount = min($entry['discount'], $remaining);
            $allocated += $discountAmount;

            $adjustments[] = [
                'promo' => $entry['promo'],
                'discount_amount' => $discountAmount,
                'title' => $this->getPromoDiscountTitle($entry['promo'], $order->getCurrency() ?? ''),
                'currency' => $order->getCurrency() ?? '',
            ];
        }

        return $adjustments;
    }

    /**
     * @return array{
     *     promo: Promo,
     *     discount_amount: float,
     *     title: string,
     *     currency: string
     * }|null
     */
    private function getPrimaryRenewalPromoAdjustment(Order $order, float $price, float $quantity, float $stackedDiscount): ?array
    {
        $promoRecurring = $order->isPromoRecurring();
        $promoId = $order->getPromoId();
        if (!$promoRecurring || !$promoId) {
            return null;
        }

        $productId = $order->getProductId();
        $currency = $order->getCurrency() ?? '';
        $product = $this->findProductById((int) $productId);

        if ($product->getType() !== self::DOMAIN) {
            try {
                $promo = $this->findPromoById((int) $promoId);
            } catch (\FOSSBilling\Core\Exception\BaseException) {
                return null;
            }
        } else {
            $promo = $this->findPromoById((int) $promoId);
        }

        if ($product->getType() !== self::DOMAIN) {
            // Stacked orders store their combined discount on the order, but
            // each promo's own checkout share is recorded separately.
            $discountAmount = $this->getRecurringPromoDiscountForOrder($order, $promo);
            // Preserve renewal behavior for orders created before
            // per-promo redemption amounts were recorded.
            $discountAmount ??= max(0.0, (float) ($order->getDiscount() ?? 0) - $stackedDiscount);
        } else {
            $config = $this->getDomainRenewalConfig($order);
            $discountAmount = $this->getRenewalProductDiscount($product, $promo, $config);

            $currencyService = $this->di['mod_service']('Currency');
            $currencyRepository = $currencyService->getCurrencyRepository();
            $rate = $currencyRepository->getRateByCode($currency);
            if ($rate === null) {
                throw new \FOSSBilling\Core\Exception\BaseException("Currency conversion rate cannot be determined for code {$currency}");
            }

            $discountAmount *= $rate;
        }

        $orderTotal = $price * $quantity;
        $discountAmount = min($discountAmount, $orderTotal);
        if ($discountAmount <= 0) {
            return null;
        }

        return [
            'promo' => $promo,
            'discount_amount' => $discountAmount,
            'title' => $this->getPromoDiscountTitle($promo, $currency),
            'currency' => $currency,
        ];
    }

    /**
     * Renewal discount for one specific recurring promo on an order.
     *
     * Non-domain products reuse the promo's recorded checkout amount so
     * admin price overrides are respected; domain products are repriced from
     * current registrar data, matching the primary-promo behavior.
     */
    private function getRecurringPromoDiscountForOrder(Order $order, Promo $promo): ?float
    {
        $product = $this->findProductById((int) $order->getProductId());
        $currency = $order->getCurrency() ?? '';

        if ($product->getType() === self::DOMAIN) {
            $config = $this->getDomainRenewalConfig($order);
            $discountAmount = $this->getRenewalProductDiscount($product, $promo, $config);

            $currencyService = $this->di['mod_service']('Currency');
            $currencyRepository = $currencyService->getCurrencyRepository();
            $rate = $currencyRepository->getRateByCode($currency);
            if ($rate === null) {
                throw new \FOSSBilling\Core\Exception\BaseException("Currency conversion rate cannot be determined for code {$currency}");
            }

            return $discountAmount * $rate;
        }

        $redemptions = $this->getPromoRedemptionRepository()->findBy([
            'clientOrderId' => (int) $order->getId(),
            'promo' => $promo,
            'phase' => PromoRedemption::PHASE_CHECKOUT,
            'status' => PromoRedemption::STATUS_COMMITTED,
        ]);

        $discountAmount = 0.0;
        foreach ($redemptions as $redemption) {
            $discountAmount += (float) ($redemption->getDiscountAmount() ?? 0);
        }

        return $redemptions === [] ? null : $discountAmount;
    }

    public function toPromoApiArray(Promo $model, $deep = false, $identity = null)
    {
        return $this->enrichPromoApiArray($this->getPromoApiSourceArray($model), $deep, $identity);
    }

    public function enrichPromoApiArray(array $result, $deep = false, $identity = null): array
    {
        $products = !empty($result['products']) ? $this->getProductTitlesByIds($result['products']) : null;
        $requiredProducts = !empty($result['requires_products']) ? $this->getProductTitlesByIds($result['requires_products']) : null;
        $clientGroups = null;
        if (!empty($result['client_groups'])) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }
            $arr = new \FOSSBilling\Core\Utils\Arr();
            $arr->setDi($this->di);
            $clientGroups = $arr->getPairsForTableByIds('client_group', $result['client_groups']);
        }
        $usageStats = $deep ? $this->getPromoUsageStatsByValues((int) $result['id'], (int) ($result['used'] ?? 0), isset($result['maxuses']) ? (int) $result['maxuses'] : null) : null;
        $redemptionCount = $usageStats['recorded_applications'] ?? $this->getPromoRedemptionCountById((int) $result['id']);

        $result['applies_to'] = $products;
        $result['requires'] = $requiredProducts;
        $result['cgroups'] = $clientGroups;
        $result['products'] ??= [];
        $result['requires_products'] ??= [];
        $result['periods'] ??= [];
        $result['client_groups'] ??= [];
        $result['redemption_count'] = $redemptionCount;
        $result['can_be_deleted'] = !$this->hasPromoRedemptionHistoryById((int) $result['id'], $redemptionCount);
        if ($usageStats !== null) {
            $result['usage_stats'] = $usageStats;
        }

        return $result;
    }

    public function enrichPromoRedemptionApiArray(array $row): array
    {
        $result = $row;
        $result['client'] = null;
        $result['order'] = null;
        $result['invoice'] = null;

        if (!empty($result['client_id'])) {
            $client = $this->getPromoRedemptionRepository()->findClientSummary((int) $result['client_id']);

            $result['client'] = [
                'id' => (int) $result['client_id'],
                'first_name' => $client['first_name'] ?? null,
                'last_name' => $client['last_name'] ?? null,
                'email' => $client['email'] ?? null,
            ];
        }

        if (!empty($result['client_order_id'])) {
            $order = $this->getPromoRedemptionRepository()->findOrderSummary((int) $result['client_order_id']);

            $result['order'] = [
                'id' => (int) $result['client_order_id'],
                'title' => $order['title'] ?? null,
                'created_at' => $order['created_at'] ?? null,
            ];
        }

        if (!empty($result['invoice_id'])) {
            $invoice = $this->getPromoRedemptionRepository()->findInvoiceSummary((int) $result['invoice_id']);

            // serie_nr is not a stored column; it is the invoice serie followed
            // by the zero-padded number, matching how the Invoice module builds it.
            $serieNr = null;
            if ($invoice !== null && isset($invoice['serie'])) {
                $padding = $this->di['mod_service']('system')->getParamValue('invoice_number_padding');
                $padding = ($padding !== null && $padding !== '') ? (int) $padding : 5;
                $nr = is_numeric($invoice['nr'] ?? null) ? (int) $invoice['nr'] : (int) ($invoice['id'] ?? $result['invoice_id']);
                $serieNr = $invoice['serie'] . sprintf('%0' . $padding . 's', $nr);
            }

            $result['invoice'] = [
                'id' => (int) $result['invoice_id'],
                'serie_nr' => $serieNr,
                'status' => $invoice['status'] ?? null,
                'created_at' => $invoice['created_at'] ?? null,
            ];
        }

        return $result;
    }

    public function createPromoRedemption(
        Promo $promo,
        Client $client,
        ?Order $order,
        ?Invoice $invoice,
        string $phase,
        ?float $discountAmount,
        ?string $currency,
        ?string $createdAt = null,
        string $status = PromoRedemption::STATUS_COMMITTED,
    ): int {
        $redemption = $this->newPromoRedemption($promo, $client, $order, $invoice, $phase, $discountAmount, $currency, $createdAt, $status);
        // Callers of this method add a price discount only; they never
        // waive a setup fee, so the snapshot must not claim one.
        $redemption->setFreeSetup(false);
        $this->di['em']->persist($redemption);
        $this->di['em']->flush();

        return (int) $redemption->getId();
    }

    public function clientHasActivePromoApplication(Client $client, Promo $promo): bool
    {
        $promoId = (int) ($this->getPromoSourceArray($promo)['id'] ?? 0);

        $clientId = (int) $client->getId();

        return $this->getPromoRedemptionRepository()->clientHasActiveCheckoutApplication($promoId, $clientId);
    }

    /**
     * Locking variant of clientHasActivePromoApplication(), for the checkout transaction.
     * Promos without the once-per-client flag never lock: there is nothing to serialize.
     */
    public function clientHasActivePromoApplicationForUpdate(Client $client, Promo $promo): bool
    {
        $promoData = $this->getPromoSourceArray($promo);
        if (empty($promoData['once_per_client'])) {
            return false;
        }

        $promoId = (int) ($promoData['id'] ?? 0);

        $clientId = (int) $client->getId();

        return $this->getPromoRedemptionRepository()->clientHasActiveCheckoutApplicationForUpdate($promoId, $clientId);
    }

    public function commitReservedPromoRedemptionsForInvoice(Invoice $invoice): void
    {
        $redemptions = $this->getPromoRedemptionRepository()->findBy([
            'invoiceId' => (int) $invoice->getId(),
            'status' => PromoRedemption::STATUS_RESERVED,
        ]);

        if ($redemptions === []) {
            return;
        }

        $committedAt = $invoice->getPaidAt() ?? new \DateTimeImmutable();
        foreach ($redemptions as $redemption) {
            if (!$redemption instanceof PromoRedemption) {
                continue;
            }

            $redemption
                ->setStatus(PromoRedemption::STATUS_COMMITTED)
                ->setCommittedAt(clone $committedAt)
                ->setReleasedAt(null)
                ->setReleaseReason(null);
        }

        $this->di['em']->flush();
    }

    public function releaseReservedPromoRedemptionsForInvoice(Invoice $invoice, string $reason): void
    {
        $redemptions = $this->getPromoRedemptionRepository()->findBy([
            'invoiceId' => (int) $invoice->getId(),
            'status' => PromoRedemption::STATUS_RESERVED,
        ]);

        $this->releasePromoRedemptions($redemptions, $reason);
    }

    public function releaseReservedPromoRedemptionsForOrder(Order $order, string $reason, ?int $invoiceId = null): void
    {
        $orderId = $order->getId();
        $criteria = [
            'clientOrderId' => (int) $orderId,
            'status' => PromoRedemption::STATUS_RESERVED,
        ];
        if ($invoiceId !== null) {
            $criteria['invoiceId'] = $invoiceId;
        }
        $redemptions = $this->getPromoRedemptionRepository()->findBy($criteria);

        $this->releasePromoRedemptions($redemptions, $reason);
    }

    /**
     * Move reserved promo redemptions to another invoice when their orders
     * move with it (e.g. invoice reissue), so paying the new invoice commits
     * them instead of leaving them stranded on a canceled one.
     *
     * @param int[] $orderIds
     *
     * @return int number of transferred redemptions
     */
    public function transferReservedPromoRedemptionsForOrders(array $orderIds, Invoice $invoice): int
    {
        $orderIds = array_values(array_unique(array_map(intval(...), $orderIds)));
        if ($orderIds === []) {
            return 0;
        }

        $redemptions = $this->getPromoRedemptionRepository()->findBy([
            'clientOrderId' => $orderIds,
            'status' => PromoRedemption::STATUS_RESERVED,
        ]);

        $transferred = 0;
        foreach ($redemptions as $redemption) {
            if (!$redemption instanceof PromoRedemption) {
                continue;
            }

            $redemption->setInvoiceId((int) $invoice->getId());
            ++$transferred;
        }

        if ($transferred > 0) {
            $this->di['em']->flush();
        }

        return $transferred;
    }

    public function updatePromo(Promo $model, array $data = []): bool
    {
        $promo = $model;
        if (($data['code'] ?? null) !== null && $data['code'] !== $promo->getCode()) {
            $existing = $this->getPromoRepository()->findOneBy(['code' => $data['code']]);
            if ($existing instanceof Promo && $existing->getId() !== $promo->getId()) {
                throw new \FOSSBilling\Core\Exception\InformationException('This promotion code already exists.');
            }
        }

        $this->applyPromoDataToEntity($promo, $data);
        $this->di['em']->flush();

        $this->di['logger']->info('Update promo code {promo_code}', ['promo_code' => $promo->getCode()]);

        return true;
    }

    public function deletePromo(Promo $model): bool
    {
        $promo = $model;
        $promoId = (int) $promo->getId();
        if ($this->hasPromoRedemptionHistoryById($promoId)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Promotions with redemption history cannot be deleted. Disable the promotion instead.');
        }

        $this->di['em']->remove($promo);
        $this->di['em']->flush();

        $this->di['logger']->info('Removed promo code {promo_code}', ['promo_code' => $promo->getCode()]);

        return true;
    }

    public function isPromoLinkedToProduct(Promo $promo, Product $product): bool
    {
        if ($product->isAddon()) {
            return false;
        }

        $products = $this->getProducts($promo);
        if (empty($products)) {
            return true;
        }

        return in_array($product->getId(), $products);
    }

    /**
     * Resolve initial order line pricing for a product from the active pricing backend.
     *
     * @return array{price: float|int|string, quantity: int|float|string, setup_price?: float|int|string}
     */
    public function getProductOrderLineConfig(Product $product, ?array $config = null, bool $allowPriceOverride = false): array
    {
        if ($product->getType() === self::DOMAIN) {
            return $this->getDomainOrderLineConfig($config ?? []);
        }

        $quantity = max(1, (int) ($config['quantity'] ?? 1));
        $price = (float) $this->getProductPrice($product, $config);

        $override = ($config ?? [])[self::PRICE_OVERRIDE_KEY] ?? null;
        if ($allowPriceOverride && is_numeric($override) && (float) $override >= 0) {
            $price = (float) $override;
        }

        return [
            'price' => $price,
            'quantity' => $quantity,
            'setup_price' => $this->getProductSetupPrice($product, $config),
        ];
    }

    /**
     * Resolve renewal line pricing for a product from the active pricing backend.
     *
     * @return array{price: float|int|string, quantity: int|float|string, setup_price?: float|int|string}
     */
    public function getProductRenewalLineConfig(Product $product, ?array $config = null): array
    {
        if ($product->getType() === self::DOMAIN) {
            return $this->getDomainRenewalLineConfig($config ?? []);
        }

        return $this->getProductOrderLineConfig($product, $config);
    }

    public function getProductSetupPrice(Product $product, ?array $config = null): float
    {
        if ($product->getType() === self::DOMAIN) {
            return 0.0;
        }

        $pp = $this->requireProductPayment($product->getProductPayment());

        if ($pp->getType() == ProductPayment::FREE) {
            return 0.0;
        }

        if ($pp->getType() == ProductPayment::ONCE) {
            return $pp->getOnceSetupPrice();
        }

        if ($pp->getType() == ProductPayment::RECURRENT) {
            return $this->getEnabledProductPaymentPeriod($pp, (string) ($config['period'] ?? ''))->getSetupPrice();
        }

        throw new \FOSSBilling\Core\Exception\InformationException('Product :id has an invalid pricing type. Please contact the administrator.', [':id' => $product->getId()]);
    }

    public function getProductPrice(Product $product, ?array $config = null): float|int|string
    {
        if ($product->getType() === self::DOMAIN) {
            return $this->getDomainProductPrice($config ?? []);
        }

        $pp = $this->requireProductPayment($product->getProductPayment());

        if ($pp->getType() == ProductPayment::FREE) {
            return 0.0;
        }

        if ($pp->getType() == ProductPayment::ONCE) {
            return $pp->getOncePrice();
        }

        if ($pp->getType() == ProductPayment::RECURRENT) {
            if (!isset($config['period'])) {
                throw new \FOSSBilling\Core\Exception\BaseException('Product :id payment type is recurrent, but period was not selected', [':id' => $product->getId()]);
            }

            return $this->getEnabledProductPaymentPeriod($pp, (string) $config['period'])->getPrice();
        }

        throw new \FOSSBilling\Core\Exception\InformationException('Product :id has an invalid pricing type. Please contact the administrator.', [':id' => $product->getId()]);
    }

    private function getEnabledProductPaymentPeriod(ProductPayment $pp, string $code): ProductPaymentPeriod
    {
        // Validate the code shape/range up front so a malformed period gives a clear error.
        try {
            $code = (new Period($code))->getCode();
        } catch (\FOSSBilling\Core\Exception\BaseException) {
            throw new \FOSSBilling\Core\Exception\InformationException('Selected billing period is not available for this product');
        }

        $period = $pp->getPeriod($code);
        if (!$period instanceof ProductPaymentPeriod || !$period->isEnabled()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Selected billing period is not available for this product');
        }

        return $period;
    }

    private function requireProductPayment(?ProductPayment $productPayment): ProductPayment
    {
        if (!$productPayment instanceof ProductPayment) {
            throw new \FOSSBilling\Core\Exception\InformationException('Product payment not found');
        }

        return $productPayment;
    }

    private function validateIconUrl(?string $iconUrl): void
    {
        if ($iconUrl !== null && mb_strlen($iconUrl, 'UTF-8') > 255) {
            throw new \FOSSBilling\Core\Exception\InformationException('Icon URL must not exceed 255 characters.');
        }
    }

    private function createDefaultProductPayment(): ProductPayment
    {
        $productPayment = new ProductPayment();
        $productPayment->setType(ProductPayment::FREE);
        $this->di['em']->persist($productPayment);
        $this->di['em']->flush();

        return $productPayment;
    }

    private function generateUniqueProductSlug(string $title): string
    {
        $baseSlug = \FOSSBilling\Core\Utils\Str::slug($title);
        $slug = $baseSlug;

        while ($this->getProductRepository()->findOneBy(['slug' => $slug]) instanceof Product) {
            $suffix = '-' . random_int(1, 9999);
            $slug = rtrim(substr($baseSlug, 0, 255 - strlen($suffix)), '-') . $suffix;
        }

        return $slug;
    }

    private function resolveStockProduct(Product|int $product): Product
    {
        if ($product instanceof Product) {
            return $product;
        }

        return $this->findProductById($product);
    }

    /**
     * @param mixed[] $ids
     *
     * @return list<int>
     */
    private function normalizeProductIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(intval(...), $ids),
            static fn (int $id): bool => $id > 0
        )));
    }

    /**
     * @param array<string, mixed> $pricing
     */
    private function applyPricingToProductPayment(ProductPayment $productPayment, array $pricing): void
    {
        $productPayment->setType((string) $pricing['type']);

        if ($pricing['type'] == ProductPayment::ONCE) {
            $productPayment
                ->setOnceSetupPrice((float) ($pricing['once']['setup'] ?? 0))
                ->setOncePrice((float) ($pricing['once']['price'] ?? 0));
        }

        if ($pricing['type'] == ProductPayment::RECURRENT) {
            $submitted = is_array($pricing['recurrent'] ?? null) ? $pricing['recurrent'] : [];

            $existingByCode = [];
            foreach ($productPayment->getPeriods() as $existingPeriod) {
                $existingByCode[$existingPeriod->getCode()] = $existingPeriod;
            }

            $submittedCodes = [];
            $sortOrder = 0;
            foreach ($submitted as $rawCode => $periodPricing) {
                if (!is_array($periodPricing)) {
                    continue;
                }

                try {
                    $code = (new Period((string) $rawCode))->getCode();
                } catch (\FOSSBilling\Core\Exception\BaseException) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Invalid billing period :period', [':period' => (string) $rawCode]);
                }

                $submittedCodes[$code] = true;

                $periodEntity = $existingByCode[$code] ?? new ProductPaymentPeriod();
                $periodEntity
                    ->setCode($code)
                    ->setPrice((float) ($periodPricing['price'] ?? 0))
                    ->setSetupPrice((float) ($periodPricing['setup'] ?? 0))
                    ->setEnabled((bool) ($periodPricing['enabled'] ?? false))
                    ->setSortOrder($sortOrder++);

                if (!isset($existingByCode[$code])) {
                    $productPayment->addPeriod($periodEntity);
                    $this->di['em']->persist($periodEntity);
                }
            }

            if ($submittedCodes === []) {
                throw new \FOSSBilling\Core\Exception\InformationException('At least one billing period must be configured for a recurring product');
            }

            foreach ($existingByCode as $code => $existingPeriod) {
                if (!isset($submittedCodes[$code])) {
                    $productPayment->removePeriod($existingPeriod);
                }
            }
        }
    }

    public function findProductById(int $id): Product
    {
        $product = $this->getProductRepository()->find($id);
        if (!$product instanceof Product) {
            throw new \FOSSBilling\Core\Exception\InformationException('Product not found');
        }

        return $product;
    }

    public function getProductModuleService(Product $product): object
    {
        $type = $product->getType();
        if ($type === null || $type === '') {
            throw new \FOSSBilling\Core\Exception\BaseException('Product type could not be determined.');
        }

        return $this->di['mod_service']('service' . $type);
    }

    /**
     * @return array<string, mixed>
     */
    private function getProductValidationData(Product $product): array
    {
        return [
            'id' => $product->getId(),
            'product_category_id' => $product->getProductCategory()?->getId(),
            'product_payment_id' => $product->getProductPayment()?->getId(),
            'form_id' => $product->getFormId(),
            'title' => $product->getTitle(),
            'description' => $product->getDescription(),
            'unit' => $this->getProductUnit($product),
            'status' => $product->getStatus(),
            'config' => $product->getConfig() ?? [],
            'plugin' => $product->getPlugin(),
            'type' => $product->getType(),
        ];
    }

    public function isPromoApplicableToProduct(Promo $promo, Product $product, ?array $config = null): bool
    {
        if (!$this->isPromoLinkedToProduct($promo, $product)) {
            return false;
        }

        if (isset($config['period'])) {
            $periods = $this->getPeriods($promo);
            if (!empty($periods) && !in_array($config['period'], $periods)) {
                return false;
            }
        }

        return true;
    }

    public function isPromoApplicableToProductById(int $productId, Promo $promo, ?array $config = null): bool
    {
        return $this->isPromoApplicableToProduct($promo, $this->findProductById($productId), $config);
    }

    /**
     * Product ids that must all be present in the cart for the promo's
     * bundle condition to hold. Empty means no condition.
     *
     * @return list<int>
     */
    public function getPromoRequiredProducts(Promo $promo): array
    {
        return $this->normalizeProductIds($this->getPromoSourceArray($promo)['requires_products'] ?? []);
    }

    /**
     * Required product ids missing from the given cart product ids.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function findMissingRequiredProductIds(Promo $promo, array $productIds): array
    {
        $required = $this->getPromoRequiredProducts($promo);
        if ($required === []) {
            return [];
        }

        $present = array_map(intval(...), $productIds);

        return array_values(array_diff($required, $present));
    }

    /**
     * Whether the cart lines satisfy the promo's bundle condition.
     *
     * @param list<array{product?: Product, config?: array}> $lines
     */
    public function isPromoCartConditionMet(Promo $promo, array $lines): bool
    {
        $productIds = [];
        foreach ($lines as $line) {
            $product = $line['product'] ?? null;
            $id = $product instanceof Product ? $product->getId() : null;
            if ($id !== null) {
                $productIds[] = $id;
            }
        }

        return $this->findMissingRequiredProductIds($promo, $productIds) === [];
    }

    public function getProductDiscount(Product $product, Promo $promo, ?array $config = null, bool $allowPriceOverride = false)
    {
        if (!$this->isPromoApplicableToProduct($promo, $product, $config)) {
            return 0;
        }

        $line = $this->getProductOrderLineConfig($product, $config, $allowPriceOverride);
        $price = $line['price'] * $line['quantity'];

        if ($price == 0) {
            return 0;
        }

        $discount = 0;

        $promoData = $this->getPromoSourceArray($promo);

        switch ($promoData['type'] ?? null) {
            case Promo::ABSOLUTE:
                $discount += (float) ($promoData['value'] ?? 0);

                break;

            case Promo::PERCENTAGE:
                $discount += round($price * (float) ($promoData['value'] ?? 0) / 100, 2);

                break;

            default:
                break;
        }

        return $discount;
    }

    public function getRenewalProductDiscount(Product $product, Promo $promo, ?array $config = null): float
    {
        if (!$this->isPromoApplicableToProduct($promo, $product, $config)) {
            return 0;
        }

        $line = $this->getProductRenewalLineConfig($product, $config);
        $price = $line['price'] * $line['quantity'];

        if ($price == 0) {
            return 0;
        }

        $promoData = $this->getPromoSourceArray($promo);

        return match ($promoData['type'] ?? null) {
            Promo::ABSOLUTE => (float) ($promoData['value'] ?? 0),
            Promo::PERCENTAGE => round($price * (float) ($promoData['value'] ?? 0) / 100, 2),
            default => 0,
        };
    }

    public function isPromoLinkedToTld(Promo $promo, Tld $tld): bool
    {
        unset($tld);

        if ($this->getProducts($promo) === []) {
            return true;
        }

        $domainProduct = $this->getMainDomainProduct();
        if (!$domainProduct instanceof Product) {
            return false;
        }

        return $this->isPromoLinkedToProduct($promo, $domainProduct);
    }

    /**
     * @return Order[]
     */
    public function getOrdersForProduct(Product $product): array
    {
        return $this->di['em']->getRepository(Order::class)->findByProductId((int) $product->getId());
    }

    /**
     * Release the selected reservations and decrement their checkout usage counts.
     *
     * @param list<PromoRedemption> $redemptions
     */
    public function releasePromoRedemptions(array $redemptions, string $reason): void
    {
        if ($redemptions === []) {
            return;
        }

        $releasedAt = new \DateTimeImmutable();
        $checkoutReleaseCounts = [];
        foreach ($redemptions as $redemption) {
            if ($redemption->getStatus() !== PromoRedemption::STATUS_RESERVED) {
                continue;
            }

            $redemption
                ->setStatus(PromoRedemption::STATUS_RELEASED)
                ->setReleasedAt(clone $releasedAt)
                ->setReleaseReason($reason);

            $promo = $redemption->getPromo();
            if ($redemption->getPhase() === PromoRedemption::PHASE_CHECKOUT && $promo !== null) {
                $promoId = (int) $promo->getId();
                $checkoutReleaseCounts[$promoId] = ($checkoutReleaseCounts[$promoId] ?? 0) + 1;
            }
        }

        foreach ($checkoutReleaseCounts as $promoId => $releaseCount) {
            $this->getPromoRepository()->decrementUsage($promoId, $releaseCount, $releasedAt);
        }

        $this->di['em']->flush();
    }

    /**
     * Whether the promotion's free-setup benefit applies to this order at
     * checkout time, based on product and period applicability rather than
     * the promotion's global flag alone.
     */
    private function isFreeSetupApplicableToOrder(Promo $promo, ?Order $order): bool
    {
        if (!$promo->isFreeSetup()) {
            return false;
        }

        if ($order === null || $order->getProductId() === null) {
            return $promo->isFreeSetup();
        }

        $product = $this->findProductById($order->getProductId());

        return $this->isPromoApplicableToProduct($promo, $product, $order->getConfig() ?? []);
    }

    private function newPromoRedemption(
        Promo $promo,
        Client $client,
        ?Order $order,
        ?Invoice $invoice,
        string $phase,
        ?float $discountAmount,
        ?string $currency,
        ?string $createdAt,
        string $status,
    ): PromoRedemption {
        $timestamp = $createdAt ?? date('Y-m-d H:i:s');
        $dateTime = new \DateTimeImmutable($timestamp);
        $redemption = new PromoRedemption();
        $clientId = (int) $client->getId();
        $orderId = $order?->getId();
        $redemption
            ->setPromo($promo)
            ->setClientId($clientId)
            ->setClientOrderId($orderId ?? null)
            ->setInvoiceId($invoice !== null ? (int) $invoice->getId() : null)
            ->setPhase($phase)
            ->setStatus($status)
            ->setDiscountAmount($discountAmount)
            ->setCurrency($currency)
            ->setRequiredProductIds($this->getPromoRequiredProducts($promo))
            ->setFreeSetup($this->isFreeSetupApplicableToOrder($promo, $order));
        $redemption->setCreatedAt($dateTime);
        $redemption->setUpdatedAt(clone $dateTime);
        if ($status === PromoRedemption::STATUS_COMMITTED) {
            $redemption->setCommittedAt(clone $dateTime);
        }

        return $redemption;
    }

    private function getPromoApiSourceArray(Promo $model): array
    {
        return $model->toApiArray();
    }

    private function getPromoSourceArray(Promo $model): array
    {
        return $this->getPromoApiSourceArray($model);
    }

    private function getPromoRedemptionCountById(int $promoId): int
    {
        return $this->getPromoRedemptionRepository()->countByPromoId($promoId);
    }

    /**
     * Years a domain order renews for: the order's own period.
     *
     * The order's expiry moves by this period on renewal, so the renewal
     * invoice and the registrar must use it too, not the period saved in the
     * order config at checkout or on the domain service, which an admin
     * editing the order's period leaves unchanged. Null when the order has
     * no period or it is not a whole number of years.
     */
    public function getDomainRenewalYears(Order $order): ?int
    {
        $code = $order->getPeriod();
        if ($code === null || $code === '') {
            return null;
        }

        try {
            $period = $this->di['period']($code);
        } catch (\FOSSBilling\Core\Exception\BaseException) {
            return null;
        }

        return match ($period->getUnit()) {
            Period::UNIT_YEAR => $period->getQty(),
            Period::UNIT_MONTH => $period->getQty() % 12 === 0 ? intdiv($period->getQty(), 12) : null,
            default => null,
        };
    }

    /**
     * The order config used to price a domain renewal, set to the order's years.
     *
     * Shared with the invoice service so billing and promo discounts price the
     * same period the registrar is asked for.
     */
    public function getDomainRenewalConfig(Order $order): array
    {
        $config = $order->getConfig() ?? [];
        $years = $this->getDomainRenewalYears($order);
        if ($years !== null) {
            $config['period'] = $years . 'Y';
        }

        return $config;
    }

    private function getDomainRegistrationYears(array $config): int
    {
        if (isset($config['period']) && is_string($config['period']) && $config['period'] !== '') {
            $period = $this->di['period']($config['period']);

            return max(1, $period->getQty());
        }

        return max(1, (int) ($config['register_years'] ?? $config['quantity'] ?? 1));
    }

    private function getDomainTldModel(array $config): Tld
    {
        $tldService = $this->di['mod_service']('servicedomain', 'Tld');
        $tld = '';

        if (!isset($config['action'])) {
            throw new \FOSSBilling\Core\Exception\BaseException('Could not determine domain price. Domain action is missing', null, 498);
        }

        if ($config['action'] === 'register') {
            $tld = $config['register_tld'] ?? '';
        }

        if ($config['action'] === 'transfer') {
            $tld = $config['transfer_tld'] ?? '';
        }

        $tld = $tldService->findOneByTld($tld);
        if (!$tld instanceof Tld) {
            throw new \FOSSBilling\Core\Exception\BaseException('Unknown TLD. Could not determine registration price');
        }

        return $tld;
    }

    private function getDomainRegistrationTotal(Tld $tld, int $years): float
    {
        if ($years <= 0) {
            return 0.0;
        }

        if ($years <= 1) {
            return (float) $tld->getPriceRegistration();
        }

        return (float) $tld->getPriceRegistration() + (($years - 1) * (float) $tld->getPriceRenew());
    }

    /**
     * @return array{price: float, quantity: int, setup_price: float}
     */
    private function getDomainOrderLineConfig(array $config): array
    {
        if (($config['action'] ?? null) === 'owndomain') {
            return [
                'price' => 0.0,
                'quantity' => 1,
                'setup_price' => 0.0,
            ];
        }

        $tld = $this->getDomainTldModel($config);
        if (($config['action'] ?? null) === 'register') {
            return [
                'price' => $this->getDomainRegistrationTotal($tld, $this->getDomainRegistrationYears($config)),
                'quantity' => 1,
                'setup_price' => 0.0,
            ];
        }

        return [
            'price' => (float) $tld->getPriceTransfer(),
            'quantity' => 1,
            'setup_price' => 0.0,
        ];
    }

    /**
     * @return array{price: float, quantity: int}
     */
    private function getDomainRenewalLineConfig(array $config): array
    {
        $tld = $this->getDomainTldModel($config);

        return [
            'price' => (float) $tld->getPriceRenew(),
            'quantity' => $this->getDomainRegistrationYears($config),
        ];
    }

    public function getDomainProductPrice(array $config): float
    {
        if (($config['action'] ?? null) === 'owndomain') {
            return 0.0;
        }

        $tld = $this->getDomainTldModel($config);

        return match ($config['action'] ?? null) {
            'register' => (float) $tld->getPriceRegistration(),
            'transfer' => (float) $tld->getPriceTransfer(),
            default => 0.0,
        };
    }

    private function getDomainRelatedDiscount(array $items, array $config): float
    {
        foreach ($items as $addon) {
            $offerConfig = $this->getFreeDomainOfferConfig($addon);
            if ($offerConfig === null) {
                continue;
            }
            if (
                $this->isDomainActionNameSet($addon, 'register')
                && $this->isFreeDomainEnabled($addon, $offerConfig)
                && $this->registerDomainMatches($addon, $config)
            ) {
                if ($this->hasFreeDomainPeriod($addon, $offerConfig)) {
                    $discountYears = $this->getFreeDomainDiscountYears($addon, (string) ($config['period'] ?? ''), $offerConfig);
                    $tld = $this->getDomainTldModel($config);

                    return $this->getDomainRegistrationTotal($tld, $discountYears);
                }

                return 0.0;
            }

            if (
                $this->isDomainActionNameSet($addon, 'transfer')
                && $this->isFreeTransferEnabled($offerConfig)
                && $this->transferDomainMatches($addon, $config)
            ) {
                return $this->getDomainProductPrice($config);
            }
        }

        return 0.0;
    }

    /**
     * Free-domain offer for a cart item, read from the hosting product
     * entity. Cart-item config carries client input and is never trusted
     * for the offer itself.
     *
     * @return array<string, mixed>|null null when the item cannot offer a free domain
     */
    private function getFreeDomainOfferConfig(array $item): ?array
    {
        $productId = (int) ($item['product_id'] ?? 0);
        if ($productId <= 0) {
            return null;
        }

        $product = $this->getProductRepository()->find($productId);
        if (!$product instanceof Product || $product->getType() !== self::HOSTING) {
            return null;
        }

        return $product->getConfig() ?? [];
    }

    private function hasFreeDomainPeriod(array $addon, array $offerConfig): bool
    {
        $freeDomainPeriods = $offerConfig['free_domain_periods'] ?? [];
        $addonPeriod = $addon['config']['period'] ?? null;

        return $addonPeriod !== null && in_array($addonPeriod, $freeDomainPeriods, true);
    }

    private function getFreeDomainDiscountYears(array $addon, string $period, array $offerConfig): int
    {
        $referencePeriod = $this->di['period']($period);
        $referenceQty = $referencePeriod->getQty();

        $addonPeriod = $addon['config']['period'];
        $addonQty = $this->di['period']($addonPeriod)->getQty();

        $freeDomainPeriods = $offerConfig['free_domain_periods'] ?? [];
        if (\FOSSBilling\Core\Utils\Arr::safeCount($freeDomainPeriods) > 0) {
            if ($addonPeriod === $period && in_array($addonPeriod, $freeDomainPeriods, true)) {
                return $referenceQty;
            }

            if (str_contains((string) $addonPeriod, 'Y')) {
                if (min($referenceQty, $addonQty) === 1) {
                    return 1;
                }

                $freeDomainQtys = [];
                foreach ($freeDomainPeriods as $freePeriod) {
                    $quantity = $this->di['period']($freePeriod)->getQty();
                    if ($referenceQty - $quantity > 0) {
                        $freeDomainQtys[] = $quantity;
                    }
                }

                if ($freeDomainQtys !== []) {
                    return min($referenceQty, min($freeDomainQtys));
                }
            }
        }

        return 0;
    }

    /**
     * Whether a domain order renews free: it was ordered with a hosting
     * order (same order group) whose product offers it free with "Free
     * Domain Renewals" on, by the same rules as at checkout, and that
     * hosting is still active or suspended.
     */
    public function freeDomainRenewalUntil(int $orderId, bool $requirePaidTerm = true): ?int
    {
        return $this->resolveFreeDomainRenewal($orderId, $requirePaidTerm)['until'];
    }

    /** @return array{until: ?int, pending: bool} */
    public function freeDomainRenewalState(int $orderId): array
    {
        return $this->resolveFreeDomainRenewal($orderId, true, true);
    }

    /** @return array{until: ?int, pending: bool} */
    private function resolveFreeDomainRenewal(int $orderId, bool $requirePaidTerm, bool $observePending = false): array
    {
        $pending = false;
        $orderRepository = $this->di['em']->getRepository(Order::class);
        $order = $orderRepository->find($orderId);
        if (!$order instanceof Order) {
            return ['until' => null, 'pending' => $pending];
        }
        $config = $order->getConfig() ?? [];
        $action = $config['action'] ?? null;
        if (!in_array($action, ['register', 'transfer'], true)) {
            return ['until' => null, 'pending' => $pending];
        }
        $groupId = $order->getGroupId();
        if ($groupId === null || $groupId === '') {
            return ['until' => null, 'pending' => $pending];
        }
        $sld = (string) ($config[$action . '_sld'] ?? '');
        $tld = (string) ($config[$action . '_tld'] ?? '');
        if ($sld === '' || $tld === '') {
            return ['until' => null, 'pending' => $pending];
        }

        $expiresAt = $order->getExpiresAt();
        $period = $order->getPeriod();
        if (!$expiresAt instanceof \DateTimeInterface || !$period) {
            return ['until' => null, 'pending' => $pending];
        }
        // A free renewal consumes a term even when the order renewal policy
        // resets its visible expiration to today. Keep that entitlement
        // independent of the order's display date.
        $consumedUntil = (int) $this->di['em']->getConnection()->fetchOne(
            'SELECT value FROM client_order_meta WHERE client_order_id = :order_id AND name = :name',
            ['order_id' => $orderId, 'name' => 'free_domain_paid_through']
        );
        $from = max($expiresAt->getTimestamp(), $consumedUntil);
        $logic = $this->di['mod_config']('order')['order_renewal_logic'] ?? '';
        if ($logic === 'from_today' || $logic === 'from_greater') {
            $from = max($from, time());
        }
        $renewedUntil = $this->di['period']($period)->getExpirationTime($from);

        $hostingStatuses = [Order::STATUS_ACTIVE, Order::STATUS_SUSPENDED];
        $candidates = $orderRepository->findBy([
            'groupId' => $groupId,
            'clientId' => $order->getClientId(),
            'status' => $observePending ? [...$hostingStatuses, Order::STATUS_FAILED_RENEW] : $hostingStatuses,
        ]);
        $observed = [];
        $pendingPeriods = [];
        $connection = $this->di['em']->getConnection();
        if ($observePending && $candidates !== []) {
            $legacyReference = \Box\Mod\Invoice\Repository\InvoiceItemRepository::normalizedLegacyPaidOrderReference($connection, 'pending.rel_id');
            $orderReference = \Box\Mod\Invoice\Repository\InvoiceItemRepository::orderIdAsReference($connection, 'o.id');
            $outcomeName = $connection->getDatabasePlatform()->getConcatExpression(':outcome_prefix', 'pending.id');
            $rows = $connection->fetchAllAssociative(
                "SELECT o.id, o.expires_at, o.status, o.period, o.config, p.type AS product_type, p.config AS product_config,
                    pending.period AS pending_period
                FROM client_order o
                INNER JOIN product p ON p.id = o.product_id
                LEFT JOIN (
                    SELECT ii.id, ii.order_id, ii.rel_id, ii.period, i.client_id
                    FROM invoice_item ii INNER JOIN invoice i ON i.id = ii.invoice_id
                    WHERE i.status = :paid AND ii.type = :item_type AND ii.task = :renew
                    AND ii.status IN (:pending, :awaiting_charge)
                ) pending ON pending.client_id = o.client_id
                    AND (pending.order_id = o.id OR (pending.order_id IS NULL AND $legacyReference = $orderReference))
                    AND NOT EXISTS (
                        SELECT 1 FROM client_order_meta m
                        WHERE m.client_order_id = o.id AND m.name = $outcomeName AND m.value IN (:completed, :outcome_pending)
                    )
                WHERE o.id IN (:hosting_ids) AND o.client_id = :client AND o.group_id = :order_group",
                [
                    'paid' => Invoice::STATUS_PAID,
                    'item_type' => \Box\Mod\Invoice\Entity\InvoiceItem::TYPE_ORDER,
                    'renew' => \Box\Mod\Invoice\Entity\InvoiceItem::TASK_RENEW,
                    'pending' => \Box\Mod\Invoice\Entity\InvoiceItem::STATUS_PENDING_SETUP,
                    'awaiting_charge' => \Box\Mod\Invoice\Entity\InvoiceItem::STATUS_PENDING_PAYMENT,
                    'outcome_prefix' => \Box\Mod\Order\Service::META_PAID_RENEWAL_OUTCOME_PREFIX,
                    'completed' => \Box\Mod\Order\Service::RENEWAL_OUTCOME_COMPLETED,
                    'outcome_pending' => \Box\Mod\Order\Service::RENEWAL_OUTCOME_PENDING,
                    'hosting_ids' => array_map(static fn (Order $hosting): int => (int) $hosting->getId(), $candidates),
                    'client' => $order->getClientId(), 'order_group' => $groupId,
                ],
                ['hosting_ids' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                $observed[(int) $row['id']] = $row;
                if ($row['pending_period'] !== null) {
                    $pendingPeriods[(int) $row['id']][] = $row['pending_period'];
                }
            }
        }
        foreach ($candidates as $hosting) {
            $hostingId = (int) $hosting->getId();
            if ($hostingId === $orderId) {
                continue;
            }
            if ($observePending) {
                $current = $observed[$hostingId] ?? null;
                if ($current === null || $current['product_type'] !== self::HOSTING) {
                    continue;
                }
                $hostingExpiry = $current['expires_at'] === null ? null : new \DateTimeImmutable($current['expires_at']);
                $hostingStatus = $current['status'];
                $hostingPeriod = $current['period'];
                $hostingConfig = $connection->convertToPHPValue($current['config'], \Doctrine\DBAL\Types\Types::JSON);
                $settings = $connection->convertToPHPValue($current['product_config'], \Doctrine\DBAL\Types\Types::JSON) ?? [];
            } else {
                if ($requirePaidTerm && $this->di['em']->contains($hosting)) {
                    $this->di['em']->refresh($hosting);
                }
                $hostingExpiry = $hosting->getExpiresAt();
                $hostingStatus = $hosting->getStatus();
                $hostingPeriod = $hosting->getPeriod();
                $hostingConfig = $hosting->getConfig() ?? [];
                $product = $this->getProductRepository()->find((int) $hosting->getProductId());
                if (!$product instanceof Product || $product->getType() !== self::HOSTING) {
                    continue;
                }
                $settings = $product->getConfig() ?? [];
            }
            if (empty($settings['free_domain_renewals'])) {
                continue;
            }
            $domain = $hostingConfig['domain'] ?? null;
            if (!is_array($domain) || ($domain['action'] ?? null) !== $action) {
                continue;
            }
            if (($domain[$action . '_sld'] ?? null) !== $sld || ($domain[$action . '_tld'] ?? null) !== $tld) {
                continue;
            }
            $offered = $action === 'transfer'
                ? !empty($settings['free_transfer'])
                : !empty($settings['free_domain'])
                    && (($settings['free_tlds'] ?? []) === [] || in_array($tld, (array) $settings['free_tlds'], true))
                    && in_array($hostingPeriod, (array) ($settings['free_domain_periods'] ?? []), true);
            if (!$offered) {
                continue;
            }

            // Compare billing dates rather than the wall-clock seconds.
            $coversTerm = !$requirePaidTerm || (in_array($hostingStatus, $hostingStatuses, true)
                && $hostingExpiry instanceof \DateTimeInterface && $hostingExpiry->format('Y-m-d') >= date('Y-m-d', $renewedUntil));
            if ($coversTerm) {
                $until = $requirePaidTerm && $hostingExpiry !== null ? min($renewedUntil, $hostingExpiry->getTimestamp()) : $renewedUntil;

                return ['until' => $until, 'pending' => false];
            }
            if (!$pending && in_array($hostingStatus, [...$hostingStatuses, Order::STATUS_FAILED_RENEW], true)) {
                $pending = $this->pendingHostingCoversTerm($hostingExpiry, $hostingPeriod, $pendingPeriods[$hostingId] ?? [], $logic, $renewedUntil);
            }
        }

        return ['until' => null, 'pending' => $pending];
    }

    private function pendingHostingCoversTerm(?\DateTimeImmutable $expiresAt, ?string $hostingPeriod, array $paidPeriods, string $logic, int $renewedUntil): bool
    {
        if ($paidPeriods === [] || empty($hostingPeriod)) {
            return false;
        }

        $now = time();
        $expires = $expiresAt?->getTimestamp() ?? $now;
        $from = match ($logic) {
            'from_today' => $now,
            'from_greater' => max($expires, $now),
            default => $expires,
        };
        $requiredDate = date('Y-m-d', $renewedUntil);

        // The executor uses the order's current period. The paid line also
        // has to cover the term, in case the order changed since checkout.
        try {
            $projectedExpiry = $this->di['period']($hostingPeriod)->getExpirationTime($from);
        } catch (\FOSSBilling\Core\Exception\BaseException) {
            return false;
        }
        if (date('Y-m-d', $projectedExpiry) < $requiredDate) {
            return false;
        }
        foreach ($paidPeriods as $period) {
            try {
                if (date('Y-m-d', $this->di['period']($period)->getExpirationTime($from)) >= $requiredDate) {
                    return true;
                }
            } catch (\FOSSBilling\Core\Exception\BaseException) {
                // An invalid historical period does not prove coverage.
            }
        }

        return false;
    }

    public function isFreeDomainRenewalOffered(int $orderId): bool
    {
        return $this->freeDomainRenewalUntil($orderId, false) !== null;
    }

    public function hasFreeDomainRenewal(int $orderId): bool
    {
        return $this->freeDomainRenewalUntil($orderId) !== null;
    }

    /**
     * Whether the hosting order supplied the free-domain offer behind the
     * domain order's initial discount: same checkout group and matching
     * domain config. Offer settings are deliberately not re-checked,
     * because the discount was granted under the settings in effect at
     * checkout; later edits to the offer must not orphan it. Unlike the
     * renewal check this also does not require a paid hosting term,
     * because at checkout both orders are still pending on their invoice.
     */
    public function isFreeDomainDiscountSource(Order $domainOrder, Order $hostingOrder): bool
    {
        $domainConfig = $domainOrder->getConfig() ?? [];
        $action = $domainConfig['action'] ?? null;
        if (!in_array($action, ['register', 'transfer'], true)) {
            return false;
        }

        $groupId = $domainOrder->getGroupId();
        $hostingGroupId = $hostingOrder->getGroupId();
        if ($groupId === null || $groupId === '' || $hostingGroupId === null || $hostingGroupId === '') {
            return false;
        }

        if ($groupId !== $hostingGroupId) {
            // Pre-stamping carts gave bundled rows separate groups (see
            // Cart's resolveFamilyGroupId); they still share the cart id
            // prefix, unlike unrelated families from different carts.
            // Per-order creation seconds are not compared: checkout
            // persists each order separately, so a valid pair can cross
            // a second boundary.
            if ((int) $domainOrder->getClientId() !== (int) $hostingOrder->getClientId()) {
                return false;
            }

            if (!preg_match('/^(\d+)_\d+$/', $groupId, $domainMatch) || !preg_match('/^(\d+)_\d+$/', $hostingGroupId, $hostingMatch) || $domainMatch[1] !== $hostingMatch[1]) {
                return false;
            }
        }

        $sld = (string) ($domainConfig[$action . '_sld'] ?? '');
        $tld = (string) ($domainConfig[$action . '_tld'] ?? '');
        if ($sld === '' || $tld === '') {
            return false;
        }

        $domainProduct = $domainOrder->getProductId() !== null ? $this->getProductRepository()->find($domainOrder->getProductId()) : null;
        if (!$domainProduct instanceof Product || $domainProduct->getType() !== self::DOMAIN) {
            return false;
        }

        $hostingProduct = $hostingOrder->getProductId() !== null ? $this->getProductRepository()->find($hostingOrder->getProductId()) : null;
        if (!$hostingProduct instanceof Product || $hostingProduct->getType() !== self::HOSTING) {
            return false;
        }

        $hostingConfig = $hostingOrder->getConfig() ?? [];
        $domain = $hostingConfig['domain'] ?? null;

        return is_array($domain) && ($domain['action'] ?? null) === $action
            && (string) ($domain[$action . '_sld'] ?? '') === $sld
            && (string) ($domain[$action . '_tld'] ?? '') === $tld;
    }

    private function isDomainActionNameSet(array $item, string $actionName): bool
    {
        return isset($item['config']['domain']['action']) && $item['config']['domain']['action'] === $actionName;
    }

    private function isFreeDomainEnabled(array $item, array $offerConfig): bool
    {
        $freeDomain = $offerConfig['free_domain'] ?? false;
        if (!$freeDomain) {
            return false;
        }

        $tld = $item['config']['tld'] ?? null;
        $freeTlds = $offerConfig['free_tlds'] ?? [];
        if ($freeTlds === []) {
            return true;
        }

        return $tld !== null && in_array($tld, $freeTlds, true);
    }

    private function registerDomainMatches(array $item, array $config): bool
    {
        if (!isset($item['config']['domain']['register_sld'])) {
            return false;
        }

        return ($item['config']['domain']['register_sld'] ?? null) === ($config['register_sld'] ?? null)
            && ($item['config']['domain']['register_tld'] ?? null) === ($config['register_tld'] ?? null);
    }

    private function transferDomainMatches(array $item, array $config): bool
    {
        if (!isset($item['config']['domain']['transfer_sld'])) {
            return false;
        }

        return ($item['config']['domain']['transfer_sld'] ?? null) === ($config['transfer_sld'] ?? null)
            && ($item['config']['domain']['transfer_tld'] ?? null) === ($config['transfer_tld'] ?? null);
    }

    private function isFreeTransferEnabled(array $offerConfig): bool
    {
        return !empty($offerConfig['free_transfer']);
    }

    /**
     * @return array{
     *     operational_use_count: int,
     *     max_uses: int|null,
     *     remaining_operational_uses: int|null,
     *     recorded_applications: int,
     *     checkout_applications: int,
     *     renewal_applications: int,
     *     active_checkout_applications: int,
     *     reserved_applications: int,
     *     committed_applications: int,
     *     released_applications: int,
     *     distinct_clients: int,
     *     orders_using_promo: int
     * }
     */
    private function getPromoUsageStatsByValues(int $promoId, int $operationalUseCount, ?int $maxUses): array
    {
        $repoStats = $this->getPromoRedemptionRepository()->getUsageStatsByPromoId($promoId);

        return [
            'operational_use_count' => $operationalUseCount,
            'max_uses' => $maxUses,
            'remaining_operational_uses' => $maxUses !== null ? max($maxUses - $operationalUseCount, 0) : null,
            'recorded_applications' => $repoStats['recorded_applications'],
            'checkout_applications' => $repoStats['checkout_applications'],
            'renewal_applications' => $repoStats['renewal_applications'],
            'active_checkout_applications' => $repoStats['active_checkout_applications'],
            'reserved_applications' => $repoStats['reserved_applications'],
            'committed_applications' => $repoStats['committed_applications'],
            'released_applications' => $repoStats['released_applications'],
            'distinct_clients' => $repoStats['distinct_clients'],
            'orders_using_promo' => $repoStats['orders_using_promo'],
        ];
    }

    private function hasPromoRedemptionHistoryById(int $promoId, ?int $redemptionCount = null): bool
    {
        $redemptionCount ??= $this->getPromoRedemptionCountById($promoId);
        if ($redemptionCount > 0) {
            return true;
        }

        $orderCount = $this->getPromoRepository()->countLinkedOrdersByPromoId($promoId);

        return $orderCount > 0;
    }

    private function applyPromoDataToEntity(Promo $promo, array $data): void
    {
        $promo
            ->setCode($data['code'] ?? $promo->getCode())
            ->setDescription($data['description'] ?? $promo->getDescription())
            ->setType((string) ($data['type'] ?? $promo->getType()))
            ->setValue($data['value'] ?? $promo->getValue())
            ->setActive((bool) ($data['active'] ?? $promo->isActive()))
            ->setFreeSetup((bool) ($data['freesetup'] ?? $promo->isFreeSetup()))
            ->setOncePerClient((bool) ($data['once_per_client'] ?? $promo->isOncePerClient()))
            ->setRecurring((bool) ($data['recurring'] ?? $promo->isRecurring()))
            ->setUsed(isset($data['used']) ? (int) $data['used'] : $promo->getUsed())
            ->setMaxUses(isset($data['maxuses']) ? (int) $data['maxuses'] : $promo->getMaxUses())
            ->setAutoApply((bool) ($data['auto_apply'] ?? $promo->isAutoApply()))
            ->setPriority(isset($data['priority']) ? (int) $data['priority'] : $promo->getPriority())
            ->setStackable((bool) ($data['stackable'] ?? $promo->isStackable()))
            ->setProducts($this->normalizePromoSelection($data['products'] ?? ($promo->getProducts() ?? [])))
            ->setPeriods($this->normalizePromoSelection($data['periods'] ?? ($promo->getPeriods() ?? [])))
            ->setClientGroups($this->normalizePromoSelection($data['client_groups'] ?? ($promo->getClientGroups() ?? [])))
            ->setRequiresProducts($this->normalizePromoSelection($this->normalizeProductIds((array) ($data['requires_products'] ?? ($promo->getRequiresProducts() ?? [])))))
            ->setStartAt($this->normalizePromoDateTimeObject($data['start_at'] ?? $promo->getStartAt()))
            ->setEndAt($this->normalizePromoDateTimeObject($data['end_at'] ?? $promo->getEndAt()));
    }

    /**
     * @param array<mixed>|null $selection
     */
    private function normalizePromoSelection(mixed $selection): ?array
    {
        if (!is_array($selection)) {
            return null;
        }

        $selection = array_values(array_filter($selection));

        return $selection === [] ? null : $selection;
    }

    private function generateUniquePromoCode(?string $code): string
    {
        $baseCode = trim((string) $code) !== '' ? (string) $code : 'PROMO';

        $attempt = 1;
        do {
            $suffix = $attempt === 1 ? '-COPY' : sprintf('-COPY-%d', $attempt);
            $candidate = substr($baseCode, 0, 100 - strlen($suffix)) . $suffix;
            ++$attempt;
        } while ($this->getPromoRepository()->findOneBy(['code' => $candidate]) instanceof Promo);

        return $candidate;
    }

    private function normalizePromoDateTime(mixed $value): ?string
    {
        return !empty($value) ? date('Y-m-d H:i:s', strtotime((string) $value)) : null;
    }

    private function normalizePromoDateTimeObject(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        $normalized = $this->normalizePromoDateTime($value);

        return $normalized !== null ? new \DateTimeImmutable($normalized) : null;
    }
}
