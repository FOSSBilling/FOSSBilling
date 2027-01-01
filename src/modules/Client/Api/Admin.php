<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

/**
 * Client management.
 */

namespace Box\Mod\Client\Api;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Client\Entity\ClientGroup;
use Box\Mod\Client\Entity\ClientGroupMembership;
use Box\Mod\Client\Entity\ClientPasswordReset;
use Box\Mod\Client\Event\AfterAdminClientDeleteEvent;
use Box\Mod\Client\Event\AfterAdminClientPasswordChangeEvent;
use Box\Mod\Client\Event\AfterAdminClientUpdateEvent;
use Box\Mod\Client\Event\BeforeAdminClientDeleteEvent;
use Box\Mod\Client\Event\BeforeAdminClientPasswordChangeEvent;
use Box\Mod\Client\Event\BeforeAdminClientUpdateEvent;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Pagination\Options;
use FOSSBilling\Core\Validation\Api\RequiredParams;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Locales;

class Admin extends \FOSSBilling\Core\Api\AbstractApi
{
    /**
     * Get a list of clients.
     *
     * @param array $data filtering options
     *
     * @optional string $sort - sort column: 'id', 'email', 'first_name', 'last_name', 'company', 'status', 'created_at' or 'updated_at'
     * @optional string $direction - sort direction: 'ASC' or 'DESC'
     *
     * @return array list of clients in a paginated manner
     */
    public function get_list($data)
    {
        $this->checkPermissions('client', 'view');

        $service = $this->getService();
        $repository = $service->getClientRepository();
        $queryBuilder = $repository->getSearchQueryBuilder($data);
        $pager = $this->getDi()['pager']->paginateDoctrineQuery(
            $queryBuilder,
            Options::fromArray($data),
            $this->getIdentity(),
        );

        $context = $repository->getListContext(array_column($pager['list'], 'id'));
        $clientIds = array_map(intval(...), array_column($pager['list'], 'id'));
        $reserved = $this->getDi()['mod_service']('Invoice')->getReservedCreditForClients($clientIds);

        foreach ($pager['list'] as $key => $clientArr) {
            $clientContext = $context[(int) $clientArr['id']] ?? ['balance' => 0.0, 'group' => null];
            $pager['list'][$key]['balance'] = round($clientContext['balance'] - ($reserved[(int) $clientArr['id']] ?? 0.0), 2);
            $pager['list'][$key]['group'] = $clientContext['group'];
        }

        return $pager;
    }

    /**
     * Get client ID/name pairs.
     *
     * @param array $data Filtering options
     *
     * @return array List of client ID/name pairs
     */
    public function get_pairs($data)
    {
        $this->checkPermissions('client', 'view');

        $service = $this->getDi()['mod_service']('client');

        return $service->getPairs($data);
    }

    /**
     * Get client by id or email. Email is also unique in database.
     *
     * @optional string $email - client email
     *
     * @return array - client details
     */
    public function get($data)
    {
        $this->checkPermissions('client', 'view');

        $service = $this->getService();
        $client = $service->get($data);
        $includeSensitive = $this->getDi()['mod_service']('Staff')->hasPermission(null, 'client', 'manage_api_keys');

        return $service->toApiArray($client, true, $this->getIdentity(), $includeSensitive);
    }

    /**
     * Login to clients area with client id.
     *
     * @optional bool $strip_admin_identity - Also remove the admin identity from the current
     *                                        session, in the same request that sets the client
     *                                        identity. Without this, impersonating a client and
     *                                        then dropping admin access requires a second,
     *                                        separate API call — which is unsafe with session ID
     *                                        rotation enabled, since the session ID returned by
     *                                        this call may already be stale by the time the
     *                                        second call uses it, leaving the session in an
     *                                        inconsistent state.
     *
     * @return array - client details
     */
    #[RequiredParams(['id' => 'ID required'])]
    public function login($data)
    {
        $this->checkPermissions('client', 'impersonate_login');

        $client = $this->getDi()['em']->getRepository(Client::class)->find($data['id']) ?? throw new InformationException('Client not found');

        $service = $this->getDi()['mod_service']('client');
        $result = $service->toSessionArray($client);

        $session = $this->getDi()['session'];
        $session->set('client_id', $client->getId());
        $this->getDi()['logger']->info('Logged in as client #{client_id}', ['client_id' => $client->getId()]);

        if (\FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['strip_admin_identity'] ?? false)) {
            $session->destroy('admin');
            $this->getDi()['logger']->info('Stripped admin identity from session after logging in as client #{client_id}', ['client_id' => $client->getId()]);
        }

        return $result;
    }

    /**
     * Creates new client.
     *
     * @optional string $password - client password
     * @optional string $billing_email - optional address for invoice notifications
     * @optional string $auth_type - client authorization type. Default null
     * @optional string $last_name - client last name
     * @optional string $aid - Custom client ID. If you import clients from other systems you can use this field to store the existing customer ID.
     * @optional string $group_id - client group id
     * @optional string $status - client status: "active, suspended, canceled"
     * @optional string $created_at - ISO 8601 date for client creation date
     * @optional string $gender - Gender - values: male|female|nonbinary|other
     * @optional string $country - Country
     * @optional string $city - city
     * @optional string $birthday - Birthday
     * @optional string $company - Company
     * @optional string $company_vat - Company VAT number
     * @optional string $company_number - Company number
     * @optional string $type - Identifies client type: company or individual
     * @optional string $address_1 - Address line 1
     * @optional string $address_2 - Address line 2
     * @optional string $postcode - zip or postcode
     * @optional string $state - country state
     * @optional string $phone - Phone number
     * @optional string $phone_cc - Phone country code
     * @optional string $notes - Notes about client. Visible for admin only
     * @optional string $lang - Client language
     * @optional string $timezone - IANA timezone identifier (e.g. "America/New_York"). Used to localize dates and times shown to the client.
     * @optional string $custom_1 - Custom field 1
     * @optional string $custom_2 - Custom field 2
     * @optional string $custom_3 - Custom field 3
     * @optional string $custom_4 - Custom field 4
     * @optional string $custom_5 - Custom field 5
     * @optional string $custom_6 - Custom field 6
     * @optional string $custom_7 - Custom field 7
     * @optional string $custom_8 - Custom field 8
     * @optional string $custom_9 - Custom field 9
     * @optional string $custom_10 - Custom field 10
     * @optional string $custom_11 - Custom field 11
     * @optional string $custom_12 - Custom field 12
     * @optional string $custom_13 - Custom field 13
     * @optional string $custom_14 - Custom field 14
     * @optional string $custom_15 - Custom field 15
     * @optional string $custom_16 - Custom field 16
     * @optional string $custom_17 - Custom field 17
     * @optional string $custom_18 - Custom field 18
     * @optional string $custom_19 - Custom field 19
     * @optional string $custom_20 - Custom field 20
     *
     * @return int - client id
     */
    #[RequiredParams(['email' => 'Email required', 'first_name' => 'First name is required'])]
    public function create($data)
    {
        $this->checkPermissions('client', 'create');

        $validator = $this->getDi()['validator'];
        $data['email'] = \FOSSBilling\Core\Validation\EmailValidator::validateAndSanitizeEmail($data['email']);
        if (array_key_exists('billing_email', $data)) {
            $data['billing_email'] = empty($data['billing_email'])
                ? null
                : \FOSSBilling\Core\Validation\EmailValidator::validateAndSanitizeEmail($data['billing_email']);
        }
        $data['send_welcome_email'] = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['send_welcome_email'] ?? true, true);

        $service = $this->getService();
        if ($service->emailAlreadyRegistered($data['email'])) {
            throw new InformationException('This email address is already registered.');
        }

        $password = trim((string) ($data['password'] ?? ''));
        $status = $data['status'] ?? Client::ACTIVE;
        if (!$data['send_welcome_email'] && $password === '') {
            throw new InformationException('A password is required when the welcome email is disabled.');
        }

        if ($data['send_welcome_email'] && $status !== Client::ACTIVE) {
            throw new InformationException('Welcome email can only be sent for active clients.');
        }

        if ($password !== '') {
            $validator->isPasswordStrong($data['password']);
        }

        return $service->adminCreateClient($data);
    }

    /**
     * Deletes client from system.
     */
    #[RequiredParams(['id' => 'Client ID is missing'])]
    public function delete($data): bool
    {
        $this->checkPermissions('client', 'delete');

        $id = $data['id'];
        if ((!is_int($id) && !is_string($id)) || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InformationException('Invalid client ID');
        }

        $model = $this->getDi()['em']->getRepository(Client::class)->find((int) $id) ?? throw new InformationException('Client not found');

        $clientId = (int) $model->getId();

        $this->getDi()['event_dispatcher']->dispatch(new BeforeAdminClientDeleteEvent($clientId));

        $this->getService()->remove($model);
        $this->getDi()['event_dispatcher']->dispatch(new AfterAdminClientDeleteEvent($clientId));

        $this->getDi()['logger']->info('Removed client #{client_id}', ['client_id' => $clientId]);

        return true;
    }

    /**
     * Update client profile.
     *
     * @optional string $email - client email
     * @optional string $billing_email - optional address for invoice notifications
     * @optional string $first_name - client first_name
     * @optional string $last_name - client last_name
     * @optional string $status - client status
     * @optional string $aid - Custom client ID. Usually used by import tools to store an existing customer ID.
     * @optional string $gender - Gender - values: male|female|nonbinary|other
     * @optional string $country - Country
     * @optional string $city - city
     * @optional string $birthday - Birthday
     * @optional string $company - Company
     * @optional string $company_vat - Company VAT number
     * @optional string $company_number - Company number
     * @optional string $type - Identifies client type: company or individual
     * @optional string $address_1 - Address line 1
     * @optional string $address_2 - Address line 2
     * @optional string $postcode - zip or postcode
     * @optional string $state - country state
     * @optional string $phone - Phone number
     * @optional string $phone_cc - Phone country code
     * @optional string $lang - Client language
     * @optional string $timezone - IANA timezone identifier (e.g. "America/New_York"). Used to localize dates and times shown to the client.
     * @optional string $notes - Notes about client. Visible for admin only
     * @optional bool $merge_renewals - Renewal merge preference: 1 to always merge, 0 to never merge, empty to inherit the global setting
     * @optional string $custom_1 - Custom field 1
     * @optional string $custom_2 - Custom field 2
     * @optional string $custom_3 - Custom field 3
     * @optional string $custom_4 - Custom field 4
     * @optional string $custom_5 - Custom field 5
     * @optional string $custom_6 - Custom field 6
     * @optional string $custom_7 - Custom field 7
     * @optional string $custom_8 - Custom field 8
     * @optional string $custom_9 - Custom field 9
     * @optional string $custom_10 - Custom field 10
     * @optional string $custom_11 - Custom field 11
     * @optional string $custom_12 - Custom field 12
     * @optional string $custom_13 - Custom field 13
     * @optional string $custom_14 - Custom field 14
     * @optional string $custom_15 - Custom field 15
     * @optional string $custom_16 - Custom field 16
     * @optional string $custom_17 - Custom field 17
     * @optional string $custom_18 - Custom field 18
     * @optional string $custom_19 - Custom field 19
     * @optional string $custom_20 - Custom field 20
     */
    #[RequiredParams(['id' => 'Client ID was not passed'])]
    public function update($data = []): bool
    {
        $this->checkPermissions('client', 'edit_profile');

        $client = $this->getDi()['em']->getRepository(Client::class)->find($data['id']) ?? throw new InformationException('Client not found');

        $service = $this->getDi()['mod_service']('client');

        $emailChanged = isset($data['email']) && $client->getEmail() !== trim((string) $data['email']);
        $emailApprovalChanged = !$emailChanged
            && array_key_exists('email_approved', $data)
            && (bool) $data['email_approved'] !== (bool) $client->getEmailApproved();

        if ($emailChanged || $emailApprovalChanged) {
            $this->checkPermissions('client', 'change_email');
        }

        if (!is_null($data['email'] ?? null)) {
            $data['email'] = \FOSSBilling\Core\Validation\EmailValidator::validateAndSanitizeEmail($data['email']);
            if ($service->emailAlreadyRegistered($data['email'], $client)) {
                throw new InformationException('This email address is already registered.');
            }
        }

        if (array_key_exists('billing_email', $data)) {
            $data['billing_email'] = empty($data['billing_email'])
                ? null
                : \FOSSBilling\Core\Validation\EmailValidator::validateAndSanitizeEmail($data['billing_email']);
        }

        if (!empty($data['birthday'])) {
            $this->getDi()['validator']->isBirthdayValid($data['birthday']);
        }

        if (($data['birthday'] ?? null) === '') {
            unset($data['birthday']);
        }

        $currency = $data['currency'] ?? null;
        if ($currency && $service->canChangeCurrency($client, $currency)) {
            $client->setCurrency($currency);
        }

        $eventInput = $data;
        unset($eventInput['password'], $eventInput['password_confirm']);
        $this->getDi()['event_dispatcher']->dispatch(new BeforeAdminClientUpdateEvent((int) $client->getId(), $eventInput));

        // Special handling for the phone country codes
        $phoneCountryCode = $data['phone_cc'] ?? $client->getPhoneCc();
        if (!empty($phoneCountryCode)) {
            $client->setPhoneCc((string) \FOSSBilling\Core\Validation\PhoneValidator::validatePhoneCC($phoneCountryCode));
        }

        // Special handling for the phone number itself
        $phone = $data['phone'] ?? $client->getPhone();
        if (!empty($phone) && is_string($phone)) {
            $client->setPhone(\FOSSBilling\Core\Validation\PhoneValidator::validatePhoneNumber($phone));
        }

        $previousStatus = $client->getStatus();

        if (!empty($data['country']) && !Countries::exists($data['country'])) {
            throw new InformationException('Invalid country code: :code', [':code' => $data['country']]);
        }

        if (!empty($data['lang']) && !Locales::exists($data['lang'])) {
            throw new InformationException('Invalid locale code: :code', [':code' => $data['lang']]);
        }

        if (array_key_exists('timezone', $data) && $data['timezone'] !== null && $data['timezone'] !== '' && !in_array($data['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new InformationException('Invalid timezone: :tz', [':tz' => $data['timezone']]);
        }

        $simpleFields = [
            'first_name' => 'setFirstName',
            'last_name' => 'setLastName',
            'aid' => 'setAid',
            'gender' => 'setGender',
            'company' => 'setCompany',
            'company_vat' => 'setCompanyVat',
            'address_1' => 'setAddress1',
            'address_2' => 'setAddress2',
            'notes' => 'setNotes',
            'country' => 'setCountry',
            'postcode' => 'setPostcode',
            'state' => 'setState',
            'city' => 'setCity',
            'status' => 'setStatus',
            'company_number' => 'setCompanyNumber',
            'type' => 'setType',
            'lang' => 'setLang',
            'timezone' => 'setTimezone',
            'custom_1' => 'setCustom1',
            'custom_2' => 'setCustom2',
            'custom_3' => 'setCustom3',
            'custom_4' => 'setCustom4',
            'custom_5' => 'setCustom5',
            'custom_6' => 'setCustom6',
            'custom_7' => 'setCustom7',
            'custom_8' => 'setCustom8',
            'custom_9' => 'setCustom9',
            'custom_10' => 'setCustom10',
            'custom_11' => 'setCustom11',
            'custom_12' => 'setCustom12',
            'custom_13' => 'setCustom13',
            'custom_14' => 'setCustom14',
            'custom_15' => 'setCustom15',
            'custom_16' => 'setCustom16',
            'custom_17' => 'setCustom17',
            'custom_18' => 'setCustom18',
            'custom_19' => 'setCustom19',
            'custom_20' => 'setCustom20',
        ];

        if (array_key_exists('email', $data) && !$emailChanged) {
            $client->setEmail($data['email']);
        }

        foreach ($simpleFields as $field => $setter) {
            if (array_key_exists($field, $data)) {
                $client->{$setter}($data[$field]);
            }
        }

        if (array_key_exists('group_ids', $data)) {
            $groupIds = array_values(array_filter(
                (array) ($data['group_ids'] ?? []),
                static fn (mixed $groupId): bool => $groupId !== '' && $groupId !== null
            ));
            foreach ($groupIds as $groupId) {
                if (filter_var($groupId, FILTER_VALIDATE_INT) === false || (int) $groupId <= 0) {
                    throw new InformationException('Invalid client group ID: :id', [':id' => $groupId]);
                }
            }

            $this->getService()->setClientGroupIds($client, $groupIds);
        }

        if (!$emailChanged && array_key_exists('email_approved', $data)) {
            $client->setEmailApproved((bool) $data['email_approved']);
        }

        if (array_key_exists('tax_exempt', $data)) {
            $client->setTaxExempt((bool) $data['tax_exempt']);
        }

        if (array_key_exists('merge_renewals', $data)) {
            $mergeRenewals = $data['merge_renewals'];
            $client->setMergeRenewals($mergeRenewals === null || $mergeRenewals === '' ? null : \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($mergeRenewals));
        }

        if (array_key_exists('birthday', $data) && $data['birthday'] !== null && $data['birthday'] !== '') {
            $client->setBirthday(new \DateTimeImmutable($data['birthday']));
        } elseif (array_key_exists('birthday', $data)) {
            $client->setBirthday(null);
        }

        if (array_key_exists('created_at', $data) && $data['created_at'] !== null && $data['created_at'] !== '') {
            $client->setCreatedAt(new \DateTimeImmutable($data['created_at']));
        } elseif (array_key_exists('created_at', $data)) {
            $client->setCreatedAt(null);
        }

        if (array_key_exists('billing_email', $data)) {
            $client->setBillingEmail($data['billing_email']);
        }

        $confirmationRequired = false;
        $em = $this->getDi()['em'];
        $em->wrapInTransaction(function () use ($client, $data, $emailChanged, $em, $service, &$confirmationRequired): void {
            if ($emailChanged) {
                $confirmationRequired = $service->applyEmailChange($client, $data['email']);
            }

            if ($client->getStatus() !== Client::ACTIVE) {
                $client->setApiToken(null);
            }

            $em->persist($client);
            $em->flush();
        });

        if ($confirmationRequired) {
            $service->sendEmailConfirmationForClient($client);
        }

        if ($client->getStatus() !== Client::ACTIVE && $previousStatus === Client::ACTIVE) {
            $profileService = $this->getDi()['mod_service']('profile');
            $profileService->invalidateSessions('client', (int) $client->getId());
        }

        $this->getDi()['event_dispatcher']->dispatch(new AfterAdminClientUpdateEvent((int) $client->getId()));

        $this->getDi()['logger']->info('Updated client #{client_id} profile', ['client_id' => $client->getId()]);

        return true;
    }

    /**
     * Change client password.
     */
    #[RequiredParams(['id' => 'ID required', 'password' => 'Password required', 'password_confirm' => 'Password confirmation required'])]
    public function change_password(array $data): bool
    {
        $this->checkPermissions('client', 'change_password');

        $this->getDi()['validator']->passwordsMatch($data);

        $this->getDi()['validator']->isPasswordStrong($data['password']);

        $client = $this->getDi()['em']->getRepository(Client::class)->find($data['id']) ?? throw new InformationException('Client not found');

        $this->getDi()['event_dispatcher']->dispatch(new BeforeAdminClientPasswordChangeEvent((int) $client->getId()));

        $this->getDi()['em']->getRepository(ClientPasswordReset::class)->changePassword($client, $this->getDi()['password']->hashIt($data['password']));

        $profileService = $this->getDi()['mod_service']('profile');
        $profileService->invalidateSessions('client', (int) $data['id']);

        $this->getDi()['event_dispatcher']->dispatch(new AfterAdminClientPasswordChangeEvent((int) $client->getId()));

        $this->getDi()['logger']->info('Changed client #{client_id} password', ['client_id' => $client->getId()]);

        return true;
    }

    /**
     * Returns list of client payments.
     *
     * @optional string $sort - sort column: 'id', 'amount', 'description', 'created_at' or 'updated_at'
     * @optional string $direction - sort direction: 'ASC' or 'DESC'
     *
     * @return array
     */
    public function balance_get_list($data)
    {
        $this->checkPermissions('client', 'manage_balance');

        $service = $this->getDi()['mod_service']('Client', 'Balance');

        return $service->getList($data);
    }

    /**
     * Remove row from clients balance.
     */
    #[RequiredParams(['id' => 'Client ID was not passed'])]
    public function balance_delete($data): bool
    {
        $this->checkPermissions('client', 'manage_balance');

        $model = $this->getDi()['em']->getRepository(ClientBalance::class)->find($data['id']) ?? throw new InformationException('Balance line not found');

        if ($model->getType() === ClientBalance::TYPE_PAYPAL_DEFERRED || str_starts_with($model->getType() ?? '', ClientBalance::TYPE_PAYPAL_DEFERRED_REFUND_PREFIX)) {
            throw new InformationException('Gateway receipt balance entries cannot be deleted. Add a separate adjustment instead.');
        }

        $id = $model->getId();
        $client_id = $model->getClient()?->getId();
        $amount = $model->getAmount();

        $this->getDi()['em']->remove($model);
        $this->getDi()['em']->flush();

        $this->getDi()['logger']->info('Removed line {id} from client #{client_id} balance for {amount}', ['id' => $id, 'client_id' => $client_id, 'amount' => $amount]);

        return true;
    }

    /**
     * Adds funds to clients balance.
     *
     * @optional string $type - Related item type
     * @optional string $rel_id - Related item id
     */
    #[RequiredParams(['id' => 'Client ID required', 'amount' => 'Amount is required', 'description' => 'Description is required'])]
    public function balance_add_funds($data): bool
    {
        $this->checkPermissions('client', 'manage_balance');

        $client = $this->getDi()['em']->getRepository(Client::class)->find($data['id']) ?? throw new InformationException('Client not found');

        $service = $this->getDi()['mod_service']('client');
        $service->addFunds($client, $data['amount'], $data['description'], $data);

        return true;
    }

    /**
     * Remove password reminders which were not confirmed within the configured lifetime.
     */
    public function batch_expire_password_reminders(): bool
    {
        $this->checkPermissions('client', 'delete');

        $service = $this->getDi()['mod_service']('client');
        $expired = $service->getExpiredPasswordReminders();
        foreach ($expired as $model) {
            $this->getDi()['em']->remove($model);
        }
        $this->getDi()['em']->flush();

        $this->getDi()['logger']->info('Executed action to delete expired clients password reminders');

        return true;
    }

    /**
     * Get list of clients logins history.
     *
     * @optional int $client_id - filter by client
     * @optional string $sort - sort by one of: id, ip, created_at
     * @optional string $direction - sort direction: ASC or DESC
     *
     * @return array
     */
    public function login_history_get_list($data)
    {
        $this->checkPermissions('client', 'view_login_history');

        [$q, $params] = $this->getService()->getHistorySearchQuery($data);
        $pager = $this->getDi()['pager']->getPaginatedResultSet($q, $params, Options::fromArray($data));

        foreach ($pager['list'] as $key => $item) {
            $pager['list'][$key] = [
                'id' => $item['id'],
                'ip' => $item['ip'],
                'created_at' => DateTimeFormat::format($item['created_at']),
                'client' => [
                    'id' => $item['client_id'],
                    'first_name' => $item['first_name'],
                    'last_name' => $item['last_name'],
                    'email' => $item['email'],
                ],
            ];
        }

        return $pager;
    }

    /**
     * Return client statuses with counter.
     *
     * @return array
     */
    public function get_statuses($data)
    {
        $this->checkPermissions('client', 'view');

        $service = $this->getDi()['mod_service']('client');

        return $service->counter();
    }

    /**
     * Return client groups. Id and title pairs.
     *
     * @return array
     */
    public function group_get_pairs($data)
    {
        $this->checkPermissions('client', 'view');

        $service = $this->getDi()['mod_service']('client');

        return $service->getGroupPairs();
    }

    /**
     * Create new clients group.
     *
     * @return int $id - newly created group id
     */
    #[RequiredParams(['title' => 'Group title is missing'])]
    public function group_create($data)
    {
        $this->checkPermissions('client', 'manage_groups');

        return $this->getService()->createGroup($data);
    }

    /**
     * Update client group.
     *
     * @optional string $title - new group title
     */
    #[RequiredParams(['id' => 'Group ID is missing'])]
    public function group_update($data): bool
    {
        $this->checkPermissions('client', 'manage_groups');

        $model = $this->getDi()['em']->getRepository(ClientGroup::class)->find($data['id']) ?? throw new InformationException('Group not found');

        $model->setTitle($data['title'] ?? $model->getTitle());
        $this->getDi()['em']->persist($model);
        $this->getDi()['em']->flush();

        return true;
    }

    /**
     * Delete client group.
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Group ID is missing'])]
    public function group_delete($data)
    {
        $this->checkPermissions('client', 'manage_groups');

        $model = $this->getDi()['em']->getRepository(ClientGroup::class)->find($data['id']) ?? throw new InformationException('Group not found');

        $memberships = $this->getDi()['em']->getRepository(ClientGroupMembership::class)->findBy(['clientGroup' => $model]);

        if (\FOSSBilling\Core\Utils\Arr::safeCount($memberships) > 0) {
            throw new InformationException('Group has clients assigned. Please reassign them first.');
        }

        return $this->getService()->deleteGroup($model);
    }

    /**
     * Get client group details.
     */
    #[RequiredParams(['id' => 'Group ID is missing'])]
    public function group_get($data): array
    {
        $this->checkPermissions('client', 'manage_groups');

        $model = $this->getDi()['em']->getRepository(ClientGroup::class)->find($data['id']) ?? throw new InformationException('Group not found');

        return [
            'id' => $model->getId(),
            'title' => $model->getTitle(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
        ];
    }

    /**
     * Deletes clients with given IDs.
     */
    #[RequiredParams(['ids' => 'IDs were not passed'])]
    public function batch_delete($data): bool
    {
        $this->checkPermissions('client', 'bulk_delete');

        foreach ($data['ids'] as $id) {
            $this->delete(['id' => $id]);
        }

        return true;
    }

    public function export_csv($data): Response
    {
        $this->checkPermissions('client', 'view');
        $this->checkPermissions('client', 'export');

        $data['headers'] ??= [];

        return $this->getService()->exportCSV($data['headers']);
    }
}
