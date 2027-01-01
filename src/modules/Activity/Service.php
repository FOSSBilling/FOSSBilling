<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Activity;

use Box\Mod\Activity\Entity\ActivityAdminHistory;
use Box\Mod\Activity\Entity\ActivityClientHistory;
use Box\Mod\Activity\Entity\ActivitySystem;
use Box\Mod\Activity\Repository\ActivityClientHistoryRepository;
use Box\Mod\Activity\Repository\ActivitySystemRepository;
use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Event\AfterClientLoginEvent;
use Box\Mod\Cron\Event\BeforeAdminCronRunEvent;
use Box\Mod\Staff\Event\AfterAdminLoginEvent;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\Enums\ExtensionType;
use FOSSBilling\Core\SortOptions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class Service implements InjectionAwareInterface
{
    // Sized to stay within every supported driver's bound-parameter ceiling: the
    // batched DELETE expands to one placeholder per id, and SQLite before 3.32
    // allows only 999 host parameters per statement.
    public const int RETENTION_BATCH_SIZE = 500;
    private const int RETENTION_TIME_BUDGET_SECONDS = 15;

    /**
     * @var list<string>
     */
    private const array RETENTION_TABLES = [
        'activity_admin_history',
        'activity_client_history',
        'activity_system',
        'activity_client_email',
    ];

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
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
                'display_name' => __trans('View activity log'),
                'description' => __trans('Allows the staff member to view the activity log.'),
            ],
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Log activity'),
                'description' => __trans('Allows the staff member to add entries to the activity log and email log.'),
            ],
            'manage_settings' => [],
        ];
    }

    private function getConnection(): Connection
    {
        return $this->di['em']->getConnection();
    }

    public function logEvent($data): void
    {
        $extensionService = $this->di['mod_service']('extension');
        $ip = $extensionService->isExtensionActive(ExtensionType::Module->value, 'demo')
            ? null
            : $this->di['request']->getClientIp();

        $activity = (new ActivitySystem())
            ->setClientId(isset($data['client_id']) ? (int) $data['client_id'] : null)
            ->setAdminId(isset($data['admin_id']) ? (int) $data['admin_id'] : null)
            ->setPriority(isset($data['priority']) ? (int) $data['priority'] : null)
            ->setMessage((string) $data['message'])
            ->setIp($ip);

        $this->di['em']->persist($activity);
        $this->di['em']->flush();
    }

    #[AsEventListener]
    public function recordClientLogin(AfterClientLoginEvent $event): void
    {
        $extensionService = $this->di['mod_service']('extension');
        $ip = $extensionService->isExtensionActive(ExtensionType::Module->value, 'demo') ? null : $event->ip;

        $history = (new ActivityClientHistory())
            ->setClientId($event->clientId)
            ->setIp($ip);

        $this->di['em']->persist($history);
        $this->di['em']->flush();
    }

    #[AsEventListener]
    public function recordAdminLogin(AfterAdminLoginEvent $event): void
    {
        $extensionService = $this->di['mod_service']('extension');
        $ip = $extensionService->isExtensionActive(ExtensionType::Module->value, 'demo') ? null : $event->ip;

        $history = (new ActivityAdminHistory())
            ->setAdminId($event->adminId)
            ->setIp($ip);

        $this->di['em']->persist($history);
        $this->di['em']->flush();
    }

    #[AsEventListener]
    public function cleanupOldActivity(BeforeAdminCronRunEvent $event): void
    {
        $config = $this->di['mod_service']('extension')->getConfig('mod_activity');

        $retention = intval($config['max_age'] ?? 90);
        $emailRetention = intval($config['email_max_age'] ?? 0);

        if ($retention === 0 && $emailRetention === 0) {
            return;
        }

        $ageInSeconds = $retention * 86_400;
        $emailAgeInSeconds = $emailRetention * 86_400;
        // One budget for the whole sweep: this listener runs before the cron task
        // loop, so per-table budgets could delay later tasks by up to ~60s.
        // Anything not purged in time is picked up on the next run.
        $deadline = microtime(true) + self::RETENTION_TIME_BUDGET_SECONDS;

        try {
            if ($retention !== 0) {
                $createdAt = date('Y-m-d H:i:s', time() - $ageInSeconds);
                $this->purgeOlderThan('activity_admin_history', $createdAt, $deadline);
                $this->purgeOlderThan('activity_client_history', $createdAt, $deadline);
                $this->purgeOlderThan('activity_system', $createdAt, $deadline);
            }

            if ($emailRetention !== 0) {
                $this->purgeOlderThan('activity_client_email', date('Y-m-d H:i:s', time() - $emailAgeInSeconds), $deadline);
            }
        } catch (\Exception $e) {
            $this->di['logger']->error($e->getMessage());
        }
    }

    /**
     * Delete rows older than the cutoff in bounded batches, so a large backlog (a long-lived install, or
     * retention just switched on) is worked off over a few cron runs instead of one huge DELETE that
     * holds locks and can exceed the time limit. Whatever is left is picked up on the next run.
     *
     * The deadline is shared across all tables in one sweep, so the whole purge
     * stays within a single time budget instead of one budget per table.
     */
    private function purgeOlderThan(string $table, string $cutoff, float $deadline): void
    {
        if (!in_array($table, self::RETENTION_TABLES, true)) {
            throw new \InvalidArgumentException('Unsupported activity table: ' . $table);
        }

        $connection = $this->getConnection();

        do {
            if (microtime(true) >= $deadline) {
                return;
            }
            $ids = $connection->fetchFirstColumn(
                sprintf('SELECT id FROM %s WHERE created_at <= ? ORDER BY created_at, id LIMIT %d', $table, self::RETENTION_BATCH_SIZE),
                [$cutoff],
            );
            if ($ids === []) {
                return;
            }
            $connection->executeStatement(
                sprintf('DELETE FROM %s WHERE id IN (?)', $table),
                [$ids],
                [ArrayParameterType::INTEGER],
            );
        } while (count($ids) === self::RETENTION_BATCH_SIZE && microtime(true) < $deadline);
    }

    public function getSearchQuery($data): array
    {
        $platform = $this->di['em']->getConnection()->getDatabasePlatform();
        $clientName = $platform->getConcatExpression(
            "COALESCE(c.first_name, '')",
            "CASE WHEN c.first_name IS NOT NULL AND c.last_name IS NOT NULL THEN ' ' ELSE '' END",
            "COALESCE(c.last_name, '')",
        );
        $sql = "SELECT m.*, a.id as staff_id, a.email as staff_email, a.name as staff_name, $clientName as client_name, c.email as client_email
                FROM activity_system as m
                left join admin as a on a.id = m.admin_id
                left join client as c on c.id = m.client_id";

        $params = [];
        $ip = $data['ip'] ?? null;
        $priority = $data['priority'] ?? null;
        $min_priority = $data['min_priority'] ?? null;
        $user_filter = $data['user_filter'] ?? null;
        $admin_id = $data['admin_id'] ?? null;
        $client_id = $data['client_id'] ?? null;
        $where = [];

        if ($priority !== null && $priority !== '') {
            $where[] = 'm.priority = :priority';
            $params['priority'] = $priority;
        } elseif ($min_priority !== null && $min_priority !== '') {
            $where[] = 'm.priority <= :min_priority';
            $params['min_priority'] = $min_priority;
        }

        if ($user_filter === 'only_staff') {
            $where[] = 'm.admin_id IS NOT NULL';
        } elseif ($user_filter === 'only_clients') {
            $where[] = 'm.client_id IS NOT NULL';
        }

        if ($admin_id) {
            $where[] = 'm.admin_id = :admin_id';
            $params['admin_id'] = $admin_id;
        }

        if ($client_id) {
            $where[] = 'm.client_id = :client_id';
            $params['client_id'] = $client_id;
        }

        $date_from = SearchQueryHelper::parseDate($data['date_from'] ?? null, '00:00:00');
        if ($date_from !== null) {
            $where[] = 'm.created_at >= :date_from';
            $params['date_from'] = $date_from->format('Y-m-d H:i:s');
        }

        $date_to = SearchQueryHelper::parseDate($data['date_to'] ?? null, '23:59:59');
        if ($date_to !== null) {
            $where[] = 'm.created_at <= :date_to';
            $params['date_to'] = $date_to->format('Y-m-d H:i:s');
        }

        if ($ip) {
            $where[] = 'm.ip = :ip';
            $params['ip'] = $ip;
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $where[] = 'm.message LIKE :search ESCAPE \'!\'';
            $params['search'] = SearchQueryHelper::likeContains($search);
        }

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' and ', $where);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'm.id',
            'priority' => 'm.priority',
            'ip' => 'm.ip',
            'created_at' => 'm.created_at',
        ]);
        $orderBy = $sort->toOrderByClause('m.id') ?? 'm.id desc';
        $sql .= " ORDER BY {$orderBy}";

        return [$sql, $params];
    }

    public function logEmail($subject, $clientId = null, $sender = null, $recipients = null, $content_html = null, $content_text = null, ?array $attachment = null): bool
    {
        $this->getConnection()->insert('activity_client_email', [
            'client_id' => $clientId,
            'sender' => $sender,
            'recipients' => $recipients,
            'subject' => $subject,
            'content_html' => $content_html,
            'content_text' => $content_text,
            'attachment_name' => $attachment['name'] ?? null,
            'attachment_content' => $attachment['content'] ?? null,
            'attachment_mime' => $attachment['mime'] ?? ($attachment !== null ? 'application/octet-stream' : null),
            'created_at' => date('Y-m-d H:i:s'),
        ], [
            'attachment_content' => Types::BLOB,
        ]);

        return true;
    }

    public function toApiArray(ActivityClientHistory $model): array
    {
        $client = $this->getConnection()->executeQuery(
            'SELECT id, first_name, last_name, email FROM client WHERE id = ?',
            [$model->getClientId()]
        )->fetchAssociative();

        if ($client === false) {
            throw new \FOSSBilling\Core\Exception\BaseException('Client not found');
        }

        return [
            'id' => $model->getId(),
            'ip' => $model->getIp(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'client' => [
                'id' => $client['id'],
                'first_name' => $client['first_name'],
                'last_name' => $client['last_name'],
                'email' => $client['email'],
            ],
        ];
    }

    public function rmByClient(Client $client): void
    {
        $clientId = $client->getId();
        if ($clientId === null) {
            return;
        }

        /** @var ActivityClientHistoryRepository $clientHistoryRepository */
        $clientHistoryRepository = $this->di['em']->getRepository(ActivityClientHistory::class);
        $clientHistoryRepository->deleteByClientId($clientId);

        /** @var ActivitySystemRepository $activitySystemRepository */
        $activitySystemRepository = $this->di['em']->getRepository(ActivitySystem::class);
        $activitySystemRepository->deleteByClientId($clientId);
    }
}
