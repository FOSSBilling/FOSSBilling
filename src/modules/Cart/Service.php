<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Cart;

use Box\Mod\Cart\Entity\Cart;
use Box\Mod\Cart\Entity\CartProduct;
use Box\Mod\Cart\Event\AfterProductAddedToCartEvent;
use Box\Mod\Cart\Event\AfterStaffOrderCreateEvent;
use Box\Mod\Cart\Event\BeforeClientCheckoutEvent;
use Box\Mod\Cart\Event\BeforeProductAddedToCartEvent;
use Box\Mod\Cart\Event\BeforeStaffCheckoutEvent;
use Box\Mod\Cart\Repository\CartProductRepository;
use Box\Mod\Cart\Repository\CartRepository;
use Box\Mod\Client\Entity\Client;
use Box\Mod\Currency\Entity\Currency;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Order\Entity\Order;
use Box\Mod\Order\Event\AfterClientOrderCreateEvent;
use Box\Mod\Product\Entity\Product;
use Box\Mod\Product\Entity\Promo;
use Box\Mod\Product\Service as ProductService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;

class Service implements InjectionAwareInterface
{
    /**
     * Internal cart-item config key recording which order family (one
     * add-to-cart action: the product plus its bundled domain and selected
     * addons) an item belongs to. Server-side bookkeeping only: stamped after
     * the client-input filter in addItem(), consumed and stripped at checkout
     * when per-family order group_ids are assigned.
     */
    public const string CART_FAMILY_KEY = '__cart_family';

    /**
     * Staff baskets live in the same cart tables as client carts but under a
     * synthetic session key scoped to the admin and the client, so a staff
     * basket can never collide with a browser session cart. Expired-basket
     * cleanup never touches them implicitly: they are discarded explicitly
     * or destroyed on checkout.
     */
    public const string STAFF_BASKET_PREFIX = 'staff:';

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function expireAbandonedCarts(): void
    {
        $this->di['logger']->info('Executed action to clear expired shopping carts from database');

        $conn = $this->di['em']->getConnection();
        // created_at < :cutoff is a portable stand-in for MySQL's DATEDIFF(CURDATE(), created_at) > 7 -
        // DATEDIFF compares calendar dates only (ignoring time-of-day), so "more than 7 days ago"
        // means created_at's date is strictly before 7 days before today.
        $cutoff = (new \DateTimeImmutable('today'))->modify('-7 days')->format('Y-m-d H:i:s');
        // Staff baskets carry a synthetic 'staff:' session key and are managed
        // explicitly (discard/checkout), never swept by the expiry cron.
        $expiredCarts = $conn->fetchAllKeyValue("SELECT id, created_at FROM cart WHERE created_at < :cutoff AND session_id NOT LIKE 'staff:%'", ['cutoff' => $cutoff]);
        if ($expiredCarts) {
            foreach (array_keys($expiredCarts) as $id) {
                $conn->executeStatement('DELETE FROM cart_product WHERE cart_id = :id', ['id' => $id]);
                $conn->executeStatement('DELETE FROM cart WHERE id = :id', ['id' => $id]);
            }
            $this->di['logger']->info('Removed {expired_count} expired shopping carts', ['expired_count' => count($expiredCarts)]);
        }
    }

    protected function resetEntityManager(): void
    {
        $connection = $this->di['em']->getConnection();
        unset($this->di['em']);
        $this->di['em'] = EntityManagerFactory::create($connection);
    }

    public function getCartRepository(): CartRepository
    {
        return $this->di['em']->getRepository(Cart::class);
    }

    public function getCartProductRepository(): CartProductRepository
    {
        return $this->di['em']->getRepository(CartProduct::class);
    }

    private function persistCart(Cart $cart): void
    {
        $this->di['em']->persist($cart);
        $this->di['em']->flush();
    }

    /**
     * @return list<CartProduct>
     */
    private function findCartProducts(Cart $cart): array
    {
        return $this->getCartProductRepository()->findByCartId((int) $cart->getId());
    }

    private function findCartProduct(Cart $cart, int $id): ?CartProduct
    {
        $product = $this->getCartProductRepository()->findOneByCartAndId((int) $cart->getId(), $id);

        return $product instanceof CartProduct ? $product : null;
    }

    public function getModulePermissions(): array
    {
        return [
            'hide_permissions' => true,
        ];
    }

    public function transferFromOtherSession(string $sessionID): bool
    {
        $cart = $this->getSessionCart($sessionID);
        $cart->setSessionId($this->di['session']->getId());
        $this->persistCart($cart);

        return true;
    }

    public function getSessionCart(?string $sessionID = null): Cart
    {
        $sessionID ??= $this->di['session']->getId();
        $cart = $this->getCartRepository()->findBySessionId($sessionID);

        if ($cart instanceof Cart) {
            return $cart;
        }

        $currencyService = $this->di['mod_service']('currency');
        /** @var \Box\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
        $currencyRepository = $currencyService->getCurrencyRepository();

        // Try to get client's currency if client is logged in
        $currency = null;
        $clientId = $this->di['session']->get('client_id');
        if ($clientId) {
            $currency = $currencyService->getCurrencyByClientId((int) $clientId);
        }

        // Fallback to default currency
        if (!$currency instanceof Currency) {
            $currency = $currencyRepository->findDefault();
            if (!$currency instanceof Currency) {
                throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found');
            }
        }

        return $this->createCart($sessionID, $currency);
    }

    public static function staffBasketKey(int $adminId, int $clientId): string
    {
        return self::STAFF_BASKET_PREFIX . $adminId . ':' . $clientId;
    }

    public function isStaffBasket(Cart $cart): bool
    {
        return str_starts_with((string) $cart->getSessionId(), self::STAFF_BASKET_PREFIX);
    }

    /**
     * Get (creating if needed) the staff basket for one admin acting for one
     * client. Currency follows the client, never the admin's session.
     */
    public function getStaffBasket(Client $client, int $adminId): Cart
    {
        $key = self::staffBasketKey($adminId, (int) $client->getId());
        $cart = $this->getCartRepository()->findBySessionId($key);

        if ($cart instanceof Cart) {
            return $cart;
        }

        $currencyService = $this->di['mod_service']('currency');

        $currency = $currencyService->getCurrencyByClientId((int) $client->getId());
        if (!$currency instanceof Currency) {
            /** @var \Box\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
            $currencyRepository = $currencyService->getCurrencyRepository();
            $currency = $currencyRepository->findDefault();
            if (!$currency instanceof Currency) {
                throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found');
            }
        }

        return $this->createCart($key, $currency);
    }

    private function createCart(string $sessionId, Currency $currency): Cart
    {
        $cart = new Cart();
        $cart->setSessionId($sessionId);
        $cart->setCurrencyId($currency->getId());

        try {
            $this->di['em']->persist($cart);
            $this->di['em']->flush();
        } catch (UniqueConstraintViolationException $exception) {
            $this->resetEntityManager();
            $cart = $this->getCartRepository()->findBySessionId($sessionId);
            if (!$cart instanceof Cart) {
                throw $exception;
            }
        }

        return $cart;
    }

    public function addItem(Cart $cart, Product $product, array $data, ?float $priceOverride = null): bool
    {
        if ($priceOverride !== null && $priceOverride < 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('Price override cannot be negative');
        }

        $cartId = (int) $cart->getId();
        $productId = $this->getProductId($product);
        $this->di['event_dispatcher']->dispatch(new BeforeProductAddedToCartEvent($cartId, $productId));

        $productService = $this->getProductService()->getProductModuleService($product);

        if ($this->isRecurrentPricing($product)) {
            $required = [
                'period' => 'Period parameter not passed',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data);

            if (!$this->isPeriodEnabledForProduct($product, $data['period'])) {
                throw new \FOSSBilling\Core\Exception\InformationException('Selected billing period is invalid');
            }
        }

        $addons = $data['addons'] ?? [];
        unset($data['id']);
        unset($data['addons']);
        // A forged override in request input must never reach pricing: the
        // only legitimate override is the server-side stamp below, passed
        // explicitly by staff callers (client add_item has no such param).
        unset($data[ProductService::PRICE_OVERRIDE_KEY]);

        $productConfig = $product->getConfig() ?? [];

        // Collect all domains that will be added: top-level (direct domain product) and
        // nested under $data['domain'] (domain bundled with a hosting product).
        $domainsBeingAdded = [];
        $topDomain = $this->extractDomainFromConfig($data, $productConfig);
        if ($topDomain !== null) {
            $domainsBeingAdded[] = $topDomain;
        }
        if (isset($data['domain']) && is_array($data['domain'])) {
            $nestedDomain = $this->extractDomainFromConfig($data['domain'], $data + $productConfig);
            if ($nestedDomain !== null) {
                $domainsBeingAdded[] = $nestedDomain;
            }
        }

        if (!empty($domainsBeingAdded)) {
            $existingItems = $this->findCartProducts($cart);
            foreach ($existingItems as $item) {
                $itemConfig = $item->getConfig();
                if (!is_array($itemConfig)) {
                    continue;
                }
                // Check both top-level and nested domain shapes in the existing item's config.
                $candidates = [$this->extractDomainFromConfig($itemConfig)];
                if (isset($itemConfig['domain']) && is_array($itemConfig['domain'])) {
                    $candidates[] = $this->extractDomainFromConfig($itemConfig['domain'], $itemConfig);
                }
                foreach ($candidates as $existing) {
                    if ($existing === null) {
                        continue;
                    }
                    foreach ($domainsBeingAdded as $incoming) {
                        if (strcasecmp($existing, $incoming) === 0) {
                            throw new \FOSSBilling\Core\Exception\InformationException('This domain is already in the cart.');
                        }
                    }
                }
            }
        }

        $list = [];
        $list[] = [
            'product' => $product,
            'config' => $data,
        ];

        // check for required domain product
        if (method_exists($productService, 'getDomainProductFromConfig')) {
            $dc = $productService->getDomainProductFromConfig($product, $data);
            if (isset($dc['config']) && ($dc['product'] ?? null) instanceof Product) {
                $list[] = $dc;
            }
        }

        if ($addons !== []) {
            $productService = $this->di['mod_service']('Product');
            foreach ($productService->getSelectedAddonsForCart($product, $addons) as $selectedAddon) {
                $list[] = $selectedAddon;
            }
        }

        $pendingQuantities = [];
        foreach ($list as $cartItem) {
            /** @var Product $cartProduct */
            $cartProduct = $cartItem['product'];
            $requestedQty = $this->getRequestedQuantity($cartItem['config']);
            $cartProductId = $this->getProductId($cartProduct);
            $pendingQuantities[$cartProductId] = ($pendingQuantities[$cartProductId] ?? 0) + $requestedQty;

            $reservedQty = $this->getReservedQuantityInCart($cart, $cartProductId);
            if (!$this->isStockAvailable($cartProduct, $reservedQty + $pendingQuantities[$cartProductId])) {
                throw new \FOSSBilling\Core\Exception\InformationException('This item is currently out of stock');
            }
        }

        $familyToken = bin2hex(random_bytes(16));

        $isMainRow = true;
        foreach ($list as $c) {
            $productFromList = $c['product'];
            $productFromListConfig = $this->getProductService()->prepareCartProductConfig($productFromList, $c['config']);
            // One add-to-cart action equals one order family. Stamped after
            // prepareCartProductConfig() so the client-input filter can
            // neither strip it nor be bypassed with a forged value.
            $productFromListConfig[self::CART_FAMILY_KEY] = $familyToken;
            if (!$isMainRow && $productFromList->isAddon()) {
                $productFromListConfig['parent_id'] = $product->getId();
            }
            // Staff price overrides apply to the main product row only;
            // bundled domains and addons stay on catalog pricing. Strip a
            // forged value from every row first: addon configs pass through
            // unfiltered for services without a client key allowlist.
            unset($productFromListConfig[ProductService::PRICE_OVERRIDE_KEY]);
            if ($isMainRow && $priceOverride !== null) {
                $productFromListConfig[ProductService::PRICE_OVERRIDE_KEY] = $priceOverride;
            }
            $isMainRow = false;
            $this->addProduct($cart, $productFromList, $productFromListConfig);
        }

        $this->di['logger']->info('Added "{product_title}" to shopping cart', ['product_title' => $this->getProductTitle($product)]);

        $this->di['event_dispatcher']->dispatch(new AfterProductAddedToCartEvent($cartId, $productId));

        return true;
    }

    public function isStockAvailable(Product|int $product, $qty)
    {
        return $this->getProductService()->isStockAvailable($product, $qty);
    }

    public function isRecurrentPricing(Product $model): bool
    {
        return $this->getProductService()->isRecurrentProductPricing($model);
    }

    public function isPeriodEnabledForProduct(Product $model, $period)
    {
        return $this->getProductService()->isProductPeriodEnabled($model, (string) $period);
    }

    protected function addProduct(Cart $cart, Product $product, array $data): bool
    {
        $item = new CartProduct();
        $item->setCart($cart);
        $item->setProductId($this->getProductId($product));
        $item->setConfig($data);
        $this->di['em']->persist($item);
        $this->di['em']->flush();

        return true;
    }

    /**
     * Resolve the order group_id for one cart item at checkout.
     *
     * Items stamped with the same family token share one group_id
     * ("<cart_id>_<n>"). Every non-addon order in the family is a master -
     * including a bundled-domain sibling, which is an independently managed
     * service - while only genuine addon products nest under one. Items
     * from carts built before family stamping carry no token: standalone
     * items each start their own family, while an addon row rejoins the most
     * recent family of its parent product when one exists. Anything unmatched
     * gets its own family rather than joining an unrelated one, so a paid
     * item can never be hidden as another family's addon.
     */
    private function resolveFamilyGroupId(
        Cart $cart,
        array $item,
        mixed $familyToken,
        array &$familyGroupIds,
        array &$lastGroupIdByProductId,
        int &$familyIndex,
    ): string {
        if (is_string($familyToken) && $familyToken !== '') {
            return $familyGroupIds[$familyToken] ??= $this->nextFamilyGroupId($cart, $familyIndex);
        }

        $parentProductId = isset($item['parent_id']) ? (int) $item['parent_id'] : null;
        if ($parentProductId !== null && isset($lastGroupIdByProductId[$parentProductId])) {
            return $lastGroupIdByProductId[$parentProductId];
        }

        return $this->nextFamilyGroupId($cart, $familyIndex);
    }

    private function nextFamilyGroupId(Cart $cart, int &$familyIndex): string
    {
        ++$familyIndex;

        return $cart->getId() . '_' . $familyIndex;
    }

    protected function getReservedQuantityInCart(Cart $cart, int $productId): int
    {
        $reservedQty = 0;
        foreach ($this->getCartProducts($cart) as $cartProduct) {
            if ((int) $cartProduct->getProductId() !== $productId) {
                continue;
            }

            $config = $this->getItemConfig($cartProduct);
            $reservedQty += $this->getRequestedQuantity($config);
        }

        return $reservedQty;
    }

    protected function getRequestedQuantity(array $config): int
    {
        return max(1, (int) ($config['quantity'] ?? 1));
    }

    /**
     * Extract a normalized "sld+tld" domain string from a config array.
     * Handles register_*, transfer_*, and free subdomain key pairs.
     * Returns null when the config does not describe a domain.
     *
     * The active action selects which key pair identifies the domain:
     * a transfer config may also carry inactive register keys, and those
     * must not hide a duplicate transfer of the same domain.
     */
    private function extractDomainFromConfig(array $config, array $parentConfig = []): ?string
    {
        $domainConfig = is_array($config['domain'] ?? null) ? $config['domain'] : [];
        $parentDomainConfig = is_array($parentConfig['domain'] ?? null) ? $parentConfig['domain'] : [];
        $action = $config['action']
            ?? $domainConfig['action']
            ?? $parentDomainConfig['action']
            ?? $parentConfig['action']
            ?? null;
        if ($action === 'transfer') {
            $sld = $config['transfer_sld'] ?? $config['register_sld'] ?? null;
            $tld = $config['transfer_tld'] ?? $config['register_tld'] ?? null;
        } else {
            $sld = $config['register_sld'] ?? $config['transfer_sld'] ?? null;
            $tld = $config['register_tld'] ?? $config['transfer_tld'] ?? null;
        }
        if ($sld !== null && $tld !== null) {
            return strtolower($sld . $tld);
        }

        if (($config['action'] ?? null) === 'subdomain' && isset($config['subdomain_sld'])) {
            $baseDomain = $config['subdomain_base_domain'] ?? $parentConfig['subdomain_base_domain'] ?? null;
            if ($baseDomain !== null) {
                return strtolower($config['subdomain_sld'] . '.' . trim((string) $baseDomain, '.'));
            }
        }

        return null;
    }

    public function removeProduct(Cart $cart, $id, $removeAddons = true): bool
    {
        $cartProduct = $this->findCartProduct($cart, (int) $id);
        if (!$cartProduct instanceof CartProduct) {
            throw new \FOSSBilling\Core\Exception\BaseException('Product not found');
        }

        if ($removeAddons) {
            $config_main = $cartProduct->getConfig();
            $family = $config_main[self::CART_FAMILY_KEY] ?? null;
            $domain_name = $config_main['domain_name'] ?? '';
            $allCartProducts = $this->findCartProducts($cart);
            foreach ($allCartProducts as $cProduct) {
                $config = $cProduct->getConfig();
                if (isset($config['parent_id']) && $config['parent_id'] == $cartProduct->getProductId()) {
                    $addonFamily = $config[self::CART_FAMILY_KEY] ?? null;
                    $domain_name_addon = $config['domain_name'] ?? '';
                    if ($family !== $addonFamily || ($family === null && $domain_name && $domain_name != $domain_name_addon)) {
                        continue;
                    }
                    $this->di['em']->remove($cProduct);
                    $this->di['logger']->info('Removed product addon from shopping cart');
                }
            }
        }

        $this->di['em']->remove($cartProduct);
        $this->di['em']->flush();

        $this->di['logger']->info('Removed product from shopping cart');

        return true;
    }

    public function changeCartCurrency(Cart $cart, Currency $currency): bool
    {
        $cart->setCurrencyId($currency->getId());
        $this->persistCart($cart);

        $this->di['logger']->info('Changed shopping cart #{cart_id} currency to {currency_code}', ['cart_id' => $cart->getId(), 'currency_code' => $currency->getCode()]);

        return true;
    }

    public function resetCart(Cart $cart): bool
    {
        $cartProducts = $this->findCartProducts($cart);
        foreach ($cartProducts as $cartProduct) {
            $this->di['em']->remove($cartProduct);
        }
        $cart->setPromoId(null);
        $cart->setUpdatedAt(new \DateTimeImmutable());
        $this->persistCart($cart);

        return true;
    }

    public function removePromo(Cart $cart): bool
    {
        $cart->setPromoId(null);
        $cart->setUpdatedAt(new \DateTimeImmutable());
        $this->persistCart($cart);

        $this->di['logger']->info('Removed promo code from shopping cart #{cart_id}', ['cart_id' => $cart->getId()]);

        return true;
    }

    public function applyPromo(Cart $cart, Promo $promo): bool
    {
        $promoId = $promo->getId();
        $promoCode = $promo->getCode();

        if ($cart->getPromoId() == $promoId) {
            return true;
        }

        if ($this->isEmptyCart($cart)) {
            throw new \FOSSBilling\Core\Exception\InformationException('Add products to your cart before applying promo code');
        }

        $this->assertPromoCartConditionMet($cart, $promo);

        $cart->setPromoId($promoId);
        $this->persistCart($cart);

        $this->di['logger']->info('Applied promo code {promo_code} to shopping cart', ['promo_code' => $promoCode]);

        return true;
    }

    /**
     * Throw when the promo's bundle condition is not met by the cart,
     * naming the missing products.
     */
    private function assertPromoCartConditionMet(Cart $cart, Promo $promo, ?array $cartProducts = null): void
    {
        $productService = $this->getProductService();
        $missing = $productService->findMissingRequiredProductIds($promo, $this->getCartProductIds($cart, $cartProducts));
        if ($missing === []) {
            return;
        }

        $titles = [];
        foreach ($productService->getProductSnapshotMap($missing) as $id => $snapshot) {
            $titles[] = $snapshot['title'] ?? '#' . $id;
        }
        if ($titles === []) {
            $titles = array_map(static fn (int $id): string => '#' . $id, $missing);
        }

        throw new \FOSSBilling\Core\Exception\InformationException('This promo code requires the following products in the cart: :products', [':products' => implode(', ', $titles)]);
    }

    /**
     * Raw product ids on the cart rows, without resolving products.
     *
     * @return list<int>
     */
    private function getCartProductIds(Cart $cart, ?array $cartProducts = null): array
    {
        $ids = [];
        foreach ($cartProducts ?? $this->getCartProducts($cart) as $cartProduct) {
            $ids[] = (int) $cartProduct->getProductId();
        }

        return $ids;
    }

    protected function isEmptyCart(Cart $cart): bool
    {
        $cartProducts = $this->findCartProducts($cart);

        return \FOSSBilling\Core\Utils\Arr::safeCount($cartProducts) == 0;
    }

    public function rm(Cart $cart): bool
    {
        $cart = $this->getCartRepository()->find((int) $cart->getId());
        if (!$cart instanceof Cart) {
            return true;
        }
        $cartProducts = $this->findCartProducts($cart);

        foreach ($cartProducts as $cartProduct) {
            $this->di['em']->remove($cartProduct);
        }

        $this->di['em']->remove($cart);
        $this->di['em']->flush();

        return true;
    }

    /**
     * @param ?Client $client explicit client for automatic-promo resolution
     *                        (staff baskets have no logged-in client)
     */
    public function toApiArray(Cart $model, $deep = false, $identity = null, ?Client $client = null): array
    {
        $products = $this->getCartProducts($model);

        $currencyService = $this->di['mod_service']('currency');
        /** @var \Box\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
        $currencyRepository = $currencyService->getCurrencyRepository();
        $currency = $currencyRepository->find($model->getCurrencyId());
        if (!$currency instanceof Currency) {
            $currency = $currencyRepository->findDefault();
        }

        if (!$currency instanceof Currency) {
            throw new \FOSSBilling\Core\Exception\BaseException('Currency not found and no default currency is configured');
        }

        // Manual promo codes always win; automatic promos only resolve when no
        // code was entered, so clients are never surprised by stacked savings.
        $effective = $this->getEffectiveCartPromos($model, $client, $products);
        $promos = $effective['promos'];

        $items = [];
        $total = 0;
        $cart_discount = 0;
        $items_discount = 0;
        foreach ($products as $product) {
            $p = $this->cartProductToApiArray($product, $model, $products, $promos);
            $total += $p['total'] + $p['setup_price'];
            $items_discount += $p['discount'];
            $items[] = $p;
        }

        $promoId = $model->getPromoId();
        if ($promoId) {
            $promo = $this->getProductService()->findPromoById($promoId);
            $promocode = $promo->getCode();
        } else {
            $promocode = null;
        }

        $autoPromos = [];
        if ($effective['source'] === 'auto') {
            $promoTotals = [];
            foreach ($products as $product) {
                foreach ($this->getItemPromoDiscountShares($product, $promos, $model, $products) as $promoId => $share) {
                    $promoTotals[$promoId] = ($promoTotals[$promoId] ?? 0.0) + $share;
                }
            }

            foreach ($promos as $promo) {
                $autoPromos[] = [
                    'code' => $promo->getCode(),
                    'title' => $this->getProductService()->getPromoDiscountTitle($promo, $currency->getCode()),
                    'discount' => $promoTotals[(int) $promo->getId()] ?? 0.0,
                ];
            }
        }

        return [
            'promocode' => $promocode,
            'promo_source' => $effective['source'],
            'auto_promos' => $autoPromos,
            'discount' => $items_discount,
            'subtotal' => $total,
            'total' => $total - $items_discount,
            'items' => $items,
            'currency' => $currency->toApiArray(),
            'subscribable' => $this->getSubscriptionPeriodFromItems($items, $promos) !== null,
        ];
    }

    /**
     * Promos in effect for a cart: the manual code when one is set, otherwise
     * the eligible automatic promos for the (logged-in) client. A manual code
     * whose bundle condition the current lines no longer satisfy contributes
     * no discount; checkout rejects it outright (fail-fast), so the cart can
     * never drift into a discounted order.
     *
     * @return array{source: 'manual'|'auto'|null, promos: list<Promo>}
     */
    public function getEffectiveCartPromos(Cart $cart, ?Client $client = null, ?array $cartProducts = null): array
    {
        $promoId = $cart->getPromoId();
        if ($promoId) {
            $promo = $this->getProductService()->findPromoById((int) $promoId);
            $conditionMet = $this->getProductService()->findMissingRequiredProductIds($promo, $this->getCartProductIds($cart, $cartProducts)) === [];

            return [
                'source' => 'manual',
                'promos' => $conditionMet ? [$promo] : [],
            ];
        }

        $client ??= $this->getLoggedInClientOrNull();
        if (!$client instanceof Client) {
            return ['source' => null, 'promos' => []];
        }

        $lines = $this->getCartPromoLines($cart, $cartProducts);
        if ($lines === []) {
            return ['source' => null, 'promos' => []];
        }

        try {
            $promos = $this->getProductService()->resolveAutoPromosForLines($client, $lines, $this->isStaffBasket($cart));
        } catch (\Throwable $e) {
            $this->di['logger']->warning('Automatic promo resolution failed: {exception}', ['exception' => $e]);

            return ['source' => null, 'promos' => []];
        }

        return [
            'source' => $promos === [] ? null : 'auto',
            'promos' => $promos,
        ];
    }

    /**
     * @return list<array{product: Product, config: array}>
     */
    private function getCartPromoLines(Cart $cart, ?array $cartProducts = null): array
    {
        $lines = [];
        foreach ($cartProducts ?? $this->getCartProducts($cart) as $cartProduct) {
            try {
                $product = $this->getProductService()->findProductById((int) $cartProduct->getProductId());
            } catch (\Throwable) {
                continue;
            }

            $lines[] = ['product' => $product, 'config' => $this->getItemConfig($cartProduct)];
        }

        return $lines;
    }

    private function getLoggedInClientOrNull(): ?Client
    {
        try {
            $client = $this->di['loggedin_client'];
        } catch (\Exception) {
            return null;
        }

        return $client instanceof Client ? $client : null;
    }

    /**
     * @param list<Promo> $promos promos in effect for the cart
     */
    private function getSubscriptionPeriodFromItems(array $items, array $promos = []): ?string
    {
        $subscriptionPeriod = null;
        // Renewals only repeat discounts from recurring promos, so a cart
        // with any other discount cannot be billed as a fixed subscription.
        $discountRecurs = $promos !== [];
        foreach ($promos as $promo) {
            $discountRecurs = $discountRecurs && $promo->isRecurring();
        }
        foreach ($items as $item) {
            $netSetupPrice = (float) ($item['setup_price'] ?? 0) - (float) ($item['discount_setup'] ?? 0);
            if ($netSetupPrice > 0) {
                return null;
            }

            if ((float) ($item['total'] ?? 0) <= 0) {
                continue;
            }

            if ((float) ($item['discount_price'] ?? 0) > 0 && !$discountRecurs) {
                return null;
            }

            // Domain renewal pricing comes from the registrar and can differ
            // from the first payment, so a discounted domain can never be
            // billed as a fixed subscription. The renewal invoice itself,
            // priced without the first-payment discount, can be subscribed.
            if ((float) ($item['discount_price'] ?? 0) > 0 && ($item['type'] ?? null) === ProductService::DOMAIN) {
                return null;
            }

            $period = $item['period'] ?? null;
            if (empty($period)) {
                return null;
            }

            if ($subscriptionPeriod === null) {
                $subscriptionPeriod = $period;

                continue;
            }

            if ($subscriptionPeriod !== $period) {
                return null;
            }
        }

        return $subscriptionPeriod;
    }

    public function isClientAbleToUsePromo(Client $client, Promo $promo)
    {
        return $this->getProductService()->canClientUsePromo($client, $promo);
    }

    public function promoCanBeApplied(Promo $promo): bool
    {
        return $this->getProductService()->promoCanBeApplied($promo);
    }

    public function isPromoAvailableForClientGroup(Promo $promo, ?Client $client = null)
    {
        return $this->getProductService()->isPromoAvailableForClientGroup($promo, $client);
    }

    protected function clientHadUsedPromo(Client $client, Promo $promo): bool
    {
        return $this->getProductService()->clientHasActivePromoApplication($client, $promo);
    }

    /**
     * Automatic promos eligible right now, minus any that fail the fail-fast
     * checkout guards (changed limits, group moves, prior use).
     *
     * @return list<Promo>
     */
    private function filterUsableAutoPromos(Cart $cart, Client $client, ?array $cartProducts = null): array
    {
        $effective = $this->getEffectiveCartPromos($cart, $client, $cartProducts);
        if ($effective['source'] !== 'auto') {
            return [];
        }

        $usable = [];
        foreach ($effective['promos'] as $promo) {
            if (!$this->isClientAbleToUsePromo($client, $promo)) {
                continue;
            }

            if (!$this->getProductService()->isPromoAvailableForClientGroup($promo, $client)) {
                continue;
            }

            $usable[] = $promo;
        }

        return $usable;
    }

    /**
     * In-transaction re-check of the once-per-client limit. The fail-fast check in
     * checkoutCart() runs before the transaction opens, so concurrent checkouts can all pass
     * it; the client-row mutex serializes them here instead. Throws the same exception as a
     * normal reuse.
     */
    private function assertClientAbleToUsePromoForUpdate(Client $client, Promo $promo): void
    {
        if ($this->getProductService()->clientHasActivePromoApplicationForUpdate($client, $promo)) {
            throw new \FOSSBilling\Core\Exception\InformationException('You have already used this promo code. Please remove the promo code and checkout again.', null, 9874);
        }
    }

    /**
     * @param list<Promo> $promos
     */
    private function assertClientAbleToUsePromosForUpdate(Client $client, array $promos): void
    {
        foreach ($promos as $promo) {
            $this->assertClientAbleToUsePromoForUpdate($client, $promo);
        }
    }

    public function getCartProducts(Cart $model): array
    {
        return $this->findCartProducts($model);
    }

    public function checkoutCart(Cart $cart, Client $client, $gateway_id = null): array
    {
        $promoId = $cart->getPromoId();
        if ($promoId) {
            $promo = $this->getProductService()->findPromoById($promoId);
            if (!$this->isClientAbleToUsePromo($client, $promo)) {
                throw new \FOSSBilling\Core\Exception\InformationException('You have already used this promo code. Please remove the promo code and checkout again.', null, 9874);
            }

            if (!$this->isPromoAvailableForClientGroup($promo)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Promo code cannot be applied to your account');
            }

            $this->assertPromoCartConditionMet($cart, $promo);
        }

        $this->di['event_dispatcher']->dispatch(new BeforeClientCheckoutEvent(
            (int) $cart->getId(),
            (int) $client->getId(),
            $this->di['request']->getClientIp(),
        ));

        [$order, $invoice, $orders] = $this->createFromCart($client, $gateway_id);

        $this->rm($cart);

        $this->di['logger']->info('Checked out shopping cart');

        $this->di['event_dispatcher']->dispatch(new AfterClientOrderCreateEvent(
            (int) $order->getId(),
            (int) $client->getId(),
            $this->di['request']->getClientIp(),
        ));

        $result = [
            'gateway_id' => $gateway_id,
            'invoice_hash' => null,
            'order_id' => $order->getId(),
            'orders' => $orders,
        ];

        // invoice may not be created if total is 0
        $isInvoiceUnpaid = $invoice instanceof Invoice
            && $invoice->getStatus() === Invoice::STATUS_UNPAID;

        if ($isInvoiceUnpaid) {
            $result['invoice_hash'] = $invoice->getHash();
        }

        // A free order that renews sends a client without a saved payment
        // method to PayPal to set up automatic payments ("Free orders").
        if (!$invoice instanceof Invoice) {
            $savedCards = $this->di['mod_service']('Invoice', 'SavedCards');
            $autopay = $savedCards->autopay();
            if ($autopay !== null && $autopay->option('free_orders') && $autopay->option('save_only')
                && $order->getPeriod() && $savedCards->method((int) $client->getId()) === null) {
                $result['redirect'] = $this->di['url']->link('payment-methods/paypal-autopay', ['next' => 'order/service/manage/' . $order->getId()]);
            }
        }

        return $result;
    }

    public function createFromCart(Client $client, $gateway_id = null): array
    {
        return $this->createOrdersFromCart($this->getSessionCart(), $client, ['gateway_id' => $gateway_id]);
    }

    /**
     * Check out a staff basket: same order/invoice shape as a client checkout
     * (family group_ids, one invoice, promo redemptions), with staff deltas -
     * disabled products allowed, optional activation opt-out, optional
     * mark-as-paid. The basket row is destroyed only on success.
     *
     * Options: gateway_id, activate (default true), mark_invoice_paid,
     * transactionId (Custom gateway note, mirroring admin order creation).
     */
    public function checkoutStaffBasket(Cart $basket, Client $client, int $adminId, array $options = []): array
    {
        if (!$this->isStaffBasket($basket)) {
            throw new \FOSSBilling\Core\Exception\BaseException('Not a staff basket');
        }

        if ($basket->getSessionId() !== self::staffBasketKey($adminId, (int) $client->getId())) {
            throw new \FOSSBilling\Core\Exception\BaseException('Staff basket does not belong to this admin and client');
        }

        $promoId = $basket->getPromoId();
        if ($promoId) {
            $promo = $this->getProductService()->findPromoById($promoId);
            if (!$this->isClientAbleToUsePromo($client, $promo)) {
                throw new \FOSSBilling\Core\Exception\InformationException('This client has already used this promo code. Please remove the promo code and checkout again.', null, 9874);
            }

            if (!$this->isPromoAvailableForClientGroup($promo, $client)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Promo code cannot be applied to this client account');
            }

            $this->assertPromoCartConditionMet($basket, $promo);
        }

        $this->di['event_dispatcher']->dispatch(new BeforeStaffCheckoutEvent(
            $adminId,
            (int) $client->getId(),
            (int) $basket->getId(),
        ));

        [$order, $invoice, $orders] = $this->createOrdersFromCart($basket, $client, [
            'gateway_id' => $options['gateway_id'] ?? null,
            'allow_disabled' => true,
            'activate' => $options['activate'] ?? true,
        ]);

        $this->rm($basket);

        $this->di['logger']->info('Checked out staff basket for client #{client_id}', ['client_id' => $client->getId()]);

        $this->di['event_dispatcher']->dispatch(new AfterStaffOrderCreateEvent(
            $adminId,
            (int) $client->getId(),
            (int) $order->getId(),
        ));

        $result = [
            'gateway_id' => $options['gateway_id'] ?? null,
            'invoice_id' => $invoice instanceof Invoice ? $invoice->getId() : null,
            'invoice_hash' => null,
            'order_id' => $order->getId(),
            'orders' => $orders,
        ];

        $isInvoiceUnpaid = $invoice instanceof Invoice
            && $invoice->getStatus() === Invoice::STATUS_UNPAID;

        if ($isInvoiceUnpaid) {
            $result['invoice_hash'] = $invoice->getHash();

            if (!empty($options['mark_invoice_paid'])) {
                $this->di['mod_service']('Invoice')->markAsPaidByAdmin($invoice, [
                    'gateway_id' => $options['gateway_id'] ?? null,
                    'transactionId' => $options['transactionId'] ?? null,
                ]);
            }
        }

        return $result;
    }

    /**
     * Shared order-creation core behind client and staff checkouts: one order
     * row per basket item (family group_ids assigned server-side), a single
     * invoice for the whole basket, promo redemptions, then activation.
     *
     * Options: gateway_id, allow_disabled (staff may order disabled products,
     * mirroring the admin single-order flow), activate (staff may leave
     * orders pending setup instead of the cart's automatic activation).
     */
    public function createOrdersFromCart(Cart $cart, Client $client, array $options = []): array
    {
        $gateway_id = $options['gateway_id'] ?? null;
        $allowDisabledProducts = $options['allow_disabled'] ?? false;
        $activate = $options['activate'] ?? true;

        $ca = $this->toApiArray($cart, false, null, $client);
        if (\FOSSBilling\Core\Utils\Arr::safeCount($ca['items']) == 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot checkout an empty cart');
        }

        $currencyService = $this->di['mod_service']('currency');
        /** @var \Box\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
        $currencyRepository = $currencyService->getCurrencyRepository();
        $currency = $currencyRepository->find($cart->getCurrencyId());
        if (!$currency instanceof Currency) {
            $currency = $currencyRepository->findDefault();
            if (!$currency instanceof Currency) {
                throw new \FOSSBilling\Core\Exception\BaseException('Default currency not found.');
            }
        }
        $currencyCode = $currency->getCode();

        $clientService = $this->di['mod_service']('client');
        $taxed = $clientService->isClientTaxable($client);
        $promoId = $cart->getPromoId();
        $promoProductService = $promoId ? $this->getProductService() : null;
        $promo = $promoId ? $promoProductService->findPromoById($promoId) : null;

        $reservedPromoUsage = [];
        $discountsByOrderAndPromo = [];
        $stockReservedOrders = [];
        $useCredits = false;

        if (!$client->getCurrency()) {
            $client->setCurrency($currencyCode);
            $this->di['em']->persist($client);
        }

        try {
            $result = $this->di['em']->wrapInTransaction(function () use ($ca, $cart, $client, $currency, $currencyCode, $gateway_id, $taxed, $promo, $promoProductService, $activate, $allowDisabledProducts, &$reservedPromoUsage, &$discountsByOrderAndPromo, &$stockReservedOrders, &$useCredits) {
                $effectivePromos = [];
                if ($promo instanceof Promo) {
                    $this->assertClientAbleToUsePromoForUpdate($client, $promo);
                    $effectivePromos = [$promo];
                }

                $cartProducts = $this->getCartProducts($cart);

                if ($effectivePromos !== []) {
                    // The cart may have changed since the code was applied;
                    // re-check the bundle condition inside the transaction.
                    $this->assertPromoCartConditionMet($cart, $effectivePromos[0], $cartProducts);
                }

                if ($effectivePromos === []) {
                    // A manual code suppresses automatic promos; resolve here
                    // so totals, reservations, and redemptions share one set.
                    $effectivePromos = $this->filterUsableAutoPromos($cart, $client, $cartProducts);
                    if ($effectivePromos !== []) {
                        $promoProductService ??= $this->getProductService();
                        $this->assertClientAbleToUsePromosForUpdate($client, $effectivePromos);
                    }
                }

                if ($client->getCurrency() != $currencyCode) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Selected currency :selected does not match your profile currency :code. Please change cart currency to continue.', [':selected' => $currencyCode, ':code' => $client->getCurrency()]);
                }

                $orders = [];
                $invoice_items = [];
                $invoiceModel = null;
                $master_order = null;
                $requestedProductQuantities = [];
                $familyGroupIds = [];
                $lastGroupIdByProductId = [];
                $familyIndex = 0;

                foreach ($cartProducts as $p) {
                    $item = $this->cartProductToApiArray($p, $cart, $cartProducts, $effectivePromos);
                    // Family bookkeeping is cart-transient: consume it for
                    // grouping, then keep it out of the stored order config.
                    $familyToken = $item[self::CART_FAMILY_KEY] ?? null;
                    unset($item[self::CART_FAMILY_KEY]);
                    // Internal bookkeeping only: the resolved price already
                    // carries the override, and renewals re-price from the
                    // order like any other admin-set price.
                    unset($item[ProductService::PRICE_OVERRIDE_KEY]);

                    $product = $this->getProductService()->findProductById((int) $item['product_id']);
                    if (!$allowDisabledProducts && $product->getStatus() !== 'enabled') {
                        throw new \FOSSBilling\Core\Exception\InformationException('Unable to complete order. One or more of the selected products are invalid.');
                    }

                    $requestedQty = $this->getRequestedQuantity($item);
                    $productId = (int) $product->getId();
                    $requestedProductQuantities[$productId] = ($requestedProductQuantities[$productId] ?? 0) + $requestedQty;
                    if (!$this->isStockAvailable($product, $requestedProductQuantities[$productId])) {
                        throw new \FOSSBilling\Core\Exception\InformationException('Unable to complete order. One or more selected products are out of stock.');
                    }

                    /*
                     * Convert the domain name to lowercase letters.
                     * Using a capital letter in a domain name still points to the same name, so this isn't going to break anything
                     * It will, however, avoid instances like this when a domain name is entered with a capital letter:
                     * https://github.com/boxbilling/boxbilling/discussions/1022#discussioncomment-1311819
                     */
                    if ($item['type'] === 'domain' || $item['type'] === 'hosting') {
                        $item['register_sld'] = (isset($item['register_sld'])) ? strtolower((string) $item['register_sld']) : null;
                        $item['transfer_sld'] = (isset($item['transfer_sld'])) ? strtolower((string) $item['transfer_sld']) : null;
                        $item['sld'] = (isset($item['sld'])) ? strtolower((string) $item['sld']) : null;
                        $item['domain']['owndomain_sld'] = (isset($item['domain']['owndomain_sld'])) ? strtolower((string) $item['domain']['owndomain_sld']) : null;
                        $item['domain']['register_sld'] = (isset($item['domain']['register_sld'])) ? strtolower((string) $item['domain']['register_sld']) : null;
                        $item['domain']['transfer_sld'] = (isset($item['domain']['transfer_sld'])) ? strtolower((string) $item['domain']['transfer_sld']) : null;

                        // Domain TLD must begin with a period - add if not present for owndomain.
                        $item['domain']['owndomain_tld'] = (isset($item['domain']['owndomain_tld'])) ? (str_contains((string) $item['domain']['owndomain_tld'], '.') ? $item['domain']['owndomain_tld'] : '.' . $item['domain']['owndomain_tld']) : null;
                    }

                    $order = new Order();
                    $order->setClientId((int) $client->getId());
                    // Primary promo for reporting/renewal lookups; every promo
                    // gets its own redemption row below.
                    $order->setPromoId($effectivePromos === [] ? null : (int) $effectivePromos[0]->getId());
                    $order->setProductId($item['product_id']);
                    $order->setFormId($item['form_id']);

                    // group_master marks "is not an addon", not "was first in
                    // the cart: one family shares one group_id, every
                    // non-addon order in it is a master, only genuine addons
                    // nest under one.
                    $groupId = $this->resolveFamilyGroupId($cart, $item, $familyToken, $familyGroupIds, $lastGroupIdByProductId, $familyIndex);
                    $order->setGroupId($groupId);
                    $order->setGroupMaster(!$product->isAddon());
                    $lastGroupIdByProductId[(int) $product->getId()] = $groupId;
                    $order->setInvoiceOption('issue-invoice');
                    $order->setTitle($item['title']);
                    $order->setCurrency($currencyCode);
                    $order->setServiceType($item['type']);
                    $order->setUnit($item['unit'] ?? null);
                    $order->setPeriod($item['period'] ?? null);
                    $order->setQuantity($item['quantity'] ?? null);
                    $order->setPrice($item['price'] * $currency->getConversionRate());
                    $order->setDiscount($item['discount_price'] * $currency->getConversionRate());
                    $order->setStatus(Order::STATUS_PENDING_SETUP);
                    $order->setNotes($item['notes'] ?? null);
                    if ((float) ($item['discount_setup'] ?? 0) > 0) {
                        // Persist the setup waiver and fee in invoice currency
                        // at the checkout rate so later rate changes cannot
                        // alter the amounts written off here.
                        $item['discount_setup_invoice'] = round((float) $item['discount_setup'] * $currency->getConversionRate(), 2);
                        $item['setup_price_invoice'] = round((float) ($item['setup_price'] ?? 0) * $currency->getConversionRate(), 2);
                    }
                    $order->setConfig($item);
                    $this->di['em']->persist($order);
                    $this->di['em']->flush();

                    $orders[] = $order;

                    // Reserve stock at order creation time instead of leaving it unclaimed until activation.
                    $this->getProductService()->reserveStockForOrder($order);
                    $stockReservedOrders[] = $order;

                    // Reserve promo capacity at order creation time.
                    if ($effectivePromos !== []) {
                        $promoProductService->reservePromosForOrder($effectivePromos, $order);
                        $orderId = (int) $order->getId();

                        // Split the capped item discount across promos so each
                        // redemption row carries its own share for renewals.
                        $shares = $this->getItemPromoDiscountShares($p, $effectivePromos, $cart, $cartProducts);
                        // Round cumulative subtotals so the converted shares add up to the invoice discount.
                        $baseSubtotal = 0.0;
                        $convertedSubtotal = 0.0;
                        foreach ($effectivePromos as $effectivePromo) {
                            $effectivePromoId = (int) $effectivePromo->getId();
                            $baseSubtotal += $shares[$effectivePromoId] ?? 0.0;
                            $convertedTotal = round($baseSubtotal * $currency->getConversionRate(), 2);
                            $discountsByOrderAndPromo[$orderId][$effectivePromoId] = round($convertedTotal - $convertedSubtotal, 2);
                            $convertedSubtotal = $convertedTotal;

                            $reservedPromoUsage[$effectivePromoId] ??= ['promo' => $effectivePromo, 'orderIds' => [], 'count' => 0];
                            $reservedPromoUsage[$effectivePromoId]['orderIds'][] = $orderId;
                            ++$reservedPromoUsage[$effectivePromoId]['count'];
                        }
                    }

                    $orderService = $this->di['mod_service']('order');
                    $orderService->saveStatusChange($order, 'Order Created');

                    $invoice_items[] = [
                        'title' => $order->getTitle(),
                        'price' => $order->getPrice(),
                        'quantity' => $order->getQuantity(),
                        'unit' => $order->getUnit(),
                        'period' => $order->getPeriod(),
                        'taxed' => $taxed,
                        'type' => \Box\Mod\Invoice\Entity\InvoiceItem::TYPE_ORDER,
                        'rel_id' => $order->getId(),
                        'task' => \Box\Mod\Invoice\Entity\InvoiceItem::TASK_ACTIVATE,
                    ];

                    if ((float) $order->getDiscount() > 0) {
                        $invoice_items[] = [
                            'title' => __trans('Discount: :product', [':product' => $order->getTitle()]),
                            'price' => (float) $order->getDiscount() * -1,
                            'quantity' => 1,
                            'unit' => 'discount',
                            'rel_id' => $order->getId(),
                            'taxed' => $taxed,
                        ];
                    }

                    if ($item['setup_price'] > 0) {
                        $setup_price = ($item['setup_price'] * $currency->getConversionRate()) - ($item['discount_setup'] * $currency->getConversionRate());
                        $invoice_items[] = [
                            'title' => __trans(':product setup', [':product' => $order->getTitle()]),
                            'price' => $setup_price,
                            'quantity' => 1,
                            'unit' => 'service',
                            'rel_id' => $order->getId(),
                            'taxed' => $taxed,
                        ];
                    }

                    $master_order ??= $order;
                }

                if ($ca['total'] > 0) { // crete invoice if order total > 0
                    $invoiceService = $this->di['mod_service']('Invoice');
                    $invoiceModel = $invoiceService->prepareInvoice($client, ['client_id' => (int) $client->getId(), 'items' => $invoice_items, 'gateway_id' => $gateway_id]);

                    $clientBalanceService = $this->di['mod_service']('Client', 'Balance');
                    $balanceAmount = $clientBalanceService->getClientBalance($client);
                    $useCredits = round($balanceAmount, 2) >= round($invoiceService->getTotalWithTax($invoiceModel), 2);

                    $invoiceService->issueInvoice($invoiceModel, ['id' => $invoiceModel->getId(), 'use_credits' => false, 'defer_issue_event' => true, 'deferred_issue_use_credits' => $useCredits]);

                    $isUnpaid = $invoiceModel instanceof Invoice
                        && $invoiceModel->getStatus() === Invoice::STATUS_UNPAID;

                    if ($isUnpaid) {
                        $invoiceId = $invoiceModel->getId();
                        foreach ($orders as $order) {
                            $order->setUnpaidInvoiceId($invoiceId);
                            $this->di['em']->persist($order);
                        }
                        $this->di['em']->flush();
                    }

                    // Record which invoice item carries each order's setup fee
                    // so a later waiver restoration targets that exact line.
                    $waiverOrders = [];
                    foreach ($orders as $order) {
                        if ((float) (($order->getConfig() ?? [])['discount_setup'] ?? 0) > 0) {
                            $waiverOrders[$order->getId()] = $order;
                        }
                    }
                    if ($waiverOrders !== []) {
                        $setupLineIdsByOrder = [];
                        foreach ($invoiceService->getInvoiceItemRepository()->findByInvoiceId((int) $invoiceModel->getId()) as $setupLine) {
                            if ($setupLine->getUnit() === 'service' && is_numeric((string) $setupLine->getRelId())) {
                                $setupLineIdsByOrder[(int) $setupLine->getRelId()] = (int) $setupLine->getId();
                            }
                        }
                        foreach ($waiverOrders as $order) {
                            if (!isset($setupLineIdsByOrder[$order->getId()])) {
                                continue;
                            }
                            $config = $order->getConfig() ?? [];
                            $config['setup_invoice_item_id'] = $setupLineIdsByOrder[$order->getId()];
                            $order->setConfig($config);
                            $this->di['em']->persist($order);
                        }
                        $this->di['em']->flush();
                    }
                }

                if ($effectivePromos !== []) {
                    $redemptionStatus = $invoiceModel instanceof Invoice
                        && $invoiceModel->getStatus() === Invoice::STATUS_UNPAID
                        ? \Box\Mod\Product\Entity\PromoRedemption::STATUS_RESERVED
                        : \Box\Mod\Product\Entity\PromoRedemption::STATUS_COMMITTED;
                    $checkoutInvoice = $invoiceModel instanceof Invoice ? $invoiceModel : null;

                    $promoProductService->createCheckoutPromoRedemptionsForPromos($effectivePromos, $client, $orders, $checkoutInvoice, $redemptionStatus, $discountsByOrderAndPromo);
                }

                // Staff checkouts can leave orders pending setup.
                $orderService = $this->di['mod_service']('Order');
                $ids = [];
                $activations = [];
                $hostingAddons = [];
                foreach ($orders as $order) {
                    $ids[] = $order->getId();
                    if (!$activate && !$order->isGroupAddon()) {
                        continue;
                    }
                    $product = $this->getProductService()->findProductById((int) $order->getProductId());

                    $shouldActivate = match ($product->getSetup()) {
                        ProductService::SETUP_AFTER_ORDER => true,
                        ProductService::SETUP_AFTER_PAYMENT => $ca['total'] <= 0
                            ? $orderService->getTotal($order) - ($order->getDiscount() ?? 0) <= 0
                            : $invoiceModel?->getStatus() === Invoice::STATUS_PAID,
                        default => false,
                    };
                    if (!$shouldActivate) {
                        continue;
                    }

                    if ($order->isGroupAddon()) {
                        $parent = $orderService->getAddonParent($order);
                        if (!$parent instanceof Order) {
                            if ($activate) {
                                $orderService->flagAddonForReview($order, 'Identify the parent order before activating this add-on.');
                            }

                            continue;
                        }
                        if ($orderService->supportsQueuedHostingActivation($parent)) {
                            $parentId = $parent->getId();
                            $hostingAddons[$parentId]['parent'] = $parent;
                            $hostingAddons[$parentId]['orderIds'][] = (int) $order->getId();

                            continue;
                        }
                    }

                    if ($activate) {
                        $activations[] = $order;
                    }
                }

                // Finish writing jobs before any synchronous activation can call a provider.
                foreach ($hostingAddons as $group) {
                    $orderService->deferHostingAddons($group['parent'], $group['orderIds']);
                }
                $inlineActivations = [];
                foreach ($activations as $order) {
                    if ($order->getServiceType() === ProductService::HOSTING
                        && $orderService->queueHostingActivation($order, $hostingAddons[$order->getId()]['orderIds'] ?? [])) {
                        continue;
                    }
                    $inlineActivations[] = $order;
                }
                foreach ($inlineActivations as $order) {
                    try {
                        $orderService->activateOrder($order);
                    } catch (\Throwable $e) {
                        // An escaped failure here would roll back the whole
                        // wrapInTransaction() below, including every order
                        // already created for this cart - not just this one.
                        $this->di['logger']->error('Order activation failed after checkout: {exception}', ['exception' => $e]);
                        $notes = "Order could not be activated after checkout due to error: {$e->getMessage()}.";
                        $orderService->orderStatusAdd($order, Order::STATUS_FAILED_SETUP, $notes);
                    }
                }

                return [
                    $master_order,
                    $invoiceModel ?? null,
                    $ids,
                ];
            });
        } catch (\Throwable $e) {
            foreach ($reservedPromoUsage as $usage) {
                try {
                    $this->getProductService()->compensateCheckoutPromoFailure($usage['promo'], $usage['orderIds'], $usage['count']);
                } catch (\Throwable $compensationError) {
                    $this->di['logger']->error('Failed to compensate promo checkout failure', [
                        'exception' => $compensationError,
                        'promo_id' => $usage['promo']->getId(),
                    ]);
                }
            }

            foreach ($stockReservedOrders as $stockReservedOrder) {
                try {
                    $this->getProductService()->releaseReservedStockForOrder($stockReservedOrder, 'checkout_failed');
                } catch (\Throwable $compensationError) {
                    $this->di['logger']->error('Failed to compensate stock checkout failure', [
                        'exception' => $compensationError,
                        'order_id' => $stockReservedOrder->getId(),
                    ]);
                }
            }

            throw $e;
        }

        // The credit lock must be acquired outside the checkout transaction.
        // Checkout is already committed, so a payment failure must not undo
        // its stock or promo reservations; the unpaid invoice can be retried.
        $creditAttemptFailed = false;
        if ($useCredits && $result[1] instanceof Invoice) {
            try {
                $this->di['mod_service']('Invoice')->tryPayWithCredits($result[1]);
            } catch (\Throwable $e) {
                // Keep the durable intent so cron can retry before the event.
                $creditAttemptFailed = true;
                $this->di['logger']->error('Could not apply account credit after checkout: {exception}', ['exception' => $e]);
                if (!$this->di['em']->isOpen()) {
                    $invoiceId = (int) $result[1]->getId();
                    $this->resetEntityManager();
                    $result[1] = $this->di['em']->find(Invoice::class, $invoiceId);
                }
            }
        }

        if (!$creditAttemptFailed && $result[1] instanceof Invoice) {
            try {
                $this->di['mod_service']('Invoice')->notifyDeferredInvoiceIssued($result[1]);
            } catch (\Throwable $e) {
                $this->di['logger']->error('Could not notify invoice issuance after checkout: {exception}', ['exception' => $e]);
                if (!$this->di['em']->isOpen()) {
                    $invoiceId = (int) $result[1]->getId();
                    $this->resetEntityManager();
                    $result[1] = $this->di['em']->find(Invoice::class, $invoiceId);
                }
            }
        }

        return $result;
    }

    public function usePromo(Promo $promo): void
    {
        $this->getProductService()->usePromo($promo);
    }

    public function findActivePromoByCode($code): ?Promo
    {
        return $this->getProductService()->findActivePromoByCode($code);
    }

    /**
     * Function checks if product is related to other products in cart
     * If relation exists then count discount for this.
     */
    protected function getRelatedItemsDiscount(
        Cart $cart,
        CartProduct $model,
        ?array $cartProducts = null,
    ): float {
        $config = $this->getItemConfig($model);

        $list = [];
        $products = $cartProducts ?? $this->getCartProducts($cart);
        foreach ($products as $p) {
            $item = [
                'id' => $p->getId(),
                'cart_id' => $p->getCart()?->getId(),
                'product_id' => $p->getProductId(),
                'config' => $this->getItemConfig($p),
            ];
            $list[] = $item;
        }

        return $this->getProductService()->getRelatedProductDiscountByProductId((int) $model->getProductId(), $list, $config);
    }

    protected function getItemPromoDiscount(CartProduct $model, Promo $promo, bool $allowPriceOverride = false)
    {
        $config = $this->getItemConfig($model);

        return $this->getProductService()->getProductDiscountById((int) $model->getProductId(), $promo, $config, $allowPriceOverride);
    }

    public function getItemConfig(CartProduct $model): array
    {
        return $model->getConfig() ?? [];
    }

    private function getProductService(): ProductService
    {
        return $this->di['mod_service']('Product');
    }

    private function getProductId(Product $product): int
    {
        return (int) $product->getId();
    }

    private function getProductTitle(Product $product): string
    {
        return (string) $product->getTitle();
    }

    public function cartProductToApiArray(
        CartProduct $model,
        ?Cart $cart = null,
        ?array $cartProducts = null,
        ?array $promosOverride = null,
    ): array {
        $cart ??= $model->getCart();
        $allowPriceOverride = $cart instanceof Cart && $this->isStaffBasket($cart);
        $productView = $this->getProductService()->getCartProductViewData($model, $allowPriceOverride);
        $config = $productView['config'];
        $setup = $productView['setup_price'];
        $price = $productView['price'];
        $qty = $productView['quantity'];

        [$discount_price, $discount_setup] = $this->getProductDiscount($model, $setup, $cart, $cartProducts, $promosOverride);

        $discount_total = $discount_price + $discount_setup;

        $subtotal = ($price * $qty);
        if (abs($discount_total) > ($subtotal + $setup)) {
            $discount_total = $subtotal;
            $discount_price = $subtotal;
        }

        return array_merge($config, [
            'id' => $model->getId(),
            'product_id' => $productView['product_id'],
            'form_id' => $productView['form_id'],
            'title' => $productView['title'],
            'type' => $productView['type'],
            'quantity' => $qty,
            'unit' => $productView['unit'],
            'price' => $price,
            'setup_price' => $setup,
            'discount' => $discount_total,
            'discount_price' => $discount_price,
            'discount_setup' => $discount_setup,
            'total' => $subtotal,
        ]);
    }

    public function getProductDiscount(
        CartProduct $cartProduct,
        $setup,
        ?Cart $cart = null,
        ?array $cartProducts = null,
        ?array $promosOverride = null,
    ): array {
        $cart ??= $cartProduct->getCart();
        if (!$cart instanceof Cart) {
            throw new \FOSSBilling\Core\Exception\BaseException('Cart not found');
        }

        $promos = $promosOverride ?? $this->getCartManualPromo($cart);
        if ($promos === []) {
            return [$this->getRelatedItemsDiscount($cart, $cartProduct, $cartProducts), 0];
        }

        $shares = $this->getItemPromoDiscountShares($cartProduct, $promos, $cart, $cartProducts);
        $discount_price = array_sum($shares);

        $discount_setup = 0;
        foreach ($promos as $promo) {
            $promoApplies = $this->getProductService()->isPromoApplicableToProductById(
                (int) $cartProduct->getProductId(),
                $promo,
                $this->getItemConfig($cartProduct),
            );

            if ($promo->isFreeSetup() && $promoApplies) {
                $discount_setup = $setup;

                break;
            }
        }

        return [$discount_price, $discount_setup];
    }

    private function getCartManualPromo(Cart $cart): array
    {
        if (!$cart->getPromoId()) {
            return [];
        }

        return [$this->getProductService()->findPromoById((int) $cart->getPromoId())];
    }

    /**
     * Split one cart item's price discount across several promos.
     *
     * Shares add up to the item's capped discount_price, so per-promo amounts
     * stay consistent with what is actually charged and recorded.
     *
     * @param list<Promo> $promos
     *
     * @return array<int, float> promo id => discount share (base currency)
     */
    public function getItemPromoDiscountShares(
        CartProduct $cartProduct,
        array $promos,
        ?Cart $cart = null,
        ?array $cartProducts = null,
    ): array {
        $cart ??= $cartProduct->getCart();
        if (!$cart instanceof Cart) {
            throw new \FOSSBilling\Core\Exception\BaseException('Cart not found');
        }

        $allowPriceOverride = $this->isStaffBasket($cart);
        $raw = [];
        foreach ($promos as $promo) {
            $raw[(int) $promo->getId()] = (float) $this->getItemPromoDiscount($cartProduct, $promo, $allowPriceOverride);
        }

        $rawTotal = array_sum($raw);
        if ($rawTotal <= 0) {
            return array_map(static fn (): float => 0.0, $raw);
        }

        $productView = $this->getProductService()->getCartProductViewData($cartProduct, $allowPriceOverride);
        $subtotal = (float) $productView['price'] * (float) $productView['quantity'];
        $cappedTotal = min($rawTotal, $subtotal);

        $shares = [];
        foreach ($raw as $promoId => $amount) {
            $shares[$promoId] = round($amount / $rawTotal * $cappedTotal, 2);
        }

        // Rounding can leave the shares a cent off the capped total; fold the
        // remainder into the largest share so they always reconcile.
        $drift = round($cappedTotal - array_sum($shares), 2);
        if ($drift != 0.0) {
            $largest = array_keys($shares, max($shares))[0];
            $shares[$largest] = round($shares[$largest] + $drift, 2);
        }

        return $shares;
    }
}
