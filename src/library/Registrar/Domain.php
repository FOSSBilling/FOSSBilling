<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */
class Registrar_Domain implements Stringable
{
    private $_tld;
    private $_sld;
    private $_registered_at;
    private $_expires_at;
    private ?int $_period = null;
    private $_epp;
    private ?bool $_privacy = null;
    private ?bool $_locked = null;
    private $_ns1;
    private $_ns2;
    private $_ns3;
    private $_ns4;

    private ?Registrar_Domain_Contact $_contact_registrar = null;

    private ?Registrar_Domain_Contact $_contact_admin = null;

    private ?Registrar_Domain_Contact $_contact_tech = null;

    private ?Registrar_Domain_Contact $_contact_billing = null;

    private array $additionalFields = [];

    public function setAdditionalFields(array $fields): void
    {
        $this->additionalFields = $fields;
    }

    public function getAdditionalFields(): array
    {
        return $this->additionalFields;
    }

    public function setRegistrationPeriod($years)
    {
        $this->_period = (int) $years;

        return $this;
    }

    public function getRegistrationPeriod(): ?int
    {
        return $this->_period;
    }

    public function getName(): string
    {
        return $this->_sld . $this->_tld;
    }

    public function setExpirationTime($param)
    {
        $this->_expires_at = $param;

        return $this;
    }

    public function getExpirationTime()
    {
        return $this->_expires_at;
    }

    public function setRegistrationTime($param)
    {
        $this->_registered_at = $param;

        return $this;
    }

    public function getRegistrationTime()
    {
        return $this->_registered_at;
    }

    public function setContactRegistrar(Registrar_Domain_Contact $c)
    {
        $this->_contact_registrar = $c;

        return $this;
    }

    public function getContactRegistrar(): ?Registrar_Domain_Contact
    {
        return $this->_contact_registrar;
    }

    public function setContactAdmin(Registrar_Domain_Contact $c)
    {
        $this->_contact_admin = $c;

        return $this;
    }

    public function getContactAdmin(): ?Registrar_Domain_Contact
    {
        return $this->_contact_admin;
    }

    public function setContactTech(Registrar_Domain_Contact $c)
    {
        $this->_contact_tech = $c;

        return $this;
    }

    public function getContactTech(): ?Registrar_Domain_Contact
    {
        return $this->_contact_tech;
    }

    public function setContactBilling(Registrar_Domain_Contact $c)
    {
        $this->_contact_billing = $c;

        return $this;
    }

    public function getContactBilling(): ?Registrar_Domain_Contact
    {
        return $this->_contact_billing;
    }

    public function setEpp($param)
    {
        $this->_epp = $param;

        return $this;
    }

    public function getEpp()
    {
        return $this->_epp;
    }

    /**
     * Adapters report boolean flags as bool, int (0/1) or string
     * ('true'/'false'). Normalize to ?bool so strict-typed consumers
     * never receive int/string; unrecognized values become null and
     * are skipped by callers. A plain (bool) cast would turn the
     * string 'false' into true, and filter_var alone maps null and
     * '' to false, so those are handled first. Strings are trimmed
     * so padded values like ' false ' still normalize correctly.
     */
    private static function normalizeBool(mixed $param): ?bool
    {
        if ($param === null) {
            return null;
        }

        if (is_string($param)) {
            $param = trim($param);

            if ($param === '') {
                return null;
            }
        }

        return filter_var($param, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    public function setPrivacyEnabled($param)
    {
        $this->_privacy = self::normalizeBool($param);

        return $this;
    }

    public function getPrivacyEnabled(): ?bool
    {
        return $this->_privacy;
    }

    public function setTld($param)
    {
        $this->_tld = $param;

        return $this;
    }

    public function getTld($with_dot = true)
    {
        if ($with_dot === false && $this->_tld[0] == '.') {
            return ltrim((string) $this->_tld, '.');
        }

        return $this->_tld;
    }

    public function setSld($param)
    {
        $this->_sld = $param;

        return $this;
    }

    public function getSld()
    {
        return $this->_sld;
    }

    public function setNs1($param)
    {
        $this->_ns1 = $param;

        return $this;
    }

    public function getNs1()
    {
        return $this->_ns1;
    }

    public function setNs2($param)
    {
        $this->_ns2 = $param;

        return $this;
    }

    public function getNs2()
    {
        return $this->_ns2;
    }

    public function setNs3($param)
    {
        $this->_ns3 = $param;

        return $this;
    }

    public function getNs3()
    {
        return $this->_ns3;
    }

    public function setNs4($param)
    {
        $this->_ns4 = $param;

        return $this;
    }

    public function getNs4()
    {
        return $this->_ns4;
    }

    public function setLocked($param)
    {
        $this->_locked = self::normalizeBool($param);

        return $this;
    }

    public function getLocked(): ?bool
    {
        return $this->_locked;
    }

    public function __toString(): string
    {
        $c = '';
        $c .= sprintf('Name: %s', $this->getName()) . PHP_EOL;
        $c .= sprintf('TLD: %s', $this->getTld()) . PHP_EOL;
        $c .= sprintf('SLD: %s', $this->getSld()) . PHP_EOL;

        $c .= sprintf('EPP: %s', $this->getEpp()) . PHP_EOL;
        $c .= sprintf('Registration Period: %s year(s)', $this->getRegistrationPeriod()) . PHP_EOL;

        $registered_at = ($this->getRegistrationTime()) ? date('Y-m-d', $this->getRegistrationTime()) : '-';
        $c .= sprintf('Registered At: %s', $registered_at) . PHP_EOL;

        $expires_at = ($this->getExpirationTime()) ? date('Y-m-d', $this->getExpirationTime()) : '-';
        $c .= sprintf('Expires At: %s', $expires_at) . PHP_EOL;

        $privacy = ($this->getPrivacyEnabled()) ? 'Yes' : 'No';
        $c .= sprintf('WHOIS Privacy Protection Enabled: %s', $privacy);
        $c .= PHP_EOL;
        $c .= PHP_EOL;

        $c .= sprintf('Nameserver #1: %s', $this->getNs1()) . PHP_EOL;
        $c .= sprintf('Nameserver #2: %s', $this->getNs2()) . PHP_EOL;
        $c .= sprintf('Nameserver #3: %s', $this->getNs3()) . PHP_EOL;
        $c .= sprintf('Nameserver #4: %s', $this->getNs4()) . PHP_EOL;

        if ($this->getContactRegistrar() instanceof Registrar_Domain_Contact) {
            $c .= PHP_EOL;
            $c .= PHP_EOL;
            $c .= 'Contact Registrar' . PHP_EOL;
            $c .= $this->getContactRegistrar()->__toString();
        }

        return $c;
    }
}
