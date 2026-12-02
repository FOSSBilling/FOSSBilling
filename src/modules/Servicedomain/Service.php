<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Servicedomain;

use Box\Mod\Product\Entity\Product;
use FOSSBilling\Api\DateTimeFormat;
use FOSSBilling\SecretConfig;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

class Service implements \FOSSBilling\InjectionAwareInterface
{
    /**
     * Sent by the admin UI in place of a secret registrar config field's value
     * to mean "keep the currently stored value". Blank input means the same
     * thing; this sentinel exists only for clients that can't send an empty string.
     */
    public const string REGISTRAR_CREDENTIAL_KEEP_SENTINEL = '__KEEP__';

    protected ?\Pimple\Container $di = null;
    private Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /**
     * Top-level cart-config keys a client is authorized to set when ordering
     * a domain product. Admin-controlled free-domain offer fields
     * (free_domain, free_transfer, free_tlds, free_domain_periods) are
     * stripped from client input before the merge.
     *
     * @return list<string>
     */
    public function clientSettableConfigKeys(): array
    {
        return [
            'action',
            'register_sld',
            'register_tld',
            'register_years',
            'transfer_sld',
            'transfer_tld',
            'transfer_code',
            'owndomain_sld',
            'owndomain_tld',
            'ns1',
            'ns2',
            'ns3',
            'ns4',
            'period',
            'quantity',
        ];
    }

    public function getModulePermissions(): array
    {
        return [
            'manage_domains' => [
                'type' => 'bool',
                'display_name' => __trans('Manage domains'),
                'description' => __trans('Allows the staff member to manage domain services (nameservers, contacts, privacy, transfers).'),
            ],
            'manage_tlds' => [
                'type' => 'bool',
                'display_name' => __trans('Manage TLDs'),
                'description' => __trans('Allows the staff member to create, update, and delete TLDs and their pricing.'),
            ],
            'manage_registrars' => [
                'type' => 'bool',
                'display_name' => __trans('Manage registrars'),
                'description' => __trans('Allows the staff member to install, update, and delete domain registrars.'),
            ],
        ];
    }

    public function getCartProductTitle(Product $product, array $data): ?string
    {
        if (
            isset($data['action']) && $data['action'] == 'register'
            && isset($data['register_tld']) && isset($data['register_sld'])
        ) {
            return __trans('Domain :domain registration', [':domain' => $data['register_sld'] . $data['register_tld']]);
        }

        if (
            isset($data['action']) && $data['action'] == 'transfer'
            && isset($data['transfer_tld']) && isset($data['transfer_sld'])
        ) {
            return __trans('Domain :domain transfer', [':domain' => $data['transfer_sld'] . $data['transfer_tld']]);
        }

        return $product->getTitle();
    }

    public function validateOrderData(&$data, ?Product $product = null): void
    {
        $validator = $this->di['validator'];

        $required = [
            'action' => 'Are you registering new domain or transferring existing? Action parameter missing',
        ];
        $validator->checkRequiredParamsForArray($required, $data);

        $action = $data['action'];
        if (!in_array($action, ['register', 'transfer', 'owndomain'])) {
            throw new \FOSSBilling\Exception('Invalid domain action.');
        }

        if ($action == 'owndomain') {
            $required = [
                'owndomain_tld' => 'Domain TLD is required.',
                'owndomain_sld' => 'Domain name is required.',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data);

            if (!$validator->isSldValid($data['owndomain_sld'])) {
                throw new \FOSSBilling\InformationException('Domain name :domain is invalid', [':domain' => $data['owndomain_sld']]);
            }

            if (!$validator->isTldValid($data['owndomain_tld'])) {
                throw new \FOSSBilling\InformationException('TLD is invalid');
            }

            $data['owndomain_tld'] = $this->normalizeTld($data['owndomain_tld']);
        }

        if ($action == 'transfer') {
            $required = [
                'transfer_tld' => 'Transfer domain type (TLD) is required.',
                'transfer_sld' => 'Transfer domain name (SLD) is required.',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data);

            if (!$validator->isSldValid($data['transfer_sld'])) {
                throw new \FOSSBilling\InformationException('Domain name :domain is invalid', [':domain' => $data['transfer_sld']]);
            }

            $tld = $this->tldFindOneByTld($data['transfer_tld']);
            if (!$tld instanceof \Model_Tld) {
                throw new \FOSSBilling\InformationException('TLD not found');
            }
            if (!$tld->active) {
                throw new \FOSSBilling\InformationException('TLD is not active');
            }
            $data['transfer_tld'] = $tld->tld;

            $domain = $data['transfer_sld'] . $tld->tld;
            if (!$this->canBeTransferred($tld, $data['transfer_sld'])) {
                throw new \FOSSBilling\InformationException(':domain cannot be transferred!', [':domain' => $domain]);
            }

            if ($tld->require_transfer_code && trim((string) ($data['transfer_code'] ?? '')) === '') {
                throw new \FOSSBilling\InformationException('A transfer code (EPP/auth code) is required to transfer :domain', [':domain' => $domain]);
            }

            $data['period'] = '1Y';
            $data['quantity'] = 1;
        }

        if ($action == 'register') {
            $required = [
                'register_tld' => 'Domain registration tld parameter missing.',
                'register_sld' => 'Domain registration sld parameter missing.',
                'register_years' => 'Domain registration period is missing. Please check domain availability before proceeding.',
            ];
            $this->di['validator']->checkRequiredParamsForArray($required, $data);

            if (!$validator->isSldValid($data['register_sld'])) {
                throw new \FOSSBilling\InformationException('Domain name :domain is invalid', [':domain' => $data['register_sld']]);
            }

            $tld = $this->tldFindOneByTld($data['register_tld']);
            if (!$tld instanceof \Model_Tld) {
                throw new \FOSSBilling\InformationException('TLD not found');
            }
            if (!$tld->active) {
                throw new \FOSSBilling\InformationException('TLD is not active');
            }
            $data['register_tld'] = $tld->tld;

            $years = filter_var($data['register_years'], FILTER_VALIDATE_INT);
            if ($years === false || $years < 1) {
                throw new \FOSSBilling\InformationException('Domain registration period must be a positive integer');
            }

            $allowedPeriods = $this->getTldPeriodsArray($tld);
            if ($allowedPeriods !== null) {
                if (!in_array($years, $allowedPeriods, true)) {
                    throw new \FOSSBilling\InformationException(':tld can only be registered for :periods years', [':tld' => $tld->tld, ':periods' => implode(', ', $allowedPeriods)]);
                }
            } elseif ($years < ($tld->min_years ?? 1)) {
                throw new \FOSSBilling\InformationException(':tld can be registered for at least :years years', [':tld' => $tld->tld, ':years' => $tld->min_years]);
            }

            $domain = $data['register_sld'] . $tld->tld;
            if (!$this->isDomainAvailable($tld, $data['register_sld'])) {
                throw new \FOSSBilling\InformationException(':domain is already registered!', [':domain' => $domain]);
            }

            $data['period'] = $years . 'Y';
        }
    }

    public function generateOrderTitle(array $config): ?string
    {
        return match ($config['action']) {
            'transfer' => $config['transfer_sld'] . $config['transfer_tld'],
            'register' => $config['register_sld'] . $config['register_tld'],
            default => null,
        };
    }

    /**
     * Creates domain service object from order.
     *
     * @return \Model_ServiceDomain
     */
    public function action_create(\Model_ClientOrder $order)
    {
        $orderService = $this->di['mod_service']('order');
        $c = $orderService->getConfig($order);

        $this->validateOrderData($c);

        [$sld, $tld] = $this->_getTuple($c);
        $years = $c['register_years'] ?? 1;

        // @todo ?
        $systemService = $this->di['mod_service']('system');
        $ns = $systemService->getNameservers();
        if (empty($ns)) {
            throw new \FOSSBilling\InformationException('Default domain nameservers are not configured');
        }

        $tldModel = $this->tldFindOneByTld($tld);

        $model = $this->di['db']->dispense('ServiceDomain');
        $model->client_id = $order->client_id;
        $model->tld_registrar_id = $tldModel->tld_registrar_id;
        $model->sld = $sld;
        $model->tld = $tld;
        $model->period = $years;
        $model->transfer_code = $c['transfer_code'] ?? null;
        $model->privacy = false;
        $model->action = $c['action'];
        $model->ns1 = (isset($c['ns1']) && !empty($c['ns1'])) ? $c['ns1'] : $ns['nameserver_1'];
        $model->ns2 = (isset($c['ns2']) && !empty($c['ns1'])) ? $c['ns2'] : $ns['nameserver_2'];
        $model->ns3 = (isset($c['ns3']) && !empty($c['ns1'])) ? $c['ns3'] : $ns['nameserver_3'];
        $model->ns4 = (isset($c['ns4']) && !empty($c['ns1'])) ? $c['ns4'] : $ns['nameserver_4'];

        $client = $this->di['db']->getExistingModelById('Client', $model->client_id, 'Client not found');

        $model->contact_first_name = $client->first_name;
        $model->contact_last_name = $client->last_name;
        $model->contact_email = $client->email;
        $model->contact_company = $client->company;
        $model->contact_address1 = $client->address_1;
        $model->contact_address2 = $client->address_2;
        $model->contact_country = $client->country;
        $model->contact_city = $client->city;
        $model->contact_state = $client->state;
        $model->contact_postcode = $client->postcode;
        $model->contact_phone_cc = $client->phone_cc;
        $model->contact_phone = $client->phone;

        $model->created_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');

        $this->di['db']->store($model);

        return $model;
    }

    /**
     * Register or transfer domain on activation.
     *
     * @return \Model_ServiceDomain
     */
    public function action_activate(\Model_ClientOrder $order)
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \Model_ServiceDomain) {
            throw new \FOSSBilling\Exception('Could not activate order. Service was not created');
        }

        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        if ($model->action == 'register') {
            $adapter->registerDomain($domain);
        }

        if ($model->action == 'transfer') {
            $adapter->transferDomain($domain);
        }

        // reset action
        $model->action = null;
        $this->di['db']->store($model);

        try {
            $this->syncWhois($model, $order);
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return $model;
    }

    public function action_renew(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \Model_ServiceDomain) {
            throw new \FOSSBilling\Exception('Order :id has no active service', [':id' => $order->id]);
        }
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $adapter->renewDomain($domain);

        $this->syncWhois($model, $order);

        return true;
    }

    /**
     * @todo
     */
    public function action_suspend(\Model_ClientOrder $order): bool
    {
        return true;
    }

    /**
     * @todo
     */
    public function action_unsuspend(\Model_ClientOrder $order): bool
    {
        return true;
    }

    public function action_cancel(\Model_ClientOrder $order): bool
    {
        $orderService = $this->di['mod_service']('order');
        $model = $orderService->getOrderService($order);
        if (!$model instanceof \Model_ServiceDomain) {
            throw new \FOSSBilling\Exception('Order :id has no active service', [':id' => $order->id]);
        }
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $adapter->deleteDomain($domain);

        return true;
    }

    public function action_uncancel(\Model_ClientOrder $order): bool
    {
        $this->action_activate($order);

        return true;
    }

    public function action_delete(\Model_ClientOrder $order): void
    {
        $orderService = $this->di['mod_service']('order');
        $service = $orderService->getOrderService($order);

        if ($service instanceof \Model_ServiceDomain) {
            // cancel if not canceled
            if ($order->status != \Model_ClientOrder::STATUS_CANCELED) {
                $this->action_cancel($order);
            }
            $this->di['db']->trash($service);
        }
    }

    protected function syncWhois(\Model_ServiceDomain $model, \Model_ClientOrder $order)
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);

        // update whois
        $whois = $adapter->getDomainDetails($domain);

        $locked = $whois->getLocked();
        if ($locked !== null) {
            $model->locked = $locked;
        }

        $privacy = $whois->getPrivacyEnabled();
        if ($privacy !== null) {
            $model->privacy = $privacy;
        }

        // sync whois
        $contact = $whois->getContactRegistrar();

        $model->contact_first_name = $contact->getFirstName();
        $model->contact_last_name = $contact->getLastName();
        $model->contact_email = $contact->getEmail();
        $model->contact_company = $contact->getCompany();
        $model->contact_address1 = $contact->getAddress1();
        $model->contact_address2 = $contact->getAddress2();
        $model->contact_country = $contact->getCountry();
        $model->contact_city = $contact->getCity();
        $model->contact_state = $contact->getState();
        $model->contact_postcode = $contact->getZip();
        $model->contact_phone_cc = $contact->getTelCc();
        $model->contact_phone = $contact->getTel();

        $model->details = serialize($whois);
        $model->expires_at = $this->formatRegistrarTimestamp($whois->getExpirationTime());
        $model->registered_at = $this->formatRegistrarTimestamp($whois->getRegistrationTime());
        $model->synced_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');

        $this->di['db']->store($model);
    }

    public function synchronizeDomain(\Model_ServiceDomain $model): void
    {
        $order = $this->di['mod_service']('order')->getServiceOrder($model);
        if (!$order instanceof \Model_ClientOrder) {
            throw new \FOSSBilling\Exception('Domain order not found');
        }

        $this->syncWhois($model, $order);
    }

    public function updateNameservers(\Model_ServiceDomain $model, $data): bool
    {
        if (!isset($data['ns1'])) {
            throw new \FOSSBilling\InformationException('Nameserver 1 is required');
        }
        if (!isset($data['ns2'])) {
            throw new \FOSSBilling\InformationException('Nameserver 2 is required');
        }

        $ns1 = $data['ns1'];
        $ns2 = $data['ns2'];
        $ns3 = $data['ns3'] ?? null;
        $ns4 = $data['ns4'] ?? null;

        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $domain->setNs1($ns1);
        $domain->setNs2($ns2);
        $domain->setNs3($ns3);
        $domain->setNs4($ns4);
        $adapter->modifyNs($domain);

        $model->ns1 = $ns1;
        $model->ns2 = $ns2;
        $model->ns3 = $ns3;
        $model->ns4 = $ns4;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Updated domain #%s nameservers', $id);

        return true;
    }

    public function updateContacts(\Model_ServiceDomain $model, $data): bool
    {
        $required = [
            'contact' => 'Required field contact is missing',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $data);

        $contact = $data['contact'];

        $required = [
            'first_name' => 'Required field first_name is missing',
            'last_name' => 'Required field last_name is missing',
            'email' => 'Required field email is missing',
            'address1' => 'Required field address1 is missing',
            'country' => 'Required field country is missing',
            'city' => 'Required field city is missing',
            'state' => 'Required field state is missing',
            'postcode' => 'Required field postcode is missing',
            'phone_cc' => 'Required field phone_cc is missing',
            'phone' => 'Required field phone is missing',
        ];
        $this->di['validator']->checkRequiredParamsForArray($required, $contact);

        $model->contact_first_name = $contact['first_name'];
        $model->contact_last_name = $contact['last_name'];
        $model->contact_email = $contact['email'];
        $model->contact_company = $contact['company'];
        $model->contact_address1 = $contact['address1'];
        $model->contact_address2 = $contact['address2'];
        $model->contact_country = $contact['country'];
        $model->contact_city = $contact['city'];
        $model->contact_state = $contact['state'];
        $model->contact_postcode = $contact['postcode'];
        $model->contact_phone_cc = $contact['phone_cc'];
        $model->contact_phone = $contact['phone'];

        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $adapter->modifyContact($domain);

        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Updated domain #%s WHOIS details', $id);

        return true;
    }

    public function getTransferCode(\Model_ServiceDomain $model)
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);

        return $adapter->getEpp($domain);
    }

    public function lock(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $epp = $adapter->lock($domain);

        $model->locked = true;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Locking domain #%s', $id);

        return true;
    }

    public function unlock(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $epp = $adapter->unlock($domain);

        $model->locked = false;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Unlocking domain #%s', $id);

        return true;
    }

    public function enablePrivacyProtection(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $adapter->enablePrivacyProtection($domain);

        $model->privacy = true;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Enabled privacy protection of #%s domain', $id);

        return true;
    }

    public function disablePrivacyProtection(\Model_ServiceDomain $model): bool
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);
        $adapter->disablePrivacyProtection($domain);

        $model->privacy = false;
        $model->updated_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Disabled privacy protection of #%s domain', $id);

        return true;
    }

    public function canBeTransferred(\Model_Tld $model, $sld)
    {
        if (empty($sld)) {
            throw new \FOSSBilling\InformationException('Domain name is invalid');
        }

        if (!$model->allow_transfer) {
            throw new \FOSSBilling\InformationException('Domain cannot be transferred', null, 403);
        }

        // @adapterAction
        $domain = new \Registrar_Domain();
        $domain->setTld($model->tld);
        $domain->setSld($sld);

        $tldRegistrar = $this->di['db']->getExistingModelById('TldRegistrar', $model->tld_registrar_id, 'Registrar not found');
        $this->registrarValidateConfiguration($tldRegistrar);
        $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar);

        return $adapter->isDomaincanBeTransferred($domain);
    }

    public function isDomainAvailable(\Model_Tld $model, $sld)
    {
        if (empty($sld)) {
            throw new \FOSSBilling\InformationException('Domain name is invalid');
        }

        $validator = $this->di['validator'];
        if (!$validator->isSldValid($sld)) {
            throw new \FOSSBilling\InformationException('Domain name :domain is invalid', [':domain' => $sld]);
        }

        if (!$model->allow_register) {
            throw new \FOSSBilling\InformationException('Domain cannot be registered', null, 403);
        }

        // @adapterAction
        $domain = new \Registrar_Domain();
        $domain->setTld($model->tld);
        $domain->setSld($sld);

        $tldRegistrar = $this->di['db']->getExistingModelById('TldRegistrar', $model->tld_registrar_id, 'Registrar not found');
        $this->registrarValidateConfiguration($tldRegistrar);
        $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar);

        return $adapter->isDomainAvailable($domain);
    }

    public function syncExpirationDate(\Model_ServiceDomain $model): void
    {
        // @adapterAction
        [$domain, $adapter] = $this->_getD($model);

        $whois = $adapter->getDomainDetails($domain);

        $expiresAt = $this->formatRegistrarTimestamp($whois->getExpirationTime());
        if ($expiresAt !== null) {
            $model->expires_at = $expiresAt;
        }

        $this->di['db']->store($model);
    }

    public function toApiArray(\Model_ServiceDomain $model, $deep = false, $identity = null): array
    {
        $data = [
            'domain' => $model->sld . $model->tld,
            'sld' => $model->sld,
            'tld' => $model->tld,
            'ns1' => $model->ns1,
            'ns2' => $model->ns2,
            'ns3' => $model->ns3,
            'ns4' => $model->ns4,
            'period' => $model->period,
            'privacy' => $model->privacy,
            'locked' => $model->locked,
            'registered_at' => DateTimeFormat::format($model->registered_at),
            'expires_at' => DateTimeFormat::format($model->expires_at),
            'synced_at' => DateTimeFormat::format($model->synced_at),
            'contact' => [
                'first_name' => $model->contact_first_name,
                'last_name' => $model->contact_last_name,
                'email' => $model->contact_email,
                'company' => $model->contact_company,
                'address1' => $model->contact_address1,
                'address2' => $model->contact_address2,
                'country' => $model->contact_country,
                'city' => $model->contact_city,
                'state' => $model->contact_state,
                'postcode' => $model->contact_postcode,
                'phone_cc' => $model->contact_phone_cc,
                'phone' => $model->contact_phone,
            ],
        ];

        if ($identity instanceof \Model_Admin) {
            $data['transfer_code'] = $model->transfer_code;

            $tldRegistrar = $this->di['db']->load('TldRegistrar', $model->tld_registrar_id);
            $data['registrar'] = $tldRegistrar instanceof \Model_TldRegistrar ? $tldRegistrar->name : null;
        }

        return $data;
    }

    private function _getTuple($data): array
    {
        $action = $data['action'];
        [$sld, $tld] = [null, null];

        if ($action == 'owndomain') {
            $sld = $data['owndomain_sld'];
            $tld = str_contains((string) $data['domain']['owndomain_tld'], '.') ? $data['domain']['owndomain_tld'] : '.' . $data['domain']['owndomain_tld'];
        }

        if ($action == 'transfer') {
            $sld = $data['transfer_sld'];
            $tld = $data['transfer_tld'];
        }

        if ($action == 'register') {
            $sld = $data['register_sld'];
            $tld = $data['register_tld'];
        }

        return [$sld, $tld];
    }

    protected function _getD(\Model_ServiceDomain $model): array
    {
        $orderService = $this->di['mod_service']('order');
        $order = $orderService->getServiceOrder($model);

        $tldRegistrar = $this->di['db']->load('TldRegistrar', $model->tld_registrar_id);

        if ($order instanceof \Model_ClientOrder) {
            $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar, $order);
        } else {
            $adapter = $this->registrarGetRegistrarAdapter($tldRegistrar);
        }

        $d = new \Registrar_Domain();

        $d->setLocked($model->locked);
        $d->setNs1($model->ns1);
        $d->setNs2($model->ns2);
        $d->setNs3($model->ns3);
        $d->setNs4($model->ns4);

        // merge info with current profile
        $client = $this->di['db']->load('Client', $model->client_id)
            ?? throw new \FOSSBilling\Exception('Client not found');

        // Either side can be null, so coalesce to '' for the registrar adapters.
        $email = (string) (empty($model->contact_email) ? $client->email : $model->contact_email);
        $first_name = (string) (empty($model->contact_first_name) ? $client->first_name : $model->contact_first_name);
        $last_name = (string) (empty($model->contact_last_name) ? $client->last_name : $model->contact_last_name);
        $city = (string) (empty($model->contact_city) ? $client->city : $model->contact_city);
        $zip = (string) (empty($model->contact_postcode) ? $client->postcode : $model->contact_postcode);
        $country = (string) (empty($model->contact_country) ? $client->country : $model->contact_country);
        $state = (string) (empty($model->contact_state) ? $client->state : $model->contact_state);
        $phone = (string) (empty($model->contact_phone) ? $client->phone : $model->contact_phone);
        $phone_cc = (string) (empty($model->contact_phone_cc) ? $client->phone_cc : $model->contact_phone_cc);
        $company = (string) (empty($model->contact_company) ? $client->company : $model->contact_company);
        $address1 = (string) (empty($model->contact_address1) ? $client->address_1 : $model->contact_address1);
        $address2 = (string) (empty($model->contact_address2) ? $client->address_2 : $model->contact_address2);
        $birthday = !empty($client->birthday) ? $client->birthday : '';
        $company_number = !empty($client->company_number) ? $client->company_number : '';
        $document_nr = (string) ($this->di['mod_service']('client')->resolveDocumentNumber($client) ?? '');

        $contact = new \Registrar_Domain_Contact();
        $contact
            ->setEmail($email)
            ->setUsername($email)
            ->setPassword($this->di['tools']->generatePassword(10))
            ->setFirstname($first_name)
            ->setLastname($last_name)
            ->setCity($city)
            ->setZip($zip)
            ->setCountry($country)
            ->setState($state)
            ->setTel($phone)
            ->setTelCC($phone_cc)
            ->setCompany($company)
            ->setCompanyNumber($company_number)
            ->setAddress1($address1)
            ->setAddress2($address2)
            ->setFax($phone)
            ->setFaxCC($phone_cc)
            ->setBirthday($birthday)
            ->setDocumentNr($document_nr);

        $d->setContactRegistrar($contact);
        $d->setContactAdmin($contact);
        $d->setContactTech($contact);
        $d->setContactBilling($contact);

        $d->setTld($model->tld);
        $d->setSld($model->sld);
        $d->setRegistrationPeriod($model->period);
        $d->setEpp($model->transfer_code);

        if ($model->expires_at) {
            $d->setExpirationTime(strtotime($model->expires_at));
        }

        return [$d, $adapter];
    }

    public static function onBeforeAdminCronRun(\Box_Event $event): bool
    {
        try {
            $di = $event->getDi();
            $domainService = $di['mod_service']('servicedomain');
            $domainService->batchSyncExpirationDates();
        } catch (\Throwable $e) {
            error_log($e->getMessage());
            if ($e instanceof \Error) {
                \Sentry\captureException($e);
            }
        }

        return true;
    }

    public function batchSyncExpirationDates(): bool
    {
        $key = 'servicedomain_last_sync';

        $ss = $this->di['mod_service']('system');
        $last_time = $ss->getParamValue($key);
        if ($last_time && (time() - strtotime((string) $last_time)) < 86400 * 30) {
            return false;
        }

        $list = $this->di['db']->find('ServiceDomain');

        $hadProgrammingError = false;
        foreach ($list as $domain) {
            try {
                $this->syncExpirationDate($domain);
            } catch (\Throwable $e) {
                $this->di['logger']->error($e->getMessage(), ['domain_id' => $domain->id]);
                // Caught programming errors still need to reach Sentry.
                if ($e instanceof \Error) {
                    $hadProgrammingError = true;
                    \Sentry\captureException($e);
                }
            }
        }

        if (!$hadProgrammingError) {
            $ss->setParamValue($key, date('Y-m-d H:i:s'));
        }

        $this->di['logger']->info('Executed action to synchronize domain expiration dates with registrar');

        return true;
    }

    public function tldCreate($data)
    {
        $data = $this->validateTldConfiguration($data);
        $normalizedTld = $this->normalizeTld($data['tld']);
        $registrar = $this->di['db']->getExistingModelById('TldRegistrar', $data['tld_registrar_id'], 'Registrar not found');
        $this->registrarValidateConfiguration($registrar);

        $model = $this->di['db']->dispense('Tld');
        $model->tld = $normalizedTld;
        $model->tld_registrar_id = $data['tld_registrar_id'];
        $model->price_registration = $data['price_registration'];
        $model->price_renew = $data['price_renew'];
        $model->price_transfer = $data['price_transfer'];
        $model->min_years = isset($data['min_years']) ? (int) $data['min_years'] : 1;
        $model->periods = array_key_exists('periods', $data) ? $data['periods'] : null;
        $model->allow_register = isset($data['allow_register']) ? (bool) $data['allow_register'] : true;
        $model->allow_transfer = isset($data['allow_transfer']) ? (bool) $data['allow_transfer'] : true;
        $model->require_transfer_code = isset($data['require_transfer_code']) && (bool) $data['require_transfer_code'];
        $model->active = isset($data['active']) ? (bool) $data['active'] : true;
        $model->updated_at = date('Y-m-d H:i:s');
        $model->created_at = date('Y-m-d H:i:s');

        $id = $this->di['db']->store($model);

        $this->di['logger']->info('Created new top level domain %s', $model->tld);

        return $id;
    }

    public function tldUpdate(\Model_Tld $model, $data): bool
    {
        $data = $this->validateTldConfiguration($data);
        $model->tld = $this->normalizeTld($model->tld);

        if (array_key_exists('tld_registrar_id', $data)) {
            $registrar = $this->di['db']->getExistingModelById('TldRegistrar', $data['tld_registrar_id'], 'Registrar not found');
            $this->registrarValidateConfiguration($registrar);
        }

        $model->tld_registrar_id = $data['tld_registrar_id'] ?? $model->tld_registrar_id;
        $model->price_registration = $data['price_registration'] ?? $model->price_registration;
        $model->price_renew = $data['price_renew'] ?? $model->price_renew;
        $model->price_transfer = $data['price_transfer'] ?? $model->price_transfer;
        $model->min_years = $data['min_years'] ?? $model->min_years;
        $model->periods = array_key_exists('periods', $data) ? $data['periods'] : $model->periods;
        $model->allow_register = $data['allow_register'] ?? $model->allow_register;
        $model->allow_transfer = $data['allow_transfer'] ?? $model->allow_transfer;
        $model->require_transfer_code = array_key_exists('require_transfer_code', $data) ? (bool) $data['require_transfer_code'] : $model->require_transfer_code;
        $model->active = $data['active'] ?? $model->active;
        $model->updated_at = date('Y-m-d H:i:s');

        $this->di['db']->store($model);

        $this->di['logger']->info('Updated top level domain %s', $model->tld);

        return true;
    }

    private function validateTldConfiguration(array $data): array
    {
        foreach (['price_registration', 'price_renew', 'price_transfer'] as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            if (!is_numeric($data[$field])) {
                throw new \FOSSBilling\InformationException('Domain price must be a non-negative number');
            }

            $price = (float) $data[$field];
            if (!is_finite($price) || $price < 0) {
                throw new \FOSSBilling\InformationException('Domain price must be a non-negative number');
            }
            $data[$field] = $price;
        }

        if (array_key_exists('min_years', $data)) {
            $minimumYears = filter_var($data['min_years'], FILTER_VALIDATE_INT);
            if ($minimumYears === false || $minimumYears < 1) {
                throw new \FOSSBilling\InformationException('Minimum registration period must be a positive integer');
            }
            $data['min_years'] = $minimumYears;
        }

        if (array_key_exists('periods', $data)) {
            $data['periods'] = $this->normalizePeriods($data['periods']);
        }

        return $data;
    }

    /**
     * Normalize a raw comma-separated "periods" string into a sorted, deduplicated
     * comma-separated string of positive integers, or null when empty.
     */
    private function normalizePeriods(?string $periods): ?string
    {
        if ($periods === null || trim($periods) === '') {
            return null;
        }

        $years = array_filter(array_map(trim(...), explode(',', $periods)), fn ($year): bool => $year !== '');

        $normalized = [];
        foreach ($years as $year) {
            $value = filter_var($year, FILTER_VALIDATE_INT);
            if ($value === false || $value < 1) {
                throw new \FOSSBilling\InformationException('Registration periods must be a comma-separated list of positive integers');
            }
            $normalized[] = $value;
        }

        if ($normalized === []) {
            return null;
        }

        $normalized = array_unique($normalized);
        sort($normalized);

        return implode(',', $normalized);
    }

    /**
     * The allowed registration periods (in years), sorted ascending, or null when
     * this TLD has no explicit period list and any period from min_years upwards
     * is allowed.
     *
     * @return int[]|null
     */
    private function getTldPeriodsArray(\Model_Tld $tld): ?array
    {
        if (empty($tld->periods) || trim((string) $tld->periods) === '') {
            return null;
        }

        $years = array_unique(array_map(intval(...), explode(',', (string) $tld->periods)));
        sort($years);

        return $years;
    }

    public function tldGetSearchQuery($data): array
    {
        $query = 'SELECT * FROM tld';

        $hide_inactive = (bool) ($data['hide_inactive'] ?? false);
        $allow_register = $data['allow_register'] ?? null;
        $allow_transfer = $data['allow_transfer'] ?? null;

        $where = [];
        $bindings = [];

        if ($hide_inactive) {
            $where[] = 'active = 1';
        }

        if ($allow_register !== null) {
            $where[] = 'allow_register = 1';
        }

        if ($allow_transfer !== null) {
            $where[] = 'allow_transfer = 1';
        }

        if (!empty($where)) {
            $query = $query . ' WHERE ' . implode(' AND ', $where);
        }

        $query .= ' ORDER BY id ASC';

        return [$query, $bindings];
    }

    public function tldFindAllActive()
    {
        return $this->di['db']->find('Tld', 'active = 1 ORDER by id ASC');
    }

    public function tldFindOneActiveById($id)
    {
        return $this->di['db']->findOne('Tld', 'id = :id AND active = 1 ORDER by id ASC', [':id' => $id]);
    }

    public function tldGetPairs()
    {
        return $this->di['db']->getAssoc('SELECT id, tld from tld WHERE active = 1 ORDER by id ASC');
    }

    public function tldAlreadyRegistered($tld): bool
    {
        return $this->tldFindOneByTld($tld) instanceof \Model_Tld;
    }

    public function tldRm(\Model_Tld $model): bool
    {
        $id = $model->id;
        $this->di['db']->trash($model);
        $this->di['logger']->info('Deleted top level domain %s', $id);

        return true;
    }

    public function tldToApiArray(\Model_Tld $model, $identity = null): array
    {
        $result = [
            'id' => $model->id,
            'tld' => $model->tld,
            'price_registration' => $model->price_registration,
            'price_renew' => $model->price_renew,
            'price_transfer' => $model->price_transfer,
            'active' => $model->active,
            'allow_register' => $model->allow_register,
            'allow_transfer' => $model->allow_transfer,
            'require_transfer_code' => (bool) $model->require_transfer_code,
            'min_years' => $model->min_years,
            'periods' => $this->getTldPeriodsArray($model),
        ];

        if ($identity instanceof \Model_Admin) {
            $tldRegistrar = $this->di['db']->load('TldRegistrar', $model->tld_registrar_id);

            $result['registrar'] = [
                'id' => $model->tld_registrar_id,
                'title' => $tldRegistrar instanceof \Model_TldRegistrar ? $tldRegistrar->name : null,
            ];
        }

        return $result;
    }

    /**
     * @return \Model_Tld|null
     */
    public function tldFindOneByTld($tld)
    {
        $normalizedTld = $this->normalizeTld($tld);
        $model = $this->di['db']->findOne('Tld', 'tld = ? ORDER by id ASC', [$normalizedTld]);
        if (!$model instanceof \Model_Tld) {
            $model = $this->di['db']->findOne('Tld', 'tld = ? ORDER by id ASC', [ltrim($normalizedTld, '.')]);
        }

        if (!$model instanceof \Model_Tld) {
            // Compatibility fallback for older rows containing whitespace,
            // mixed case, or a trailing dot.
            $model = $this->di['db']->findOne(
                'Tld',
                "LOWER(TRIM(TRAILING '.' FROM TRIM(tld))) IN (?, ?) ORDER by id ASC",
                [$normalizedTld, ltrim($normalizedTld, '.')],
            );
        }

        if ($model instanceof \Model_Tld) {
            // Keep legacy rows usable without performing an unexpected
            // database write during a read.
            $model->tld = $normalizedTld;
        }

        return $model;
    }

    /**
     * Convert a TLD or public suffix to the representation used throughout
     * FOSSBilling and registrar adapters.
     */
    public function normalizeTld(string $tld): string
    {
        $tld = trim($tld);
        $tld = trim($tld, '.');
        if ($tld === '') {
            throw new \FOSSBilling\InformationException('TLD is invalid.');
        }

        $asciiTld = idn_to_ascii($tld, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($asciiTld === false || strlen($asciiTld) > 253) {
            throw new \FOSSBilling\InformationException('TLD is invalid.');
        }

        foreach (explode('.', strtolower($asciiTld)) as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
                throw new \FOSSBilling\InformationException('TLD is invalid.');
            }
        }

        return '.' . strtolower($asciiTld);
    }

    public function tldFindOneById($id)
    {
        $model = $this->di['db']->findOne('Tld', 'id = :id ORDER by id ASC', [':id' => $id]);
        if ($model instanceof \Model_Tld) {
            try {
                $model->tld = $this->normalizeTld($model->tld);
            } catch (\FOSSBilling\InformationException) {
                // Keep malformed legacy rows accessible to administrators.
            }
        }

        return $model;
    }

    public function registrarGetSearchQuery($data): array
    {
        $query = 'SELECT * FROM tld_registrar ORDER BY name ASC';
        $bindings = [];

        return [$query, $bindings];
    }

    /**
     * @return mixed[][]|string[]
     */
    public function registrarGetAvailable(): array
    {
        $query = "SELECT 'registrar', 'name' FROM tld_registrar GROUP BY registrar";

        $exists = $this->di['db']->getAssoc($query);

        $adapters = [];

        $finder = new Finder();
        $finder->files()->in(Path::join(PATH_LIBRARY, 'Registrar', 'Adapter'))->name('*.php')->depth('== 0');
        foreach ($finder as $file) {
            $adapter = $file->getFilenameWithoutExtension();
            if (!array_key_exists($adapter, $exists)) {
                $adapters[] = $adapter;
            }
        }

        return $adapters;
    }

    public function registrarGetPairs()
    {
        $query = 'SELECT tr.id, tr.name FROM tld_registrar tr ORDER BY tr.id DESC';

        return $this->di['db']->getAssoc($query);
    }

    public function registrarGetActiveRegistrar()
    {
        return $this->di['db']->findOne('TldRegistrar', 'config IS NOT NULL LIMIT 1');
    }

    public function registrarGetConfiguration(\Model_TldRegistrar $model): array
    {
        $config = json_decode($model->config ?? '', true) ?? [];

        return SecretConfig::decryptMarkedValues($config, $this->di['crypt']);
    }

    public function registrarGetRegistrarAdapterConfig(\Model_TldRegistrar $model)
    {
        $class = $this->registrarGetRegistrarAdapterClassName($model);

        return call_user_func([$class, 'getConfig']);
    }

    private function registrarGetRegistrarAdapterClassName(\Model_TldRegistrar $model): string
    {
        $file = Path::join(PATH_LIBRARY, 'Registrar', 'Adapter', "{$model->registrar}.php");
        if (!$this->filesystem->exists($file)) {
            throw new \FOSSBilling\InformationException('Domain registrar :adapter was not found', [':adapter' => $model->registrar]);
        }

        $class = sprintf('Registrar_Adapter_%s', $model->registrar);
        if (!class_exists($class)) {
            require_once $file;
        }

        if (!class_exists($class)) {
            throw new \FOSSBilling\InformationException('Registrar :adapter was not found', [':adapter' => $class]);
        }

        return $class;
    }

    public function registrarGetRegistrarAdapter(\Model_TldRegistrar $r, ?\Model_ClientOrder $order = null)
    {
        $config = $this->registrarGetConfiguration($r);
        $class = $this->registrarGetRegistrarAdapterClassName($r);
        $registrar = new $class($config);
        if (!$registrar instanceof \Registrar_AdapterAbstract) {
            throw new \FOSSBilling\Exception('Registrar adapter :adapter should extend Registrar_AdapterAbstract', [':adapter' => $class]);
        }

        $registrar->setLog($this->di['logger']);

        if ($order) {
            $registrar->setOrder($order);
        }

        if (isset($r->test_mode) && $r->test_mode) {
            $registrar->enableTestMode();
        }

        return $registrar;
    }

    public function registrarValidateConfiguration(\Model_TldRegistrar $model): void
    {
        $configuration = $this->registrarGetConfiguration($model);
        $adapterConfiguration = $this->registrarGetRegistrarAdapterConfig($model);

        foreach ($adapterConfiguration['form'] ?? [] as $field => $element) {
            $options = $element[1] ?? [];
            $required = isset($options['required']) && $options['required'] !== false && $options['required'] !== 'false';

            if (isset($options['required_when']) && is_array($options['required_when'])) {
                $required = true;
                foreach ($options['required_when'] as $modelField => $expectedValue) {
                    if ($model->{$modelField} != $expectedValue) {
                        $required = false;

                        break;
                    }
                }
            }

            $value = $configuration[$field] ?? null;
            if ($required && ($value === null || $value === '' || $value === [])) {
                throw new \FOSSBilling\InformationException('Registrar :registrar is missing required configuration: :field', [':registrar' => $model->name ?: $model->registrar, ':field' => $options['label'] ?? $field]);
            }
        }
    }

    public function registrarCreate($code): bool
    {
        $model = $this->di['db']->dispense('TldRegistrar');
        $model->name = $code;
        $model->registrar = $code;
        $model->test_mode = 0;

        $this->di['db']->store($model);

        $this->di['logger']->info('Installed new domain registrar %s', $code);

        return true;
    }

    public function registrarCopy(\Model_TldRegistrar $model)
    {
        $new = $this->di['db']->dispense('TldRegistrar');
        $new->name = $model->name . ' (Copy)';
        $new->registrar = $model->registrar;
        $new->test_mode = $model->test_mode;

        $id = $this->di['db']->store($new);

        $this->di['logger']->info('Copied domain registrar %s', $model->registrar);

        return $id;
    }

    public function registrarUpdate(\Model_TldRegistrar $model, $data): bool
    {
        $model->name = $data['title'] ?? $model->name;
        $model->test_mode = $data['test_mode'] ?? $model->test_mode;
        if (isset($data['config']) && is_array($data['config'])) {
            $existingConfiguration = $this->registrarGetConfiguration($model);
            $configuration = $existingConfiguration;
            $adapterConfiguration = $this->registrarGetRegistrarAdapterConfig($model);
            $secretFields = $this->resolveRegistrarSecretFields($model, $adapterConfiguration);
            foreach ($data['config'] as $key => $value) {
                $configuration[$key] = in_array($key, $secretFields, true)
                    ? $this->normalizeRegistrarSecretValue($key, $value, $existingConfiguration[$key] ?? null, $model)
                    : $value;
            }

            foreach ($adapterConfiguration['form'] ?? [] as $field => $element) {
                $options = $element[1] ?? [];
                if (!array_key_exists($field, $configuration) && array_key_exists('default', $options)) {
                    $configuration[$field] = $options['default'];
                }
            }

            $model->config = json_encode(SecretConfig::encryptSecretFields($configuration, $secretFields, $this->di['crypt']), JSON_THROW_ON_ERROR);
            $this->registrarValidateConfiguration($model);
        }

        $this->di['db']->store($model);

        $this->di['logger']->info('Updated domain registrar %s configuration', $model->registrar);

        return true;
    }

    /**
     * Returns the value to store for a secret registrar config field. Blank,
     * whitespace-only or {@see REGISTRAR_CREDENTIAL_KEEP_SENTINEL} inputs preserve
     * the existing value; everything else replaces it. A successful rotation is
     * logged (the value itself is never logged).
     */
    private function normalizeRegistrarSecretValue(string $field, mixed $incoming, mixed $existing, \Model_TldRegistrar $model): mixed
    {
        if ($incoming === null || !is_scalar($incoming)) {
            return $existing;
        }

        $incoming = (string) $incoming;

        if (trim($incoming) === '' || $incoming === self::REGISTRAR_CREDENTIAL_KEEP_SENTINEL) {
            return $existing;
        }

        if ($incoming !== $existing) {
            $adminId = $this->di['loggedin_admin']->id ?? 'unknown';
            $this->di['logger']->info('Rotated {field} for domain registrar {registrar_id} by admin {admin_id}', ['field' => $field, 'registrar_id' => (string) $model->id, 'admin_id' => (string) $adminId]);
        }

        return $incoming;
    }

    public function registrarRm(\Model_TldRegistrar $model): bool
    {
        $domains = $this->di['db']->find('ServiceDomain', 'tld_registrar_id = :registrar_id', [':registrar_id' => $model->id]);
        $count = \FOSSBilling\Tools::safeCount($domains);

        if ($count > 0) {
            throw new \FOSSBilling\InformationException('Registrar is used by :count: domains', [':count:' => $count], 707);
        }

        $tlds = $this->di['db']->find('Tld', 'tld_registrar_id = :registrar_id', [':registrar_id' => $model->id]);
        $count = \FOSSBilling\Tools::safeCount($tlds);

        if ($count > 0) {
            throw new \FOSSBilling\InformationException('Registrar is used by :count: TLDs', [':count:' => $count], 707);
        }

        $name = $model->name;

        $this->di['db']->trash($model);

        $this->di['logger']->info('Removed domain registrar %s', $name);

        return true;
    }

    public function registrarToApiArray(\Model_TldRegistrar $model): array
    {
        $c = $this->registrarGetRegistrarAdapterConfig($model);

        $config = $this->registrarGetConfiguration($model);
        $secretFields = $this->resolveRegistrarSecretFields($model, $c);
        foreach ($secretFields as $field) {
            $value = $config[$field] ?? null;
            $config[$field] = null;
            $config[$field . '_set'] = $value !== null && $value !== '';
        }

        return [
            'id' => $model->id,
            'title' => $model->name,
            'label' => $c['label'],
            'config' => $config,
            'secret_fields' => $secretFields,
            'form' => $c['form'],
            'test_mode' => $model->test_mode,
        ];
    }

    /**
     * Config field names for this registrar's adapter whose stored values are
     * encrypted at rest. Public for the install-time data migration; runtime
     * callers that already resolved the adapter config should keep using
     * {@see resolveRegistrarSecretFields()} directly.
     *
     * @return string[]
     */
    public function registrarGetSecretFields(\Model_TldRegistrar $model): array
    {
        try {
            $adapterConfiguration = $this->registrarGetRegistrarAdapterConfig($model);
        } catch (\Throwable) {
            return [];
        }

        return $this->resolveRegistrarSecretFields($model, $adapterConfiguration);
    }

    /**
     * Config field names for this registrar's adapter whose stored values must
     * be hidden in the API and admin UI: the adapter's own declared secrets
     * plus any form field marked `'secret' => true`. Takes the already-resolved
     * {@see registrarGetRegistrarAdapterConfig()} output so callers that need
     * it anyway don't fetch it twice.
     *
     * @return string[]
     */
    private function resolveRegistrarSecretFields(\Model_TldRegistrar $model, array $adapterConfiguration): array
    {
        $secrets = [];

        try {
            $class = $this->registrarGetRegistrarAdapterClassName($model);
            if (is_callable($class . '::getSecretFields')) {
                $declared = $class::getSecretFields();
                $secrets = array_merge($secrets, $declared);
            }
        } catch (\Throwable) {
            // Registrar adapter could not be resolved; fall back to the form's own 'secret' flags below.
        }

        $form = $adapterConfiguration['form'] ?? [];
        if (is_array($form)) {
            foreach ($form as $name => $element) {
                $options = $element[1] ?? [];
                if (!empty($options['secret'])) {
                    $secrets[] = (string) $name;
                }
            }
        }

        return array_values(array_unique($secrets));
    }

    public function updateDomain(\Model_ServiceDomain $s, $data): bool
    {
        $s->ns1 = $data['ns1'] ?? $s->ns1;
        $s->ns2 = $data['ns2'] ?? $s->ns2;
        $s->ns3 = $data['ns3'] ?? $s->ns3;
        $s->ns4 = $data['ns4'] ?? $s->ns4;

        $s->period = (int) ($data['period'] ?? $s->period);
        $s->privacy = (bool) ($data['privacy'] ?? $s->privacy);
        $s->locked = (bool) ($data['locked'] ?? $s->locked);
        $s->transfer_code = $data['transfer_code'] ?? $s->transfer_code;
        $s->updated_at = date('Y-m-d H:i:s');

        $this->di['db']->store($s);

        $this->di['logger']->info('Updated domain #%s without sending actions to server', $s->id);

        return true;
    }

    private function formatRegistrarTimestamp(mixed $timestamp): ?string
    {
        if (!is_numeric($timestamp) || (int) $timestamp <= 0) {
            return null;
        }

        return date('Y-m-d H:i:s', (int) $timestamp);
    }
}
