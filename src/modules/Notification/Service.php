<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Notification;

use Box\Mod\Extension\Entity\ExtensionMeta;
use Box\Mod\Extension\Repository\ExtensionMetaRepository;
use Box\Mod\Notification\Event\AfterAdminNotificationAddEvent;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\SortOptions;

class Service implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;
    private ?ExtensionMetaRepository $extensionMetaRepository = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        $this->extensionMetaRepository = isset($this->di['em'])
            ? $this->di['em']->getRepository(ExtensionMeta::class)
            : null;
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
                'display_name' => __trans('View notifications'),
                'description' => __trans('Allows the staff member to view notifications.'),
            ],
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage notifications'),
                'description' => __trans('Allows the staff member to add and delete notifications.'),
            ],
        ];
    }

    public function getExtensionMetaRepository(): ExtensionMetaRepository
    {
        if ($this->extensionMetaRepository === null) {
            if ($this->di === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('The dependency injection container has not been set.');
            }

            $this->extensionMetaRepository = $this->di['em']->getRepository(ExtensionMeta::class);
        }

        return $this->extensionMetaRepository;
    }

    public function getSearchQueryBuilder(array $filter = []): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->getExtensionMetaRepository()
            ->createQueryBuilderForExtension('mod_notification', 'n')
            ->andWhere('n.metaKey = :metaKey')
            ->setParameter('metaKey', 'message');

        if (!empty($filter['id'])) {
            $qb->andWhere('n.id = :id')
                ->setParameter('id', (int) $filter['id']);
        }

        $search = is_string($filter['search'] ?? null) ? trim($filter['search']) : '';
        if ($search !== '') {
            $qb->andWhere('n.metaValue LIKE :search ESCAPE \'!\'')
                ->setParameter('search', SearchQueryHelper::likeContains($search));
        }

        $dateFrom = SearchQueryHelper::parseDate($filter['date_from'] ?? null, '00:00:00');
        if ($dateFrom !== null) {
            $qb->andWhere('n.createdAt >= :date_from')
                ->setParameter('date_from', $dateFrom);
        }

        $dateTo = SearchQueryHelper::parseDate($filter['date_to'] ?? null, '23:59:59');
        if ($dateTo !== null) {
            $qb->andWhere('n.createdAt <= :date_to')
                ->setParameter('date_to', $dateTo);
        }

        $sort = SortOptions::fromArray($filter, [
            'id' => 'n.id',
            'created_at' => 'n.createdAt',
            'updated_at' => 'n.updatedAt',
        ]);
        if ($sort->isSorted()) {
            $qb->orderBy($sort->expression, $sort->direction);
            if ($sort->expression !== 'n.id') {
                $qb->addOrderBy('n.id', $sort->direction);
            }
        } else {
            $qb->orderBy('n.id', \SortDirection::Descending);
        }

        return $qb;
    }

    public function toApiArray(ExtensionMeta $row): array
    {
        return $row->toApiArray();
    }

    public function get(int $id): ExtensionMeta
    {
        $meta = $this->getExtensionMetaRepository()->findOneByExtensionAndId('mod_notification', $id);
        if (!$meta instanceof ExtensionMeta || $meta->getMetaKey() !== 'message') {
            throw new \FOSSBilling\Core\Exception\InformationException('Notification message was not found');
        }

        return $meta;
    }

    public function create(string $message): int
    {
        $meta = (new ExtensionMeta())
            ->setExtension('mod_notification')
            ->setRelType('staff')
            ->setRelId('1')
            ->setMetaKey('message')
            ->setMetaValue($message);

        $this->di['em']->persist($meta);
        $this->di['em']->flush();

        $id = $meta->getId();
        if ($id === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('Failed to create notification message: missing ID after persistence.');
        }
        $this->di['event_dispatcher']->dispatch(new AfterAdminNotificationAddEvent($id));

        return $id;
    }

    public function delete(int $id): bool
    {
        $meta = $this->get($id);
        $this->di['em']->remove($meta);
        $this->di['em']->flush();

        return true;
    }

    public function deleteAll(): bool
    {
        $this->getExtensionMetaRepository()->deleteByExtensionAndScope('mod_notification', 'message');

        return true;
    }
}
