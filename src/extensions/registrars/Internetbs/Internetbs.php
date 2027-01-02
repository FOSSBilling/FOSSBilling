<?php

declare(strict_types=1);

namespace FOSSBilling\Extension\Registrar\Internetbs;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

class Internetbs extends \FOSSBilling\Core\Extension\Contract\Registrar\AdapterAbstract
{
    public $config = [
        'apikey' => null,
        'password' => null,
    ];

    public function __construct($options)
    {
        if (isset($options['apikey']) && !empty($options['apikey'])) {
            $this->config['apikey'] = $options['apikey'];
            unset($options['apikey']);
        } else {
            throw new \FOSSBilling\Core\Extension\Contract\Registrar\Exception('The ":domain_registrar" domain registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Internetbs', ':missing' => 'Internetbs API key'], 3001);
        }

        if (isset($options['password']) && !empty($options['password'])) {
            $this->config['password'] = $options['password'];
            unset($options['password']);
        } else {
            throw new \FOSSBilling\Core\Extension\Contract\Registrar\Exception('The ":domain_registrar" domain registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'Internetbs', ':missing' => 'Internetbs API password'], 3001);
        }
    }

    public static function getConfig(): array
    {
        return [
            'label' => 'Manages domains on Internetbs via API',
            'form' => [
                'apikey' => ['password', [
                    'label' => 'Internetbs API Key',
                    'description' => 'Internetbs API Key',
                    'secret' => true,
                ],
                ],
                'password' => ['password', [
                    'label' => 'Internetbs API Password',
                    'description' => 'Internetbs API Password',
                    'secret' => true,
                ],
                ],
            ],
        ];
    }

    public function isDomainAvailable(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process('/Domain/Check', $params);

        return $result['status'] == 'AVAILABLE';
    }

    public function isDomaincanBeTransferred(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process('/Domain/Check', $params);

        // return true if status is UNAVAILABLE
        // For not supported TLDs, the status will be 'FAILURE'
        return $result['status'] == 'UNAVAILABLE';
    }

    public function modifyNs(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $nsList = [];
        $nsList[] = $domain->getNs1();
        $nsList[] = $domain->getNs2();
        $nsList[] = $domain->getNs3();
        $nsList[] = $domain->getNs4();

        $params['ns_list'] = implode(',', $nsList);

        $result = $this->_process('/Domain/Update', $params);

        return $result['status'] == 'SUCCESS';
    }

    public function modifyContact(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $c = $domain->getContactRegistrar();

        $params = [
            'domain' => $domain->getName(),
        ];

        // Set contact data
        foreach (['Registrant', 'Admin', 'Technical', 'Billing'] as $contactType) {
            $params[$contactType . '_Organization'] = $c->getCompany();
            $params[$contactType . '_FirstName'] = $c->getFirstName();
            $params[$contactType . '_LastName'] = $c->getLastName();
            $params[$contactType . '_Email'] = $c->getEmail();
            $params[$contactType . '_PhoneNumber'] = '+' . $c->getTelCc() . '.' . \FOSSBilling\Core\Validation\PhoneValidator::validatePhoneNumber((string) $c->getTel());
            $params[$contactType . '_Street'] = $c->getAddress1();
            $params[$contactType . '_Street2'] = $c->getAddress2();
            $params[$contactType . '_Street3'] = $c->getAddress3();
            $params[$contactType . '_City'] = $c->getCity();
            $params[$contactType . '_CountryCode'] = $c->getCountry();
            $params[$contactType . '_PostalCode'] = $c->getZip();
            $params[$contactType . '_Language'] = 'en';
        }

        $result = $this->_process('/Domain/Update', $params);

        return $result['status'] == 'SUCCESS';
    }

    public function transferDomain(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $c = $domain->getContactRegistrar();

        $params = [
            'domain' => $domain->getName(),
        ];

        // Set contact data
        foreach (['Registrant', 'Admin', 'Technical', 'Billing'] as $contactType) {
            $params[$contactType . '_Organization'] = $c->getCompany();
            $params[$contactType . '_FirstName'] = $c->getFirstName();
            $params[$contactType . '_LastName'] = $c->getLastName();
            $params[$contactType . '_Email'] = $c->getEmail();
            $params[$contactType . '_PhoneNumber'] = '+' . $c->getTelCc() . '.' . \FOSSBilling\Core\Validation\PhoneValidator::validatePhoneNumber((string) $c->getTel());
            $params[$contactType . '_Street'] = $c->getAddress1();
            $params[$contactType . '_Street2'] = $c->getAddress2();
            $params[$contactType . '_Street3'] = $c->getAddress3();
            $params[$contactType . '_City'] = $c->getCity();
            $params[$contactType . '_CountryCode'] = $c->getCountry();
            $params[$contactType . '_PostalCode'] = $c->getZip();
            $params[$contactType . '_Language'] = 'en';
        }

        $params['transferauthinfo'] = $domain->getEpp();

        $result = $this->_process('/Domain/Transfer/Initiate', $params);

        return $result['status'] == 'SUCCESS';
    }

    public function getDomainDetails(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain)
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process('/Domain/Info', $params);

        if ($result['status'] == 'SUCCESS') {
            return $this->_createDomainObj($result, $domain);
        }
        $placeholders = [':action:' => __trans('get domain details'), ':type:' => 'Internetbs'];

        throw new \FOSSBilling\Core\Extension\Contract\Registrar\Exception('Failed to :action: with the :type: registrar, check the error logs for further details', $placeholders);
    }

    public function deleteDomain(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): never
    {
        throw new \FOSSBilling\Core\Extension\Contract\Registrar\Exception(':type: does not support :action:', [':type:' => 'Internet.bs', ':action:' => __trans('deleting domains')]);
    }

    public function registerDomain(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $c = $domain->getContactRegistrar();

        $params = [
            'domain' => $domain->getName(),
            'period' => $domain->getRegistrationPeriod() . 'Y',
        ];

        // Add nameservers
        $nsList = [];
        $nsList[] = $domain->getNs1();
        $nsList[] = $domain->getNs2();
        if ($domain->getNs3()) {
            $nsList[] = $domain->getNs3();
        }
        if ($domain->getNs4()) {
            $nsList[] = $domain->getNs4();
        }
        $params['ns_list'] = implode(',', $nsList);

        // Set contact data
        foreach (['Registrant', 'Admin', 'Technical', 'Billing'] as $contactType) {
            $params[$contactType . '_Organization'] = $c->getCompany();
            $params[$contactType . '_FirstName'] = $c->getFirstName();
            $params[$contactType . '_LastName'] = $c->getLastName();
            $params[$contactType . '_Email'] = $c->getEmail();
            $params[$contactType . '_PhoneNumber'] = '+' . $c->getTelCc() . '.' . \FOSSBilling\Core\Validation\PhoneValidator::validatePhoneNumber((string) $c->getTel());
            $params[$contactType . '_Street'] = $c->getAddress1();
            $params[$contactType . '_Street2'] = $c->getAddress2();
            $params[$contactType . '_Street3'] = $c->getAddress3();
            $params[$contactType . '_City'] = $c->getCity();
            $params[$contactType . '_CountryCode'] = $c->getCountry();
            $params[$contactType . '_PostalCode'] = $c->getZip();
            $params[$contactType . '_Language'] = 'en';
        }

        if ($domain->getTld() == '.asia') {
            $params['Registrant_DotAsiaCedLocality'] = $c->getCountry();
            $params['Registrant_DotAsiaCedEntity'] = 'naturalPerson';
            $params['Registrant_DotAsiaCedIdForm'] = 'passport';
        }

        if ($domain->getTld() == '.fr' || $domain->getTld() == '.re') {
            $tm = random_int(100_000_000, 999_999_999);
            $params['registrant_dotFRContactEntityType'] = 'OTHER';
            $params['admin_dotFRContactEntityType'] = 'OTHER';
            $params['registrant_dotFRContactEntityName'] = $c->getName();
            $params['admin_dotFRContactEntityName'] = $c->getName();
            $params['registrant_dotFROtherContactEntity'] = $c->getName();
            $params['admin_dotFROtherContactEntity'] = $c->getName();
            $params['registrant_dotFRContactEntityTrademark'] = $tm;
            $params['admin_dotFRContactEntityTrademark'] = $tm;
        }

        if ($domain->getTld() == '.it') {
            $params['Registrant_dotitEntityType'] = 1;
            $params['Registrant_dotitNationality'] = $c->getCountry();
            $params['Registrant_dotitRegCode'] = $c->getDocumentNr();
            $params['Registrant_dotitHideWhois'] = ($domain->getPrivacyEnabled() ? 'YES' : 'NO');
            $params['Registrant_dotitProvince'] = $c->getState();
            for ($i = 1; $i < 5; ++$i) {
                $params['Registrant_dotItTerm' . $i] = 'YES';
            }
            $params['Registrant_clientIp'] = '1.1.1.1';
            $params['Admin_dotitProvince'] = $c->getState();
            $params['Technical_dotitProvince'] = $c->getState();
        }

        if ($domain->getTld() == '.us') {
            $params['Registrant_usPurpose'] = 'P3';
            $params['Registrant_usNexusCategory'] = 'C11';
        }

        $result = $this->_process('/Domain/Create', $params);

        return ($result['product_0_status'] == 'PENDING')
               || ($result['product_0_status'] == 'SUCCESS');
    }

    public function renewDomain(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process('/Domain/Renew', $params);

        return $result['product_0_status'] == 'SUCCESS';
    }

    public function enablePrivacyProtection(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $cmd = '/Domain/PrivateWhois/Enable';

        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    public function disablePrivacyProtection(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $cmd = '/Domain/PrivateWhois/Disable';

        $params = [
            'domain' => $domain->getName(),
        ];

        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    public function getEpp(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain)
    {
        $d = $this->getDomainDetails($domain);

        return $d->getEpp();
    }

    public function lock(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $cmd = '/Domain/RegistrarLock/Enable';
        $params = [
            'domain' => $domain->getName(),
        ];
        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    public function unlock(\FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain): bool
    {
        $cmd = '/Domain/RegistrarLock/Disable';
        $params = [
            'domain' => $domain->getName(),
        ];
        $result = $this->_process($cmd, $params);

        return $result['status'] == 'SUCCESS';
    }

    /**
     * Runs an api command and returns parsed data.
     *
     * @param string $command
     *
     * @return array
     */
    private function _process($command, $params)
    {
        // Set authentication params
        $params['apikey'] = $this->config['apikey'];
        $params['password'] = $this->config['password'];

        $client = $this->getHttpClient();

        try {
            $response = $client->request('POST', $this->_getApiUrl() . $command, [
                'body' => $params,
            ]);
            $data = $response->getContent();
        } catch (ExceptionInterface $error) {
            $this->getLog()->error('HttpClientException: ' . $this->redactSecrets($error->getMessage()));
            $placeholders = [':action:' => $command, ':type:' => 'Internetbs'];

            throw new \FOSSBilling\Core\Extension\Contract\Registrar\Exception('Failed to :action: with the :type: registrar, check the error logs for further details', $placeholders);
        }

        return $this->_parseResult($data);
    }

    /**
     * Parses data returned by request.
     *
     * @param string $data
     */
    private function _parseResult($data): array
    {
        $lines = explode("\n", $data);
        $result = [];

        foreach ($lines as $line) {
            [$varName, $value] = explode('=', $line);
            $result[strtolower(trim($varName))] = trim($value);
        }

        if (array_key_exists('status', $result)
            && ($result['status'] == 'FAILURE')) {
            throw new \FOSSBilling\Core\Extension\Contract\Registrar\Exception($result['message']);
        }

        if ($this->isTestEnv()) {
            $this->getLog()->debug('Internet.bs response received.', ['status' => $result['status'] ?? null]);
        }

        return $result;
    }

    public function isTestEnv()
    {
        return $this->_testMode;
    }

    /**
     * Api URL.
     */
    private function _getApiUrl(): string
    {
        if ($this->isTestEnv()) {
            return 'https://testapi.internet.bs';
        }

        return 'https://api.internet.bs';
    }

    /**
     * Creates domain object from received data array.
     *
     * @return \FOSSBilling\Core\Extension\Contract\Registrar\Domain
     */
    private function _createDomainObj($result, \FOSSBilling\Core\Extension\Contract\Registrar\Domain $domain)
    {
        $type = 'contacts_registrant_';
        $tel = explode('.', (string) ($result[$type . 'phonenumber'] ?? ''), 2);
        $name = '';

        // domain specific
        if (array_key_exists($type . 'firstname', $result)) {
            $name = $result[$type . 'firstname'];
        }
        if (array_key_exists($type . 'lastname', $result)) {
            $name .= ' ' . $result[$type . 'lastname'];
        }

        if (!array_key_exists($type . 'organization', $result)) {
            $result[$type . 'organization'] = '';
        }
        if ($domain->getTld(false) == 'fr') {
            $name = $result[$type . 'dotfrcontactentityname'] ?? $name;
        }
        if ($domain->getTld() == 'it') {
            $result['transferauthinfo'] = '';
        }

        $c = new \FOSSBilling\Core\Extension\Contract\Registrar\Domain\Contact();
        $c->setName($name)
          ->setEmail($result[$type . 'email'] ?? '')
          ->setCompany($result[$type . 'organization'])
          ->setTel($tel[1] ?? '')
          ->setTelCc($tel[0])
          ->setAddress1($result[$type . 'street'] ?? '')
          ->setAddress2($result[$type . 'street2'] ?? '')
          ->setAddress3($result[$type . 'street3'] ?? '')
          ->setCity($result[$type . 'city'] ?? '')
          ->setCountry($result[$type . 'country'] ?? '')
          ->setZip($result[$type . 'postalcode'] ?? '');

        if (isset($result['nameserver_0'])) {
            $domain->setNs1($result['nameserver_0']);
        }

        if (isset($result['nameserver_1'])) {
            $domain->setNs2($result['nameserver_1']);
        }

        if (isset($result['nameserver_2'])) {
            $domain->setNs3($result['nameserver_2']);
        }

        if (isset($result['nameserver_3'])) {
            $domain->setNs4($result['nameserver_3']);
        }

        $privacy = 0;
        if (array_key_exists('privatewhois', $result)) {
            $privacy = ($result['privatewhois'] == 'FULL')
                        || ($result['privatewhois'] == 'PARTIAL');
        }

        $expirationTime = isset($result['expirationdate']) ? strtotime((string) $result['expirationdate']) : false;

        $domain->setExpirationTime($expirationTime === false ? null : $expirationTime);
        $domain->setPrivacyEnabled($privacy);
        $domain->setEpp($result['transferauthinfo'] ?? '');
        $domain->setContactRegistrar($c);

        return $domain;
    }
}
