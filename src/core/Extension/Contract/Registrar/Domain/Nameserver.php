<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Core\Extension\Contract\Registrar\Domain;

class Nameserver implements \Stringable
{
    private $host;
    private $ip;

    public function setHost($param)
    {
        $this->host = $param;

        return $this;
    }

    public function getHost()
    {
        return $this->host;
    }

    public function setIp($param)
    {
        $this->ip = $param;

        return $this;
    }

    public function getIp()
    {
        return $this->ip;
    }

    public function __toString(): string
    {
        $c = '';
        $c .= sprintf('Host: %s', $this->getHost()) . PHP_EOL;

        return $c . (sprintf('Ip: %s', $this->getIp()) . PHP_EOL);
    }
}
