<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Client;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Client\Entity\ClientGroup;
use Box\Mod\Client\Entity\ClientGroupMembership;
use Box\Mod\Client\Entity\ClientPasswordReset;
use Box\Mod\Client\Event\AfterAdminClientCreateEvent;
use Box\Mod\Client\Event\AfterClientSignUpEvent;
use Box\Mod\Client\Event\BeforeAdminClientCreateEvent;
use Box\Mod\Client\Event\BeforeClientPasswordResetEvent;
use Box\Mod\Client\Event\BeforeClientSignUpEvent;
use Box\Mod\Client\Repository\ClientBalanceRepository;
use Box\Mod\Client\Repository\ClientGroupMembershipRepository;
use Box\Mod\Client\Repository\ClientGroupRepository;
use Box\Mod\Client\Repository\ClientPasswordResetRepository;
use Box\Mod\Client\Repository\ClientRepository;
use Box\Mod\Staff\Entity\Admin;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\RowLock;
use FOSSBilling\Core\Doctrine\SearchQueryHelper;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\I18n\I18n;
use FOSSBilling\Core\SortOptions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Locales;

class Service implements InjectionAwareInterface
{
    /**
     * Columns on the `client` table permitted in CSV exports.
     * Sensitive columns (pass, salt, api_token) are excluded by omission;
     * new entity columns must be added here to be exportable.
     */
    private const array EXPORTABLE_COLUMNS = [
        'id', 'aid', 'role', 'auth_type', 'email', 'status',
        'email_approved', 'tax_exempt', 'merge_renewals', 'type', 'first_name', 'last_name',
        'gender', 'birthday', 'phone_cc', 'phone', 'company', 'company_vat',
        'company_number', 'address_1', 'address_2', 'city', 'state', 'postcode',
        'country', 'notes', 'currency', 'lang', 'timezone', 'ip', 'referred_by',
        'billing_email',
        'custom_1', 'custom_2', 'custom_3', 'custom_4', 'custom_5', 'custom_6',
        'custom_7', 'custom_8', 'custom_9', 'custom_10', 'custom_11', 'custom_12',
        'custom_13', 'custom_14', 'custom_15', 'custom_16', 'custom_17', 'custom_18',
        'custom_19', 'custom_20',
        'created_at', 'updated_at',
    ];

    /** Subset of EXPORTABLE_COLUMNS used when the caller passes no headers. */
    private const array DEFAULT_EXPORT_COLUMNS = [
        'id', 'email', 'status', 'first_name', 'last_name', 'phone_cc', 'phone',
        'company', 'company_vat', 'company_number', 'address_1', 'address_2',
        'city', 'state', 'postcode', 'country', 'currency',
    ];

    protected ?\Pimple\Container $di = null;

    private ClientRepository $clientRepository;
    private ClientGroupRepository $clientGroupRepository;
    private ClientGroupMembershipRepository $clientGroupMembershipRepository;
    private ClientBalanceRepository $clientBalanceRepository;
    private ClientPasswordResetRepository $clientPasswordResetRepository;

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View Client Details'),
                'description' => __trans('Allows the staff member to view client account details and listings.'),
            ],
            'create' => [
                'type' => 'bool',
                'display_name' => __trans('Create Clients'),
                'description' => __trans('Allows the staff member to create new client accounts.'),
            ],
            'edit_profile' => [
                'type' => 'bool',
                'display_name' => __trans('Edit Client Profiles'),
                'description' => __trans('Allows the staff member to update client profile details and account settings.'),
            ],
            'change_email' => [
                'type' => 'bool',
                'display_name' => __trans('Change Client Email Addresses'),
                'description' => __trans('Allows the staff member to change client email addresses and email approval status.'),
            ],
            'impersonate_login' => [
                'type' => 'bool',
                'display_name' => __trans('Login as Client'),
                'description' => __trans('Allows the staff member to authenticate as any client account.'),
            ],
            'manage_api_keys' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client API Keys'),
                'description' => __trans('Allows the staff member to view and generate API keys for client accounts.'),
            ],
            'change_password' => [
                'type' => 'bool',
                'display_name' => __trans('Change Client Passwords'),
                'description' => __trans('Allows the staff member to set new passwords for client accounts.'),
            ],
            'manage_balance' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client Balance'),
                'description' => __trans('Allows the staff member to add or remove balance entries for client accounts.'),
            ],
            'view_login_history' => [
                'type' => 'bool',
                'display_name' => __trans('View Client Login History'),
                'description' => __trans('Allows the staff member to view client login history and IP addresses.'),
            ],
            'manage_groups' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client Groups'),
                'description' => __trans('Allows the staff member to create, update, and delete client groups.'),
            ],
            'delete' => [
                'type' => 'bool',
                'display_name' => __trans('Delete Clients'),
                'description' => __trans('Allows the staff member to permanently remove client accounts.'),
            ],
            'bulk_delete' => [
                'type' => 'bool',
                'display_name' => __trans('Bulk Delete Clients'),
                'description' => __trans('Allows the staff member to permanently remove multiple client accounts in a single action.'),
            ],
            'export' => [
                'type' => 'bool',
                'display_name' => __trans('Export Clients'),
                'description' => __trans('Allows the staff member to export client account data.'),
            ],
            'manage_settings' => [
                'type' => 'bool',
                'display_name' => __trans('Manage Client Settings'),
                'description' => __trans('Allows the staff member to manage client module settings and configuration.'),
            ],
        ];
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        $this->clientRepository = $di['em']->getRepository(Client::class);
        $this->clientGroupRepository = $di['em']->getRepository(ClientGroup::class);
        $this->clientGroupMembershipRepository = $di['em']->getRepository(ClientGroupMembership::class);
        $this->clientBalanceRepository = $di['em']->getRepository(ClientBalance::class);
        $this->clientPasswordResetRepository = $di['em']->getRepository(ClientPasswordReset::class);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getClientRepository(): ClientRepository
    {
        return $this->clientRepository;
    }

    public function approveClientEmailByHash($hash): bool
    {
        $dbal = $this->di['em']->getConnection();

        return $dbal->transactional(function () use ($dbal, $hash): bool {
            $result = $dbal->fetchAssociative(
                'SELECT id, client_id, rel_id FROM extension_meta WHERE extension = :extension AND meta_key = :key AND rel_type = :binding AND meta_value = :hash AND created_at > :cutoff',
                ['extension' => 'mod_client', 'key' => 'confirm_email', 'binding' => 'email_confirmation_v1', 'hash' => $hash, 'cutoff' => date('Y-m-d H:i:s', time() - 86400)],
            );
            if (!$result) {
                throw new InformationException('Invalid email confirmation link');
            }

            // Serialize redemption with client updates on every supported database.
            // Do not rely on the affected count: MySQL may report zero for a no-op.
            $dbal->executeStatement('UPDATE client SET email_approved = email_approved WHERE id = :id', ['id' => $result['client_id']]);
            $email = $dbal->fetchOne('SELECT email FROM client WHERE id = :id' . RowLock::suffix($dbal), ['id' => $result['client_id']]);
            if (!is_string($email) || !hash_equals(hash('sha256', $email), (string) $result['rel_id'])) {
                throw new InformationException('Invalid email confirmation link');
            }

            // The row may have been consumed or revoked while waiting for the client lock.
            if ($dbal->executeStatement('DELETE FROM extension_meta WHERE id = :id AND created_at > :cutoff', ['id' => $result['id'], 'cutoff' => date('Y-m-d H:i:s', time() - 86400)]) !== 1) {
                throw new InformationException('Invalid email confirmation link');
            }
            $dbal->executeStatement('UPDATE client SET email_approved = true WHERE id = :id', ['id' => $result['client_id']]);
            $this->revokeEmailConfirmations((int) $result['client_id']);

            return true;
        });
    }

    public function revokeEmailConfirmations(int $clientId): void
    {
        $this->di['em']->getConnection()->delete('extension_meta', ['extension' => 'mod_client', 'client_id' => $clientId, 'meta_key' => 'confirm_email']);
    }

    public function applyEmailChange(Client $client, string $email): bool
    {
        $clientId = (int) $client->getId();
        $connection = $this->di['em']->getConnection();

        // Lock the row and reset the stored flag even if the managed entity
        // still has its original false value after a concurrent confirmation.
        $connection->executeStatement('UPDATE client SET email_approved = false WHERE id = :id', ['id' => $clientId]);
        $this->revokeEmailConfirmations($clientId);
        // An email change must also invalidate outstanding password-reset links.
        $connection->delete('client_password_reset', ['client_id' => $clientId]);

        $client->setEmail($email);
        $client->setEmailApproved(false);

        $config = $this->di['mod_config']('client');

        return isset($config['require_email_confirmation']) && (bool) $config['require_email_confirmation'];
    }

    public function generateEmailConfirmationLink($client_id, ?string $expectedEmail = null): ?string
    {
        $hash = strtolower(\FOSSBilling\Core\Security\Credential::generatePassword(50));
        $dbal = $this->di['em']->getConnection();
        $issued = $dbal->transactional(function () use ($dbal, $client_id, $hash, $expectedEmail): bool {
            $dbal->executeStatement('UPDATE client SET email_approved = email_approved WHERE id = :id', ['id' => $client_id]);
            $email = $dbal->fetchOne('SELECT email FROM client WHERE id = :id' . RowLock::suffix($dbal), ['id' => $client_id]);
            if (!is_string($email)) {
                throw new InformationException('Client not found');
            }
            if ($expectedEmail !== null && $email !== $expectedEmail) {
                return false;
            }

            $this->revokeEmailConfirmations((int) $client_id);
            $dbal->insert('extension_meta', [
                'extension' => 'mod_client',
                'client_id' => $client_id,
                'meta_key' => 'confirm_email',
                'meta_value' => $hash,
                'rel_type' => 'email_confirmation_v1',
                'rel_id' => hash('sha256', $email),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return true;
        });

        if (!$issued) {
            return null;
        }

        return $this->di['url']->link('/client/confirm-email/' . $hash);
    }

    #[AsEventListener]
    public function sendSignupEmail(AfterClientSignUpEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Client service must be initialized before handling events.');
        $config = $di['mod_config']('client');
        $emailService = $di['mod_service']('email');

        try {
            $email = [];
            $email['to_client'] = $event->clientId;
            $email['code'] = 'mod_client_signup';
            $email['require_email_confirmation'] = false;
            if (isset($config['require_email_confirmation']) && $config['require_email_confirmation']) {
                $clientService = $di['mod_service']('client');
                $client = $clientService->get(['id' => $event->clientId]);
                $expectedEmail = $client->getEmail();
                if ($expectedEmail === null) {
                    return;
                }

                $link = $clientService->generateEmailConfirmationLink($event->clientId, $expectedEmail);
                if ($link === null) {
                    return;
                }

                $email['require_email_confirmation'] = true;
                $email['email_confirmation_link'] = $link;
            }

            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $di['logger']->withChannel('email')->error('Failed to send client signup email', ['exception' => $exc]);
        }
    }

    public function getPairs($data)
    {
        $limit = $data['per_page'] ?? 30;
        if (!is_numeric($limit) || $limit < 1) {
            throw new InformationException('Invalid per page number');
        }

        return $this->clientRepository->getIdNamePairs($data, (int) $limit);
    }

    public function toSessionArray(Client $model): array
    {
        return [
            'id' => $model->getId(),
            'email' => $model->getEmail(),
            'name' => $model->getFullName(),
            'role' => $model->getRole(),
        ];
    }

    public function emailAlreadyRegistered($new_email, ?Client $model = null): bool
    {
        if ($model instanceof Client && $model->getEmail() == $new_email) {
            return false;
        }

        return $this->clientRepository->findOneByEmail($new_email) instanceof Client;
    }

    public function canChangeCurrency(Client $model, $currency = null): bool
    {
        $modelCurrency = $model->getCurrency();
        if (!$modelCurrency) {
            return true;
        }

        if ($modelCurrency == $currency) {
            return false;
        }

        $clientId = (int) $model->getId();
        if ($this->di['em']->getConnection()->fetchOne('SELECT 1 FROM invoice WHERE client_id = :client_id LIMIT 1', ['client_id' => $clientId])) {
            throw new InformationException('Currency cannot be changed. Client already has invoices issued.');
        }

        if ($this->di['em']->getConnection()->fetchOne('SELECT 1 FROM client_order WHERE client_id = :client_id LIMIT 1', ['client_id' => $clientId])) {
            throw new InformationException('Currency cannot be changed. Client already has orders.');
        }

        return true;
    }

    public function addFunds(Client $client, $amount, $description, array $data = []): bool
    {
        $currency = $client->getCurrency();
        if (!$currency) {
            throw new InformationException('You must define the client\'s currency before adding funds.');
        }

        if (!is_numeric($amount)) {
            throw new InformationException('Funds amount is invalid');
        }

        if (empty($description)) {
            throw new InformationException('Funds description is invalid');
        }

        $paymentKey = \Box\Mod\Invoice\PaymentCredit::key($this->di['em'], $data);
        if ($paymentKey !== null) {
            $db = $this->di['em']->getConnection();
            $existing = $db->fetchAssociative('SELECT client_id, amount FROM client_balance WHERE payment_key = ?', [$paymentKey]);
            if ($existing === false) {
                \Box\Mod\Invoice\PaymentCredit::assertNoLegacyCredit($this->di['em'], (int) $client->getId(), $data);

                try {
                    // A savepoint contains a concurrent unique-key collision on
                    // PostgreSQL without closing the shared ORM manager.
                    $db->transactional(fn () => $db->insert('client_balance', [
                        'client_id' => $client->getId(), 'type' => $data['type'] ?? 'gift',
                        'rel_id' => isset($data['rel_id']) ? (string) $data['rel_id'] : null,
                        'description' => $description, 'amount' => (string) $amount,
                        'payment_key' => $paymentKey, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
                    ]));

                    return true;
                } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $exception) {
                    // A locking read sees the winning row even when MySQL's
                    // repeatable-read snapshot predates its committed insert.
                    $existing = $db->fetchAssociative('SELECT client_id, amount FROM client_balance WHERE payment_key = ?' . RowLock::suffix($db), [$paymentKey]);
                    if ($existing === false) {
                        throw $exception;
                    }
                }
            }
            if ((int) $existing['client_id'] !== $client->getId() || round((float) $existing['amount'], 2) !== round((float) $amount, 2)) {
                throw new InformationException('This gateway payment already credited a different client or amount. Reconcile its wallet history before continuing.');
            }

            return true;
        }

        $credit = new ClientBalance();
        $credit->setPaymentKey($paymentKey);
        $credit->setClient($client);
        $credit->setType($data['type'] ?? 'gift');
        $credit->setRelId(isset($data['rel_id']) ? (string) $data['rel_id'] : null);
        $credit->setDescription($description);
        $credit->setAmount((string) $amount);

        $this->di['em']->persist($credit);
        $this->di['em']->flush();

        return true;
    }

    public function getExpiredPasswordReminders()
    {
        $cutoff = new \DateTimeImmutable(sprintf('-%d seconds', PasswordResetLifetime::secondsFromDi($this->di)));

        return $this->clientPasswordResetRepository->findExpiredBefore($cutoff);
    }

    public function getHistorySearchQuery($data): array
    {
        $q = 'SELECT ach.*, c.first_name, c.last_name, c.email
              FROM activity_client_history as ach
                LEFT JOIN client as c on ach.client_id = c.id ';

        $id = $data['id'] ?? null;
        $client_id = $data['client_id'] ?? null;

        $where = [];
        $params = [];

        if ($id !== null && $id !== '') {
            $where[] = 'ach.id = :event_id';
            $params['event_id'] = (int) $id;
        }

        $search = is_string($data['search'] ?? null) ? trim($data['search']) : '';
        if ($search !== '') {
            $where[] = '(c.first_name LIKE :first_name ESCAPE \'!\' OR c.last_name LIKE :last_name ESCAPE \'!\' OR c.email LIKE :email ESCAPE \'!\' OR c.id LIKE :id ESCAPE \'!\')';
            $params['first_name'] = SearchQueryHelper::likeContains($search);
            $params['last_name'] = SearchQueryHelper::likeContains($search);
            $params['email'] = SearchQueryHelper::likeContains($search);
            $params['id'] = SearchQueryHelper::escapeLike($search);
        }

        if ($client_id) {
            $where[] = 'ach.client_id = :client_id';
            $params['client_id'] = $client_id;
        }

        $ip = is_string($data['ip'] ?? null) ? trim($data['ip']) : '';
        if ($ip !== '') {
            $where[] = 'ach.ip LIKE :ip ESCAPE \'!\'';
            $params['ip'] = SearchQueryHelper::likeContains($ip);
        }

        $date_from = SearchQueryHelper::parseDate($data['date_from'] ?? null, '00:00:00');
        if ($date_from !== null) {
            $where[] = 'ach.created_at >= :date_from';
            $params['date_from'] = $date_from->format('Y-m-d H:i:s');
        }

        $date_to = SearchQueryHelper::parseDate($data['date_to'] ?? null, '23:59:59');
        if ($date_to !== null) {
            $where[] = 'ach.created_at <= :date_to';
            $params['date_to'] = $date_to->format('Y-m-d H:i:s');
        }

        if (!empty($where)) {
            $q .= ' WHERE ' . implode(' AND ', $where);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'ach.id',
            'ip' => 'ach.ip',
            'created_at' => 'ach.created_at',
        ]);
        $orderBy = $sort->toOrderByClause('ach.id') ?? 'ach.id desc';
        $q .= " ORDER BY {$orderBy}";

        return [$q, $params];
    }

    public function counter(): array
    {
        $counts = $this->clientRepository->getStatusCounts();

        return [
            'total' => array_sum($counts),
            Client::ACTIVE => $counts['active'],
            Client::SUSPENDED => $counts['suspended'],
            Client::CANCELED => $counts['canceled'],
        ];
    }

    public function getGroupPairs()
    {
        return $this->clientGroupRepository->getIdTitlePairs();
    }

    public function clientAlreadyExists($email): bool
    {
        return $this->clientRepository->findOneByEmail($email) instanceof Client;
    }

    public function getByLoginDetails($email, $password): ?object
    {
        return $this->clientRepository->findOneBy(['email' => $email, 'pass' => $password, 'status' => Client::ACTIVE]);
    }

    public function toApiArray(Client $model, $deep = false, $identity = null, bool $includeSensitive = false): array
    {
        return $this->toClientApiArray($model, $deep, $identity, $includeSensitive);
    }

    public function toClientApiArray(Client $client, bool $deep = false, $identity = null, bool $includeSensitive = false): array
    {
        $isAdmin = $identity instanceof Admin;
        $isSelf = $identity instanceof Client && (int) $identity->getId() === (int) $client->getId();
        $details = $client->toApiArray($isAdmin ? $identity : null);

        if ($isAdmin || $isSelf) {
            $details['billing_email'] = $client->getBillingEmail();
        }

        if ($deep) {
            // The credit the client can spend; what unpaid invoices received waits on them.
            $details['balance'] = $this->di['mod_service']('Invoice')->getFreeCredit((int) $client->getId());
        }

        if ($isAdmin) {
            $details['group'] = null;
            $details['client_groups'] = [];

            $groups = $client->getClientGroups();
            if ($groups !== []) {
                $titles = [];
                foreach ($groups as $id => $group) {
                    $details['client_groups'][] = [
                        'id' => $id,
                        'title' => $group->getTitle(),
                    ];
                    $titles[] = $group->getTitle();
                }
                $details['group'] = implode(', ', $titles);
            }

            if ($includeSensitive) {
                $details['api_token'] = $client->getApiToken();
            }
        } else {
            $config = $this->di['mod_config']('client');
            for ($i = 1; $i <= 20; ++$i) {
                $field = 'custom_' . $i;
                $value = $client->{'getCustom' . $i}();
                if (($config['custom_fields'][$field]['active'] ?? false) && !empty($value)) {
                    $details[$field] = $value;
                }
            }
        }

        return $details;
    }

    public function getClientBalance(Client $c): float
    {
        return $this->clientBalanceRepository->getClientBalanceSum((int) $c->getId());
    }

    public function get($data)
    {
        if (!isset($data['id']) && !isset($data['email'])) {
            throw new InformationException('Client ID or email is required');
        }

        $client = null;
        if (isset($data['id'])) {
            $client = $this->clientRepository->find((int) $data['id']);
        }

        if (!$client instanceof Client && isset($data['email'])) {
            $client = $this->clientRepository->findOneByEmail($data['email']);
        }

        if (!$client instanceof Client) {
            throw new InformationException('Client not found');
        }

        return $client;
    }

    public function isClientTaxable(?Client $model): bool
    {
        $systemService = $this->di['mod_service']('system');

        if (!$systemService->getParamValue('tax_enabled', false)) {
            return false;
        }

        if ($model instanceof Client && $model->isTaxExempt()) {
            return false;
        }

        return true;
    }

    public function createGroup(array $data): int
    {
        $group = new ClientGroup();
        $group->setTitle($data['title']);

        $this->di['em']->persist($group);
        $this->di['em']->flush();

        $this->di['logger']->info('Created new client group #{group_id}', ['group_id' => $group->getId()]);

        return (int) $group->getId();
    }

    public function deleteGroup(ClientGroup $model): bool
    {
        $membership = $this->clientGroupMembershipRepository->findOneBy(['clientGroup' => $model]);
        if ($membership) {
            throw new \FOSSBilling\Core\Exception\BaseException('Cannot remove groups with clients');
        }

        $group = $this->clientGroupRepository->find((int) $model->getId());
        if ($group instanceof ClientGroup) {
            $this->di['em']->remove($group);
            $this->di['em']->flush();
        }
        $this->di['logger']->info('Removed client group #{model_id}', ['model_id' => $model->getId()]);

        return true;
    }

    /**
     * Replace a client's group memberships with the given group IDs.
     *
     * @param array<int|string> $groupIds
     */
    public function setClientGroupIds(Client $client, array $groupIds): void
    {
        $groupIds = array_values(array_unique(array_map(intval(...), array_filter(
            $groupIds,
            static fn (mixed $groupId): bool => filter_var($groupId, FILTER_VALIDATE_INT) !== false && (int) $groupId > 0
        ))));

        foreach ($client->getGroupMemberships() as $membership) {
            if (!in_array($membership->getClientGroup()?->getId(), $groupIds)) {
                $client->getGroupMemberships()->removeElement($membership);
            }
        }

        $existing = $client->getGroupIds();
        foreach ($groupIds as $groupId) {
            if (in_array($groupId, $existing)) {
                continue;
            }

            $group = $this->clientGroupRepository->find($groupId);
            if (!$group instanceof ClientGroup) {
                throw new InformationException('Client group not found');
            }

            $membership = new ClientGroupMembership();
            $membership->setClient($client);
            $membership->setClientGroup($group);
            $client->getGroupMemberships()->add($membership);
        }
    }

    private function createClient(array $data): Client
    {
        $password = $data['password'] ?? \FOSSBilling\Core\Security\Credential::generatePassword(32, true);

        $client = new Client();
        $client->setAuthType($data['auth_type'] ?? null);
        $client->setEmail(strtolower(trim((string) ($data['email'] ?? null))));
        $billingEmail = trim((string) ($data['billing_email'] ?? ''));
        $client->setBillingEmail($billingEmail !== '' ? strtolower($billingEmail) : null);
        $client->setFirstName(ucwords((string) ($data['first_name'] ?? null)));
        $client->setPass($this->di['password']->hashIt($password));

        $system = $this->di['mod']('system');
        $systemCfg = $system->getConfig();

        $phoneCC = $data['phone_cc'] ?? null;
        if (!empty($phoneCC)) {
            $client->setPhoneCc((string) \FOSSBilling\Core\Validation\PhoneValidator::validatePhoneCC($phoneCC));
        }

        $phone = $data['phone'] ?? null;
        if (!empty($phone) && is_string($phone)) {
            $client->setPhone(\FOSSBilling\Core\Validation\PhoneValidator::validatePhoneNumber($phone));
        }

        $client->setAid($data['aid'] ?? null);
        $client->setLastName($data['last_name'] ?? null);
        $this->setClientGroupIds($client, (array) ($data['group_ids'] ?? []));
        $client->setStatus($data['status'] ?? Client::ACTIVE);
        $client->setGender($data['gender'] ?? null);
        $birthday = $data['birthday'] ?? null;
        if ($birthday) {
            $client->setBirthday(new \DateTimeImmutable($birthday));
        }
        $client->setCompany($data['company'] ?? null);
        $client->setCompanyVat($data['company_vat'] ?? null);
        $client->setCompanyNumber($data['company_number'] ?? null);
        $client->setType($data['type'] ?? null);
        $client->setAddress1($data['address_1'] ?? null);
        $client->setAddress2($data['address_2'] ?? null);
        $client->setCity($data['city'] ?? null);
        $client->setState($data['state'] ?? null);
        $client->setPostcode($data['postcode'] ?? null);
        $country = !empty($data['country']) ? $data['country'] : (!empty($systemCfg['default_country']) ? $systemCfg['default_country'] : null);
        if ($country !== null && !Countries::exists($country)) {
            throw new InformationException('Invalid country code: :code', [':code' => $country]);
        }
        $client->setCountry($country);
        $client->setNotes($data['notes'] ?? null);
        $client->setLang($data['lang'] ?? null);
        if ($client->getLang() !== null && $client->getLang() !== '' && !Locales::exists($client->getLang())) {
            throw new InformationException('Invalid locale code: :code', [':code' => $client->getLang()]);
        }
        $client->setTimezone(I18n::validateTimezone($data['timezone'] ?? null));
        $client->setCurrency($data['currency'] ?? null);

        $client->setCustom1($data['custom_1'] ?? null);
        $client->setCustom2($data['custom_2'] ?? null);
        $client->setCustom3($data['custom_3'] ?? null);
        $client->setCustom4($data['custom_4'] ?? null);
        $client->setCustom5($data['custom_5'] ?? null);
        $client->setCustom6($data['custom_6'] ?? null);
        $client->setCustom7($data['custom_7'] ?? null);
        $client->setCustom8($data['custom_8'] ?? null);
        $client->setCustom9($data['custom_9'] ?? null);
        $client->setCustom10($data['custom_10'] ?? null);
        $client->setCustom11($data['custom_11'] ?? null);
        $client->setCustom12($data['custom_12'] ?? null);
        $client->setCustom13($data['custom_13'] ?? null);
        $client->setCustom14($data['custom_14'] ?? null);
        $client->setCustom15($data['custom_15'] ?? null);
        $client->setCustom16($data['custom_16'] ?? null);
        $client->setCustom17($data['custom_17'] ?? null);
        $client->setCustom18($data['custom_18'] ?? null);
        $client->setCustom19($data['custom_19'] ?? null);
        $client->setCustom20($data['custom_20'] ?? null);

        $client->setIp($data['ip'] ?? null);

        $createdAt = $data['created_at'] ?? null;
        if (!empty($createdAt)) {
            $client->setCreatedAt(new \DateTimeImmutable((string) $createdAt));
        }

        $this->di['em']->persist($client);
        $this->di['em']->flush();

        return $client;
    }

    public function adminCreateClient(array $data): int
    {
        $eventParams = $data;
        unset($eventParams['password'], $eventParams['password_confirm']);
        $this->di['event_dispatcher']->dispatch(new BeforeAdminClientCreateEvent($eventParams));
        $client = $this->createClient($data);
        if (\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['send_welcome_email'] ?? true, true)) {
            $this->sendAdminCreatedWelcomeEmailForClient($client);
        }
        $this->di['event_dispatcher']->dispatch(new AfterAdminClientCreateEvent((int) $client->getId()));
        $this->di['logger']->info('Created new client #{client_id}', ['client_id' => $client->getId()]);

        return (int) $client->getId();
    }

    public function guestCreateClient(array $data)
    {
        $event_params = $data;
        $event_params['ip'] = $this->di['request']->getClientIp();
        unset($event_params['password'], $event_params['password_confirm']);
        $this->di['event_dispatcher']->dispatch(new BeforeClientSignUpEvent($event_params));

        $allowedFields = [
            'email', 'first_name', 'last_name', 'password',
            'phone', 'phone_cc', 'gender', 'birthday',
            'company', 'company_vat', 'company_number', 'type',
            'address_1', 'address_2', 'city', 'state', 'postcode', 'country',
            'lang', 'timezone',
            'custom_1', 'custom_2', 'custom_3', 'custom_4', 'custom_5',
            'custom_6', 'custom_7', 'custom_8', 'custom_9', 'custom_10',
            'custom_11', 'custom_12', 'custom_13', 'custom_14', 'custom_15',
            'custom_16', 'custom_17', 'custom_18', 'custom_19', 'custom_20',
        ];

        $safeData = [
            'ip' => $this->di['request']->getClientIp(),
            'status' => Client::ACTIVE,
        ];
        foreach ($allowedFields as $field) {
            if (array_key_exists($field, $data)) {
                $safeData[$field] = $data[$field];
            }
        }

        $client = $this->createClient($safeData);

        $this->di['event_dispatcher']->dispatch(new AfterClientSignUpEvent((int) $client->getId()));
        $this->di['logger']->info('Client #{client_id} signed up', ['client_id' => $client->getId()]);

        return $client;
    }

    public function createPasswordResetRequestForClient(Client $client): string
    {
        $clientIp = $client->getIp();

        $requestIp = null;
        if (isset($this->di['request']) && is_object($this->di['request']) && method_exists($this->di['request'], 'getClientIp')) {
            $requestIp = $this->di['request']->getClientIp();
        }

        $hash = hash('sha256', random_bytes(32));
        $this->clientPasswordResetRepository->createRequest($client, $hash, $requestIp ?? $clientIp);

        return $hash;
    }

    public function sendPasswordResetRequestEmailForClient(Client $client, string $hash, bool $sendNow = true): void
    {
        $clientId = (int) $client->getId();

        $email = [
            'to_client' => $clientId,
            'code' => 'mod_client_password_reset_request',
            'hash' => $hash,
            'password_reset_lifetime_minutes' => PasswordResetLifetime::minutesFromDi($this->di),
            'send_now' => $sendNow,
        ];

        $emailService = $this->di['mod_service']('email');
        $emailService->sendTemplate($email);
    }

    public function sendAdminCreatedWelcomeEmailForClient(Client $client): void
    {
        try {
            $clientId = (int) $client->getId();
            $config = $this->di['mod_config']('client');
            $confirmationLink = null;
            if (isset($config['require_email_confirmation']) && $config['require_email_confirmation']) {
                $expectedEmail = $client->getEmail();
                if ($expectedEmail === null) {
                    return;
                }

                $confirmationLink = $this->generateEmailConfirmationLink($clientId, $expectedEmail);
                if ($confirmationLink === null) {
                    return;
                }
            }

            $email = [];
            $email['to_client'] = $clientId;
            $email['code'] = 'mod_client_signup_admin';
            $email['hash'] = $this->createPasswordResetRequestForClient($client);
            $email['password_reset_lifetime_minutes'] = PasswordResetLifetime::minutesFromDi($this->di);
            $email['send_now'] = true;
            $email['require_email_confirmation'] = false;
            if ($confirmationLink !== null) {
                $email['require_email_confirmation'] = true;
                $email['email_confirmation_link'] = $confirmationLink;
            }

            $emailService = $this->di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $this->di['logger']->withChannel('email')->error('Failed to send client welcome email', ['exception' => $exc]);
        }
    }

    public function remove(Client $model): void
    {
        $orderService = $this->di['mod_service']('Order');
        $orderService->withClientOrderLocks($model, function (array $lockedOrderIds) use ($model, $orderService): void {
            $this->removeLockedClient($model, $orderService, $lockedOrderIds);
        });
    }

    private function removeLockedClient(Client $model, object $orderService, array $lockedOrderIds): void
    {
        $this->throwIfActiveServicesRemain($model);

        $entityManager = $this->di['em'];
        $connection = $entityManager->getConnection();

        $entityManager->beginTransaction();

        try {
            if (!ClientRowLock::acquire($connection, (int) $model->getId())) {
                throw new InformationException('Client not found');
            }
            $orderService->rmByClient($model, $lockedOrderIds);
            $service = $this->di['mod_service']('Invoice');
            $service->rmByClient($model);
            $service = $this->di['mod_service']('Support');
            $service->rmByClient($model);
            $service = $this->di['mod_service']('Client', 'Balance');
            $service->rmByClient($model);

            $connection->executeStatement('DELETE FROM activity_client_history WHERE client_id = :id', ['id' => $model->getId()]);

            $service = $this->di['mod_service']('Email');
            $service->rmByClient($model);
            $service = $this->di['mod_service']('Activity');
            $service->rmByClient($model);

            $resetRecords = $this->clientPasswordResetRepository->findBy(['client' => $model]);
            foreach ($resetRecords as $resetRecord) {
                $entityManager->remove($resetRecord);
            }

            $query = $connection->createQueryBuilder();
            $query
                ->delete('extension_meta')
                ->where('client_id = :id')
                ->setParameter('id', $model->getId());
            $query->executeStatement();

            $entityManager->remove($model);
            $entityManager->flush();
            $entityManager->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $entityManager->rollback();
            }

            throw $exception;
        }
    }

    /**
     * Client deletion must never silently orphan provisioned services (hosting
     * accounts, domains, licenses, ...) nor terminate them by surprise: refuse
     * while any service row exists. Service cancellation alone is not enough -
     * it terminates remotely but leaves the row in place - so delete the
     * service or its order first, then delete the client.
     *
     * Tables belonging to extensions that were never activated on this install
     * (e.g. service_apikey on a fresh install) simply don't exist: there is
     * nothing to orphan in them, so they are skipped rather than queried.
     */
    private function throwIfActiveServicesRemain(Client $model): void
    {
        $connection = $this->di['em']->getConnection();
        $tables = [
            'service_hosting' => 'hosting',
            'service_domain' => 'domain',
            'service_downloadable' => 'downloadable',
            'service_license' => 'license',
            'service_custom' => 'custom',
            'service_apikey' => 'API keys',
        ];
        $existing = array_flip($connection->createSchemaManager()->listTableNames());
        $active = [];
        foreach ($tables as $table => $label) {
            if (!isset($existing[$table])) {
                continue;
            }
            if ($connection->fetchOne("SELECT 1 FROM {$table} WHERE client_id = :id LIMIT 1", ['id' => $model->getId()])) {
                $active[] = $label;
            }
        }
        if ($active !== []) {
            throw new InformationException('Client cannot be deleted while they have service records (:services). Delete their services or orders first, then delete the client.', [':services' => implode(', ', $active)]);
        }
    }

    public function authorizeClient($email, $plainTextPassword): ?Client
    {
        $client = $this->clientRepository->findOneBy(['email' => $email, 'status' => Client::ACTIVE]);

        $authorized = $this->di['auth']->authorizeUser($client, $plainTextPassword);

        return $authorized instanceof Client ? $authorized : null;
    }

    public function sendEmailConfirmationForClient(Client $client): void
    {
        $clientId = (int) $client->getId();
        $expectedEmail = $client->getEmail();

        try {
            if ($expectedEmail === null) {
                return;
            }

            $link = $this->generateEmailConfirmationLink($clientId, $expectedEmail);
            if ($link === null) {
                return;
            }

            $email = [];
            $email['to_client'] = $clientId;
            $email['code'] = 'mod_client_confirm';
            $email['require_email_confirmation'] = true;
            $email['email_confirmation_link'] = $link;
            $email['send_now'] = true;

            $emailService = $this->di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $this->di['logger']->withChannel('email')->error('Failed to send email confirmation email', ['exception' => $exc]);
        }
    }

    public function canChangeEmail(Client $client, $email): bool
    {
        $config = $this->di['mod_config']('client');

        if (
            $client->getEmail() != $email
            && isset($config['disable_change_email'])
            && $config['disable_change_email']
        ) {
            throw new InformationException('Email address cannot be changed');
        }

        return true;
    }

    public function checkExtraRequiredFields(array $checkArr): void
    {
        $config = $this->di['mod_config']('client');
        $required = $config['required'] ?? [];
        foreach ($required as $field) {
            if (!isset($checkArr[$field]) || empty($checkArr[$field])) {
                $name = ucwords(str_replace('_', ' ', $field));

                throw new InformationException('Field :field cannot be empty', [':field' => $name]);
            }
        }
    }

    public function checkCustomFields(array $checkArr): void
    {
        $config = $this->di['mod_config']('client');
        $customFields = $config['custom_fields'] ?? [];
        foreach ($customFields as $cFieldName => $cField) {
            $active = isset($cField['active']) && $cField['active'];
            $required = isset($cField['required']) && $cField['required'];
            if ($active && $required) {
                if (!isset($checkArr[$cFieldName]) || empty($checkArr[$cFieldName])) {
                    $name = isset($cField['title']) && !empty($cField['title']) ? $cField['title'] : ucwords(str_replace('_', ' ', $cFieldName));

                    throw new InformationException('Field :field cannot be empty', [':field' => $name]);
                }
            }
        }
    }

    public function resolveDocumentNumber(?Client $client): ?string
    {
        if (!$client instanceof Client) {
            return null;
        }

        $config = $this->di['mod_config']('client');
        $customFields = $config['custom_fields'] ?? [];

        $keywords = ['passport', 'document', 'identity', 'id number'];

        foreach (range(1, 20) as $i) {
            $fieldName = 'custom_' . $i;
            $fieldConfig = $customFields[$fieldName] ?? null;
            if (!is_array($fieldConfig) || !($fieldConfig['active'] ?? false)) {
                continue;
            }
            $title = strtolower((string) ($fieldConfig['title'] ?? ''));
            if ($title === '' || !array_filter($keywords, fn ($k): bool => str_contains($title, (string) $k))) {
                continue;
            }
            $value = $client->{'getCustom' . $i}();
            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    public function exportCSV(array $headers): Response
    {
        if ($headers) {
            $headers = array_values(array_intersect(self::EXPORTABLE_COLUMNS, $headers));
        }

        if (!$headers) {
            $headers = self::DEFAULT_EXPORT_COLUMNS;
        }

        return $this->di['csv_response_factory']->create('client', 'clients.csv', $headers);
    }

    /**
     * Confirm password reset action.
     *
     * @return bool|int
     *
     * @throws InformationException
     */
    public function password_reset_valid($data)
    {
        $required = [
            'hash' => 'Hash required',
        ];
        $request = $this->di['request'] ?? null;
        $ip = $request instanceof Request ? $request->getClientIp() : null;
        $this->di['event_dispatcher']->dispatch(new BeforeClientPasswordResetEvent($ip));
        $this->di['validator']->checkRequiredParamsForArray($required, $data);

        $reset = $this->clientPasswordResetRepository->findOneByHash($data['hash']);
        if (!$reset instanceof ClientPasswordReset) {
            throw new InformationException('The link has expired or you have already reset your password.');
        }

        $client = $reset->getClient();
        if (!$client instanceof Client) {
            throw new InformationException('The link has expired or you have already reset your password.');
        }

        if (strtotime((string) $reset->getCreatedAt()?->format('Y-m-d H:i:s')) - time() + PasswordResetLifetime::secondsFromDi($this->di) < 0) {
            return false;
        }

        return $client->getId();
    }

    /** Prune stored reset requests after their configured lifetime. */
    public function expirePasswordReminders(): void
    {
        $this->clientPasswordResetRepository
            ->createQueryBuilder('r')
            ->delete()
            ->where('r.createdAt < :cutoff')
            ->setParameter('cutoff', new \DateTimeImmutable(sprintf('-%d seconds', PasswordResetLifetime::secondsFromDi($this->di))))
            ->getQuery()
            ->execute();
    }
}
