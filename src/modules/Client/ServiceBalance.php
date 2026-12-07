<?php

declare(strict_types=1);

namespace Box\Mod\Client;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Client\Repository\ClientBalanceRepository;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Pagination\Options;
use FOSSBilling\Core\SortOptions;

class ServiceBalance implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;
    private ClientBalanceRepository $clientBalanceRepository;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        $this->clientBalanceRepository = $di['em']->getRepository(ClientBalance::class);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getClientBalance(Client $c): float
    {
        return $this->clientTotal($c);
    }

    /**
     * Must be called within a transaction, held until the deduction has been written. The lock is
     * released when the transaction ends, and the balance is unprotected from that point on.
     */
    public function getClientBalanceForUpdate(Client|int $c): float
    {
        $clientId = $c instanceof Client ? $c->getId() : $c;

        return $this->clientBalanceRepository->getClientBalanceSumForUpdate((int) $clientId);
    }

    public function clientTotal(Client $c): float
    {
        return $this->clientBalanceRepository->getClientBalanceSum((int) $c->getId());
    }

    public function getBalanceSumByClientId(int $clientId): float
    {
        return $this->clientBalanceRepository->getClientBalanceSum($clientId);
    }

    public function rmByClient(Client $client): void
    {
        $balances = $this->clientBalanceRepository->findBy(['client' => $client]);
        foreach ($balances as $balance) {
            $this->di['em']->remove($balance);
        }
        if (!empty($balances)) {
            $this->di['em']->flush();
        }
    }

    public function rm(ClientBalance $model): void
    {
        $this->di['em']->remove($model);
        $this->di['em']->flush();
    }

    public function getList(array $data, ?Client $client = null): array
    {
        if ($client !== null) {
            $data['client_id'] = $client->getId() ?? throw new InformationException('Client not found');
        }

        $sql = 'SELECT m.id, m.description, m.amount, c.currency, m.created_at
                FROM client_balance m LEFT JOIN client c ON c.id = m.client_id';
        $where = [];
        $params = [];
        foreach (['id', 'client_id'] as $field) {
            $value = $data[$field] ?? null;
            if ($value !== null && $value !== '') {
                $where[] = "m.$field = :$field";
                $params[$field] = $value;
            }
        }

        foreach (['date_from' => '>=', 'date_to' => '<='] as $field => $operator) {
            $value = $data[$field] ?? null;
            if ($value !== null && $value !== '') {
                $where[] = "m.created_at $operator :$field";
                $params[$field] = date('Y-m-d H:i:s', strtotime((string) $value));
            }
        }

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'm.id',
            'amount' => 'm.amount',
            'description' => 'm.description',
            'created_at' => 'm.created_at',
            'updated_at' => 'm.updated_at',
        ]);
        $sql .= ' ORDER BY ' . ($sort->toOrderByClause('m.id') ?? 'm.id DESC');
        $page = $this->di['pager']->getPaginatedResultSet($sql, $params, Options::fromArray($data));
        foreach ($page['list'] as $key => $row) {
            $row['created_at'] = DateTimeFormat::format($row['created_at']);
            if ($client !== null) {
                // Preserve the ID and decimal types previously supplied by ORM hydration.
                $row['id'] = (int) $row['id'];
                $row['amount'] = $row['amount'] === null ? null : (string) $row['amount'];
                $row['currency'] = $client->getCurrency();
            }
            $page['list'][$key] = $row;
        }

        return $page;
    }
}
