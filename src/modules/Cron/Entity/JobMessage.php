<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Cron\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use FOSSBilling\Core\Jobs\JobQueue;

/** Schema mapping for the Doctrine Messenger transport, which owns all access to these rows. */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: JobQueue::TABLE)]
#[ORM\Index(columns: ['queue_name', 'available_at', 'delivered_at', 'id'])]
final class JobMessage
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    public ?int $id = null;

    #[ORM\Column(type: Types::TEXT)]
    public string $body;

    #[ORM\Column(type: Types::TEXT)]
    public string $headers;

    #[ORM\Column(name: 'queue_name', length: 190)]
    public string $queueName;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'available_at', type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $availableAt;

    #[ORM\Column(name: 'delivered_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $deliveredAt = null;
}
