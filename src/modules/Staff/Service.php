<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Staff;

use Box\Mod\Activity\Entity\ActivityAdminHistory;
use Box\Mod\Client\Event\AfterClientSignUpEvent;
use Box\Mod\Order\Event\AfterAdminOrderSuspendEvent;
use Box\Mod\Order\Event\AfterClientOrderCreateEvent;
use Box\Mod\Staff\Entity\Admin;
use Box\Mod\Staff\Entity\AdminGroup;
use Box\Mod\Staff\Entity\AdminGroupMember;
use Box\Mod\Staff\Entity\AdminPasswordReset;
use Box\Mod\Staff\Event\AdminLoginFailedEvent;
use Box\Mod\Staff\Event\AfterAdminLoginEvent;
use Box\Mod\Staff\Event\AfterAdminStaffCreateEvent;
use Box\Mod\Staff\Event\AfterAdminStaffDeleteEvent;
use Box\Mod\Staff\Event\AfterAdminStaffPasswordChangeEvent;
use Box\Mod\Staff\Event\AfterAdminStaffUpdateEvent;
use Box\Mod\Staff\Event\BeforeAdminLoginEvent;
use Box\Mod\Staff\Event\BeforeAdminStaffCreateEvent;
use Box\Mod\Staff\Event\BeforeAdminStaffDeleteEvent;
use Box\Mod\Staff\Event\BeforeAdminStaffPasswordChangeEvent;
use Box\Mod\Staff\Event\BeforeAdminStaffUpdateEvent;
use Box\Mod\Staff\Repository\AdminGroupMemberRepository;
use Box\Mod\Staff\Repository\AdminGroupRepository;
use Box\Mod\Staff\Repository\AdminPasswordResetRepository;
use Box\Mod\Staff\Repository\AdminRepository;
use Box\Mod\Support\Entity\Helpdesk;
use Box\Mod\Support\Entity\SupportTicket;
use Box\Mod\Support\Event\AfterTicketClosedEvent;
use Box\Mod\Support\Event\AfterTicketOpenedEvent;
use Box\Mod\Support\Event\AfterTicketRepliedEvent;
use Box\Mod\Support\Event\TicketActorRole;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\I18n\I18n;
use FOSSBilling\Core\Pagination\Options;
use FOSSBilling\Core\SortOptions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class Service implements InjectionAwareInterface
{
    private array $permissionCache = [];

    private AdminGroupRepository $adminGroupRepository;
    private AdminGroupMemberRepository $adminGroupMemberRepository;
    private AdminPasswordResetRepository $adminPasswordResetRepository;

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        $this->adminGroupRepository = $di['em']->getRepository(AdminGroup::class);
        $this->adminGroupMemberRepository = $di['em']->getRepository(AdminGroupMember::class);
        $this->adminPasswordResetRepository = $di['em']->getRepository(AdminPasswordReset::class);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getAdminGroupRepository(): AdminGroupRepository
    {
        return $this->adminGroupRepository;
    }

    public function getAdminGroupMemberRepository(): AdminGroupMemberRepository
    {
        return $this->adminGroupMemberRepository;
    }

    private function getPermissionsFromCache(int|string $memberId): ?array
    {
        $cacheKey = (string) $memberId;

        if (!array_key_exists($cacheKey, $this->permissionCache)) {
            return null;
        }

        return is_array($this->permissionCache[$cacheKey]) ? $this->permissionCache[$cacheKey] : [];
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View staff details'),
                'description' => __trans('Allows the staff member to view staff account details and listings.'),
            ],
            'create_and_edit_staff' => [
                'type' => 'bool',
                'display_name' => __trans('Create and edit staff members'),
                'description' => __trans('Allows the staff member to create and edit :type: accounts.', [':type:' => __trans('staff')]),
            ],
            'delete_staff' => [
                'type' => 'bool',
                'display_name' => __trans('Delete staff members'),
                'description' => __trans('Allows the staff member to delete :type: accounts.', [':type:' => __trans('staff')]),
            ],
            'reset_staff_password' => [
                'type' => 'bool',
                'display_name' => __trans('Reset staff passwords'),
                'description' => __trans('Allows the staff member to perform password resets on :type: accounts.', [':type:' => __trans('staff')]),
            ],
            'manage_groups' => [
                'type' => 'bool',
                'display_name' => __trans('Manage groups'),
                'description' => __trans('Allows the staff member to manage staff member groups.'),
            ],
            'manage_settings' => [
                'type' => 'bool',
                'display_name' => __trans('Manage settings'),
                'description' => __trans('Allows the staff member to manage system settings.'),
            ],
        ];
    }

    public function login($email, $password, $ip): array
    {
        $this->di['event_dispatcher']->dispatch(new BeforeAdminLoginEvent($ip));

        $model = $this->authorizeAdmin($email, $password);
        if (!$model instanceof Admin) {
            $this->di['event_dispatcher']->dispatch(new AdminLoginFailedEvent($ip));

            throw new \FOSSBilling\Core\Exception\InformationException('Check your login details', null, 403);
        }

        $this->di['event_dispatcher']->dispatch(new AfterAdminLoginEvent((int) $model->getId(), $ip));

        $result = [
            'id' => $model->getId(),
            'email' => $model->getEmail(),
            'name' => $model->getName(),
        ];

        $this->di['session']->regenerateId();
        $this->di['session']->set('admin', $result);

        $this->di['logger']->info('Staff member {admin_id} logged in', ['admin_id' => $model->getId()]);

        return $result;
    }

    public function getPairs(array $data = [])
    {
        $limit = (int) ($data['per_page'] ?? 30);

        $sql = 'SELECT id, name FROM admin WHERE 1';
        $params = [];

        if (!empty($data['search'])) {
            $sql .= ' AND (name LIKE :search OR email LIKE :search)';
            $params['search'] = '%' . $data['search'] . '%';
        }

        $sql .= sprintf(' ORDER BY name ASC LIMIT %u', $limit);

        return $this->di['em']->getConnection()->fetchAllKeyValue($sql, $params);
    }

    public function getPermissions($member_id): array
    {
        $cachedPermissions = $this->getPermissionsFromCache($member_id);

        if (!is_null($cachedPermissions)) {
            return $cachedPermissions;
        }

        $permissions = $this->adminGroupMemberRepository->getPermissionsForAdmin((int) $member_id);

        $this->permissionCache[(string) $member_id] = $permissions;

        return $permissions;
    }

    /**
     * Determines if a staff member has the required permissions.
     *
     * @param Admin|null  $member     The entity for the staff member to check. If you pass null, FOSSBilling will automatically get the currently authenticated staff member.
     * @param string      $module     what module to check permission for
     * @param string|null $key        the permission key for the associated module
     * @param mixed       $constraint if the permission key allows for multiple options, specify the one you want to use as a constraint here
     */
    public function hasPermission(?Admin $member, string $module, ?string $key = null, mixed $constraint = null): bool
    {
        $alwaysAllowed = ['index', 'dashboard', 'profile'];

        $member ??= $this->getLoggedInAdminOrCronAdmin();

        if ($member->isCron() || in_array($module, $alwaysAllowed)) {
            return true;
        }

        if ($this->isSuperAdministrator($member->getId())) {
            return true;
        }

        $extensionService = $this->di['mod_service']('Extension');
        $modulePermissions = $extensionService->getSpecificModulePermissions($module);
        $permissions = $this->getPermissions($member->getId());
        $canAlwaysAccess = $modulePermissions['can_always_access'] ?? false;

        if (!$canAlwaysAccess) {
            // They have no permissions or don't have any access to that module
            if (
                empty($permissions)
                || !array_key_exists($module, $permissions)
                || !is_array($permissions[$module])
                || !($permissions[$module]['access'] ?? false)
            ) {
                return false;
            }
        }

        if (!is_null($key)) {
            $modulePermissions = $permissions[$module] ?? [];

            if (!is_array($modulePermissions) || !array_key_exists($key, $modulePermissions)) {
                return false;
            }

            if (!is_null($constraint)) {
                return $modulePermissions[$key] === $constraint;
            }

            return (bool) $modulePermissions[$key];
        }

        return true;
    }

    /**
     * Acts as an alias to `hasPermission`, but it'll also throw an exception stating the staff member doesn't have permission if they don't.
     *
     * @param string      $module     what module to check permission for
     * @param string|null $key        the permission key for the associated module
     * @param mixed       $constraint if the permission key allows for multiple options, specify the one you want to use as a constraint here
     * @param Admin|null  $member     the staff member to check permissions for, or null to use the currently logged-in staff member
     */
    public function checkPermissionsAndThrowException(string $module, ?string $key = null, mixed $constraint = null, ?Admin $member = null): void
    {
        if (!$this->hasPermission($member, $module, $key, $constraint)) {
            $requiredPermission = is_null($key) ? $module : "{$module}.{$key}";

            throw new \FOSSBilling\Core\Exception\InformationException("You need the \"{$requiredPermission}\" permission to perform this action", [], 403);
        }
    }

    #[AsEventListener]
    public function notifyStaffAfterClientOrderCreate(AfterClientOrderCreateEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Staff service must be initialized before handling events.');

        try {
            $orderModel = $di['em']->getRepository(\Box\Mod\Order\Entity\Order::class)->find($event->orderId);
            if (!$orderModel instanceof \Box\Mod\Order\Entity\Order) {
                return;
            }
            $orderTicketService = $di['mod_service']('order');
            $order = $orderTicketService->toApiArray($orderModel, true);

            $email = [];
            $email['to_staff'] = true;
            $email['code'] = 'mod_staff_client_order';
            $email['order'] = $order;
            $emailService = $di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $di['logger']->withChannel('email')->error('Failed to send staff order notification email', ['exception' => $exc]);
        }
    }

    #[AsEventListener]
    public function notifyStaffAfterOrderSuspend(AfterAdminOrderSuspendEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Staff service must be initialized before handling events.');

        try {
            $order = $di['em']->getRepository(\Box\Mod\Order\Entity\Order::class)->find($event->orderId);
            if (!$order instanceof \Box\Mod\Order\Entity\Order) {
                throw new \FOSSBilling\Core\Exception\BaseException('Order not found');
            }

            $orderService = $di['mod_service']('order');
            $emailService = $di['mod_service']('email');
            $emailService->sendTemplate([
                'to_staff' => true,
                'code' => 'mod_staff_order_suspended',
                'order' => $orderService->toApiArray($order, false),
            ]);
        } catch (\Throwable $exception) {
            $di['logger']->withChannel('email')->error('Failed to send staff order suspension notification email', [
                'exception' => $exception,
            ]);
        }
    }

    #[AsEventListener]
    public function notifyStaffAfterTicketOpened(AfterTicketOpenedEvent $event): void
    {
        if ($event->actor === TicketActorRole::ADMIN) {
            return;
        }

        $di = $this->di ?? throw new \LogicException('The Staff service dependency injection container has not been set.');

        try {
            $supportTicketService = $di['mod_service']('support');
            $ticketModel = $supportTicketService->getTicketById($event->ticketId);
            $ticket = self::getTicketEmailVars($di, $ticketModel);

            $helpdeskId = $ticketModel->getSupportHelpdeskId();
            $helpdeskModel = $helpdeskId !== null ? $di['em']->getRepository(Helpdesk::class)->find($helpdeskId) : null;
            $emailService = $di['mod_service']('email');
            if ($helpdeskModel instanceof Helpdesk && !empty($helpdeskModel->getEmail())) {
                $email = [];
                $email['to'] = $helpdeskModel->getEmail();
                $email['code'] = 'mod_support_helpdesk_ticket_open';
                $email['ticket'] = $ticket;
                $emailService->sendTemplate($email);

                return;
            }

            $email = [];
            $email['to_staff'] = true;
            $email['code'] = 'mod_staff_ticket_open';
            $email['ticket'] = $ticket;
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $di['logger']->withChannel('email')->error('Failed to send staff ticket notification email', ['exception' => $exc]);
        }
    }

    #[AsEventListener]
    public function notifyStaffAfterTicketReplied(AfterTicketRepliedEvent $event): void
    {
        if ($event->actor === TicketActorRole::ADMIN) {
            return;
        }

        $di = $this->di ?? throw new \LogicException('The Staff service dependency injection container has not been set.');

        try {
            $supportTicketService = $di['mod_service']('support');
            $ticketModel = $supportTicketService->getTicketById($event->ticketId);
            $ticket = self::getTicketEmailVars($di, $ticketModel);

            $email = [];
            $email['to_staff'] = true;
            $email['code'] = 'mod_staff_ticket_reply';
            $email['ticket'] = $ticket;

            $emailService = $di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $di['logger']->withChannel('email')->error('Failed to send staff ticket reply notification email', ['exception' => $exc]);
        }
    }

    #[AsEventListener]
    public function notifyStaffAfterTicketClosed(AfterTicketClosedEvent $event): void
    {
        if ($event->actor === TicketActorRole::ADMIN) {
            return;
        }

        $di = $this->di ?? throw new \LogicException('The Staff service dependency injection container has not been set.');

        try {
            $supportTicketService = $di['mod_service']('support');
            $ticketModel = $supportTicketService->getTicketById($event->ticketId);
            $ticket = self::getTicketEmailVars($di, $ticketModel);
            $email = [];
            $email['to_staff'] = true;
            $email['code'] = 'mod_staff_ticket_close';
            $email['ticket'] = $ticket;

            $emailService = $di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $di['logger']->withChannel('email')->error('Failed to send staff ticket close notification email', ['exception' => $exc]);
        }
    }

    private static function getTicketEmailVars(\Pimple\Container $di, SupportTicket $ticketModel): array
    {
        $ticket = $di['mod_service']('support')->toApiArray($ticketModel, true);
        $ticket['priority'] = $ticketModel->getPriority();

        $clientId = $ticketModel->getClientId();
        if ($clientId !== null) {
            $clientService = $di['mod_service']('client');

            try {
                $client = $clientService->get(['id' => $clientId]);
            } catch (\FOSSBilling\Core\Exception\InformationException) {
                return $ticket;
            }
            $clientDetails = $clientService->toApiArray($client);
            $ticket['client'] = array_intersect_key($clientDetails, array_flip([
                'id',
                'email',
                'first_name',
                'last_name',
            ]));
        }

        return $ticket;
    }

    #[AsEventListener]
    public function onAfterClientSignUp(AfterClientSignUpEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Staff service must be initialized before handling events.');

        try {
            $clientService = $di['mod_service']('client');

            $email = [];
            $email['to_staff'] = true;
            $email['code'] = 'mod_staff_client_signup';
            $client = $clientService->get(['id' => $event->clientId]);
            $email['c'] = $clientService->toApiArray($client);
            $emailService = $di['mod_service']('email');
            $emailService->sendTemplate($email);
        } catch (\Exception $exc) {
            $di['logger']->withChannel('email')->error('Failed to send staff client signup notification email', ['exception' => $exc]);
        }
    }

    public function getList($data)
    {
        [$query, $params] = $this->getSearchQuery($data);

        return $this->di['pager']->getPaginatedResultSet($query, $params, Options::fromArray($data));
    }

    public function getSearchQuery($data): array
    {
        // `admin` also holds `pass` and `api_token` - list columns explicitly instead of
        // `SELECT *` so listing never exposes them.
        $query = 'SELECT id, system_name, email, name, signature, status, timezone, created_at, updated_at FROM admin';

        $id = $data['id'] ?? null;
        $search = $data['search'] ?? null;
        $status = $data['status'] ?? null;
        $no_cron = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['no_cron'] ?? null, true);

        $where = [];
        $bindings = [];

        if ($id !== null && $id !== '') {
            $where[] = 'id = :id';
            $bindings['id'] = (int) $id;
        }

        if ($search) {
            $search = "%$search%";
            $where[] = '(name LIKE :name OR email LIKE :email )';
            $bindings['name'] = $search;
            $bindings['email'] = $search;
        }

        if ($status) {
            $where[] = 'status = :status';
            $bindings['status'] = $status;
        }

        if ($no_cron) {
            $where[] = '(system_name IS NULL OR system_name != :system_name)';
            $bindings['system_name'] = Admin::SYSTEM_CRON;
        }

        if (!empty($where)) {
            $query = $query . ' WHERE ' . implode(' AND ', $where);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'id',
            'email' => 'email',
            'name' => 'name',
            'status' => 'status',
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
        ]);
        $orderBy = $sort->toOrderByClause('id') ?? 'id ASC';
        $query .= " ORDER BY {$orderBy}";

        return [$query, $bindings];
    }

    public function getCronAdmin(): Admin
    {
        $cron = $this->getAdminRepository()->findOneBy(['systemName' => Admin::SYSTEM_CRON]);
        if ($cron instanceof Admin) {
            return $cron;
        }

        $cronEmail = \FOSSBilling\Core\Security\Credential::generatePassword() . '@' . \FOSSBilling\Core\Security\Credential::generatePassword() . '.com';
        $cronEmail = filter_var($cronEmail, FILTER_SANITIZE_EMAIL);

        $cronPass = $this->di['password']->hashIt(\FOSSBilling\Core\Security\Credential::generatePassword(256, true));

        // Two cron runs can race to create the cron admin. Insert via the DBAL
        // connection (not an ORM flush) so a constraint violation doesn't close the
        // EntityManager for the rest of this cron run; on conflict, re-read the
        // winner's row below.
        $now = date('Y-m-d H:i:s');
        $connection = $this->di['em']->getConnection();

        try {
            $connection->insert('admin', [
                'system_name' => Admin::SYSTEM_CRON,
                'email' => $cronEmail,
                'pass' => $cronPass,
                'name' => 'System Cron Job',
                'signature' => '',
                'status' => Admin::STATUS_ACTIVE,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created the cron admin; fall through to re-read it.
        }

        $cron = $this->getAdminRepository()->findOneBy(['systemName' => Admin::SYSTEM_CRON]);
        if ($cron instanceof Admin) {
            return $cron;
        }

        throw new \FOSSBilling\Core\Exception\BaseException('The cron administrator account could not be created');
    }

    public function toApiArray(Admin $model, $deep = false): array
    {
        $data = [
            'id' => $model->getId(),
            'email' => $model->getEmail(),
            'name' => $model->getName(),
            'system_name' => $model->getSystemName(),
            'status' => $model->getStatus(),
            'signature' => $model->getSignature(),
            'timezone' => $model->getTimezone(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
        ];

        $data['groups'] = array_map(
            static fn (AdminGroup $group): array => $group->toApiArray(),
            $this->adminGroupMemberRepository->findGroupsForAdmin((int) $model->getId()),
        );

        return $data;
    }

    public function update(Admin $model, $data): bool
    {
        $this->di['event_dispatcher']->dispatch(new BeforeAdminStaffUpdateEvent((int) $model->getId()));

        $this->checkPermissionsAndThrowException('staff', 'create_and_edit_staff');

        $previousStatus = $model->getStatus();
        $newStatus = strtolower((string) ($data['status'] ?? $model->getStatus()));
        if (!in_array($newStatus, [Admin::STATUS_ACTIVE, Admin::STATUS_INACTIVE], true)) {
            $newStatus = Admin::STATUS_ACTIVE;
        }

        if ((int) $this->di['loggedin_admin']->getId() === (int) $model->getId() && $previousStatus === Admin::STATUS_ACTIVE && $newStatus !== Admin::STATUS_ACTIVE) {
            throw new \FOSSBilling\Core\Exception\InformationException('You cannot deactivate your own staff account');
        }

        $this->assertCanManageAdmin($model);

        if ($previousStatus === Admin::STATUS_ACTIVE && $newStatus !== Admin::STATUS_ACTIVE) {
            $this->assertCanRemoveActiveSuperAdministrator($model);
        }

        $oldEmail = $model->getEmail();
        $model->setEmail($data['email'] ?? $model->getEmail());
        $model->setName($data['name'] ?? $model->getName());
        $model->setStatus($newStatus);
        if ($model->getStatus() === Admin::STATUS_INACTIVE) {
            $model->setApiToken(null);
        }
        $model->setSignature($data['signature'] ?? $model->getSignature());
        if (array_key_exists('timezone', $data)) {
            $model->setTimezone(I18n::validateTimezone($data['timezone']));
        }

        try {
            $this->di['em']->persist($model);
            $this->di['em']->flush();
        } catch (UniqueConstraintViolationException) {
            throw new \FOSSBilling\Core\Exception\InformationException('Staff member with email :email is already registered.', [':email' => $model->getEmail()], 788954);
        }

        // An email edit revokes reset links sent to the old address.
        if ($model->getEmail() !== $oldEmail) {
            $this->adminPasswordResetRepository->deleteResetsForAdmin((int) $model->getId());
        }

        if ($model->getStatus() !== Admin::STATUS_ACTIVE && $previousStatus === Admin::STATUS_ACTIVE) {
            $profileService = $this->di['mod_service']('profile');
            $profileService->invalidateSessions('admin', (int) $model->getId());
        }

        $this->di['event_dispatcher']->dispatch(new AfterAdminStaffUpdateEvent((int) $model->getId()));

        $this->di['logger']->info('Updated staff member #{model_id} "{model_name}" details; status is "{model_status}"', ['model_id' => $model->getId(), 'model_name' => $model->getName(), 'model_status' => $model->getStatus()]);

        return true;
    }

    public function delete(Admin $model): bool
    {
        if ($model->isCron()) {
            throw new \FOSSBilling\Core\Exception\InformationException('The cron administrator account cannot be removed');
        }

        $this->checkPermissionsAndThrowException('staff', 'delete_staff');
        $this->assertCanManageAdmin($model);

        $this->assertCanRemoveActiveSuperAdministrator($model);

        $this->di['event_dispatcher']->dispatch(new BeforeAdminStaffDeleteEvent((int) $model->getId()));

        $id = $model->getId();
        $name = $model->getName();
        $this->di['em']->wrapInTransaction(function () use ($model, $id): void {
            $this->adminGroupMemberRepository->deleteMembershipsForAdmin((int) $id);
            $this->adminPasswordResetRepository->deleteResetsForAdmin((int) $id);
            $this->di['em']->remove($model);
            $this->di['em']->flush();
        });

        $this->di['event_dispatcher']->dispatch(new AfterAdminStaffDeleteEvent((int) $id));

        $this->di['logger']->info('Deleted staff member #{id} "{name}"', ['id' => $id, 'name' => $name]);

        return true;
    }

    public function changePassword(Admin $model, $password): bool
    {
        $this->checkPermissionsAndThrowException('staff', 'reset_staff_password');
        $this->assertCanManageAdmin($model);

        $this->di['event_dispatcher']->dispatch(new BeforeAdminStaffPasswordChangeEvent((int) $model->getId()));

        $this->adminPasswordResetRepository->changePassword($model, $this->di['password']->hashIt($password));

        $profileService = $this->di['mod_service']('profile');
        $profileService->invalidateSessions('admin', (int) $model->getId());

        $this->di['event_dispatcher']->dispatch(new AfterAdminStaffPasswordChangeEvent((int) $model->getId()));

        $this->di['logger']->info('Changed password for staff member #{model_id} "{model_name}"', ['model_id' => $model->getId(), 'model_name' => $model->getName()]);

        return true;
    }

    public function create(array $data): int
    {
        $this->checkPermissionsAndThrowException('staff', 'create_and_edit_staff');

        $signature = $data['signature'] ?? null;
        $groupId = (int) ($data['group_id'] ?? 0);
        if ($groupId <= 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('Group ID was not passed');
        }

        $group = $this->adminGroupRepository->findById($groupId);
        if (!$group instanceof AdminGroup) {
            throw new \FOSSBilling\Core\Exception\InformationException('Group not found');
        }

        $this->assertCanManageGroup($group);

        $eventInput = array_intersect_key($data, array_flip(['email', 'name', 'status', 'signature', 'timezone', 'group_id']));
        $this->di['event_dispatcher']->dispatch(new BeforeAdminStaffCreateEvent($eventInput));

        $model = new Admin();
        $model->setEmail($data['email']);
        $model->setPass($this->di['password']->hashIt($data['password']));
        $model->setName($data['name']);
        $model->setStatus(strtolower((string) ($data['status'] ?? Admin::STATUS_INACTIVE)));
        $model->setSignature($signature);
        $model->setTimezone(I18n::validateTimezone($data['timezone'] ?? null));

        try {
            $this->di['em']->wrapInTransaction(function () use ($model, $group): void {
                $this->di['em']->persist($model);
                $this->di['em']->flush();
                $this->di['em']->persist(new AdminGroupMember($model, $group));
                $this->di['em']->flush();
            });
        } catch (UniqueConstraintViolationException) {
            throw new \FOSSBilling\Core\Exception\InformationException('Staff member with email :email is already registered.', [':email' => $data['email']], 788954);
        }

        $newId = (int) $model->getId();

        $this->di['event_dispatcher']->dispatch(new AfterAdminStaffCreateEvent($newId));

        $this->di['logger']->info('Created staff member #{admin_id} "{model_name}" in group #{group_id} "{group_name}"', ['admin_id' => $newId, 'model_name' => $model->getName(), 'group_id' => $groupId, 'group_name' => $group->getName()]);

        return $newId;
    }

    public function createGroup(string $name, ?AdminGroup $parent = null): int
    {
        if (!$this->isSuperAdministrator()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Only super administrators can manage staff groups', [], 403);
        }

        $parent ??= $this->adminGroupRepository->findSuperAdministratorGroup();

        $group = (new AdminGroup())
            ->setName($name)
            ->setParent($parent);

        $this->di['em']->persist($group);
        $this->di['em']->flush();

        $this->di['logger']->info('Created staff group #{group_id} "{group_name}" under parent group #{parent_id} "{parent_name}"', ['group_id' => $group->getId(), 'group_name' => $group->getName(), 'parent_id' => $parent->getId(), 'parent_name' => $parent->getName()]);

        return (int) $group->getId();
    }

    public function deleteGroup(AdminGroup $model): bool
    {
        if (!$this->isSuperAdministrator()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Only super administrators can manage staff groups', [], 403);
        }

        $id = $model->getId();
        $name = $model->getName();
        if ($model->isProtected()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Protected staff groups cannot be removed');
        }

        if ($this->adminGroupMemberRepository->countMembersInGroup((int) $id) > 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove group which has staff members');
        }

        if ($this->di['mod_service']('email')->getTemplateGroupRepository()->countTemplatesUsingGroup((int) $id) > 0) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove group which is used to restrict email templates');
        }

        if ($this->adminGroupRepository->getDescendantIdsForGroups([(int) $id]) !== []) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove group which has child groups');
        }

        $this->di['em']->remove($model);
        $this->di['em']->flush();
        $this->permissionCache = [];

        $this->di['logger']->info('Deleted staff group #{id} "{name}"', ['id' => $id, 'name' => $name]);

        return true;
    }

    public function updateGroup(AdminGroup $model, array $data): bool
    {
        if (!$this->isSuperAdministrator()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Only super administrators can manage staff groups', [], 403);
        }

        if ($model->isProtected()) {
            throw new \FOSSBilling\Core\Exception\InformationException('Protected staff groups cannot be modified');
        }

        $parentChanged = array_key_exists('parent_id', $data);
        $permissionsChanged = array_key_exists('permissions', $data);

        if (isset($data['name'])) {
            $model->setName($data['name']);
        }

        if (array_key_exists('parent_id', $data)) {
            if (empty($data['parent_id'])) {
                throw new \FOSSBilling\Core\Exception\InformationException('Staff groups must have a parent group');
            }

            $parent = $this->adminGroupRepository->findById((int) $data['parent_id']);
            if (!$parent instanceof AdminGroup) {
                throw new \FOSSBilling\Core\Exception\InformationException('Parent group not found');
            }

            if ((int) $parent->getId() === (int) $model->getId()) {
                throw new \FOSSBilling\Core\Exception\InformationException('A group cannot be its own parent');
            }

            if ($this->adminGroupRepository->isDescendantOf((int) $parent->getId(), (int) $model->getId())) {
                throw new \FOSSBilling\Core\Exception\InformationException('A group cannot use one of its subgroups as parent');
            }

            $model->setParent($parent);
        }

        if (array_key_exists('permissions', $data)) {
            if (!is_array($data['permissions'])) {
                throw new \FOSSBilling\Core\Exception\InformationException('Parameter "permissions" must be an array');
            }

            unset($data['permissions']['_submitted']);
            $model->setPermissions($data['permissions']);
        }

        $this->di['em']->persist($model);
        $this->di['em']->flush();
        $this->permissionCache = [];

        $this->di['logger']->info('Updated staff group #{model_id} "{model_name}"; parent changed: {parent_changed}; permissions changed: {permissions_changed}', ['model_id' => $model->getId(), 'model_name' => $model->getName(), 'parent_changed' => $parentChanged ? 'yes' : 'no', 'permissions_changed' => $permissionsChanged ? 'yes' : 'no']);

        return true;
    }

    public function addAdminToGroup(Admin $admin, AdminGroup $group): bool
    {
        $this->checkPermissionsAndThrowException('staff', 'manage_groups');
        $this->assertCanManageAdmin($admin);
        $this->assertCanManageGroup($group);

        $adminId = (int) $admin->getId();
        $groupId = (int) $group->getId();
        if ($this->adminGroupMemberRepository->findMembership($adminId, $groupId) instanceof AdminGroupMember) {
            return true;
        }

        $this->di['em']->persist(new AdminGroupMember($admin, $group));
        $this->di['em']->flush();
        $this->permissionCache = [];

        $this->di['logger']->info('Added staff member #{admin_id} "{admin_name}" to group #{group_id} "{group_name}"', ['admin_id' => $adminId, 'admin_name' => $admin->getName(), 'group_id' => $groupId, 'group_name' => $group->getName()]);

        return true;
    }

    public function removeAdminFromGroup(Admin $admin, AdminGroup $group): bool
    {
        $this->checkPermissionsAndThrowException('staff', 'manage_groups');
        $this->assertCanManageAdmin($admin);
        $this->assertCanManageGroup($group);

        $adminId = (int) $admin->getId();
        $groupId = (int) $group->getId();
        $membership = $this->adminGroupMemberRepository->findMembership($adminId, $groupId);
        if (!$membership instanceof AdminGroupMember) {
            return true;
        }

        if ($group->isSuperAdministrator()) {
            $this->assertCanRemoveActiveSuperAdministrator($admin);
        }

        $this->di['em']->remove($membership);
        $this->di['em']->flush();
        $this->permissionCache = [];

        $this->di['logger']->info('Removed staff member #{admin_id} "{admin_name}" from group #{group_id} "{group_name}"', ['admin_id' => $adminId, 'admin_name' => $admin->getName(), 'group_id' => $groupId, 'group_name' => $group->getName()]);

        return true;
    }

    public function isSuperAdministrator(int|string|null $memberId = null): bool
    {
        $memberId ??= $this->di['loggedin_admin']->getId();

        return $this->adminGroupMemberRepository->adminBelongsToSystemGroup((int) $memberId, AdminGroup::SYSTEM_SUPER_ADMIN);
    }

    private function actorBypassesHierarchy(Admin $actor): bool
    {
        return $actor->isCron() || $this->isSuperAdministrator($actor->getId());
    }

    private function assertCanManageAdmin(Admin $target): void
    {
        $actor = $this->di['loggedin_admin'];
        if ($this->actorBypassesHierarchy($actor)) {
            return;
        }

        if ((int) $actor->getId() === (int) $target->getId()) {
            throw new \FOSSBilling\Core\Exception\InformationException('You cannot manage your own staff account here');
        }

        if ($target->isCron()) {
            throw new \FOSSBilling\Core\Exception\InformationException('You can only manage staff accounts in lower groups');
        }

        $targetGroupIds = $this->adminGroupMemberRepository->getGroupIdsForAdmin((int) $target->getId());
        if ($targetGroupIds === []) {
            throw new \FOSSBilling\Core\Exception\InformationException('You can only manage staff accounts in lower groups');
        }

        if (array_diff($targetGroupIds, $this->adminGroupRepository->getDescendantIdsForGroups($this->adminGroupMemberRepository->getGroupIdsForAdmin((int) $actor->getId()))) !== []) {
            throw new \FOSSBilling\Core\Exception\InformationException('You can only manage staff accounts in lower groups');
        }
    }

    private function assertCanManageGroup(AdminGroup $group): void
    {
        $actor = $this->di['loggedin_admin'];
        if ($this->actorBypassesHierarchy($actor)) {
            return;
        }

        if (!in_array((int) $group->getId(), $this->adminGroupRepository->getDescendantIdsForGroups($this->adminGroupMemberRepository->getGroupIdsForAdmin((int) $actor->getId())), true)) {
            throw new \FOSSBilling\Core\Exception\InformationException('You can only manage lower staff groups');
        }
    }

    private function assertCanRemoveActiveSuperAdministrator(Admin $admin): void
    {
        if ($admin->getStatus() !== Admin::STATUS_ACTIVE) {
            return;
        }

        if (!$this->adminGroupMemberRepository->adminBelongsToSystemGroup((int) $admin->getId(), AdminGroup::SYSTEM_SUPER_ADMIN)) {
            return;
        }

        if ($this->adminGroupMemberRepository->countActiveMembersInSystemGroup(AdminGroup::SYSTEM_SUPER_ADMIN) <= 1) {
            throw new \FOSSBilling\Core\Exception\InformationException('Cannot remove the last active super administrator');
        }
    }

    public function getActivityAdminHistorySearchQuery($data): array
    {
        $sql = 'SELECT m.*, a.id AS staff_id, a.email, a.name
                FROM activity_admin_history as m
                LEFT JOIN admin as a on m.admin_id = a.id
                ';

        $id = $data['id'] ?? null;
        $search = $data['search'] ?? null;
        $admin_id = $data['admin_id'] ?? null;
        $ip = $data['ip'] ?? null;
        $date_from = $data['date_from'] ?? null;
        $date_to = $data['date_to'] ?? null;

        $where = [];
        $params = [];

        if ($id !== null && $id !== '') {
            $where[] = 'm.id = :event_id';
            $params['event_id'] = (int) $id;
        }

        if ($search) {
            $where[] = '(a.name LIKE :name OR a.id LIKE :id OR a.email LIKE :email)';
            $params['name'] = "%$search%";
            $params['id'] = "%$search%";
            $params['email'] = "%$search%";
        }

        if ($admin_id) {
            $where[] = 'm.admin_id = :admin_id';
            $params['admin_id'] = $admin_id;
        }

        if ($ip !== null && $ip !== '') {
            $where[] = 'm.ip LIKE :ip';
            $params['ip'] = '%' . $ip . '%';
        }

        if ($date_from !== null && $date_from !== '') {
            $where[] = 'm.created_at >= :date_from';
            $params['date_from'] = date('Y-m-d 00:00:00', strtotime((string) $date_from));
        }

        if ($date_to !== null && $date_to !== '') {
            $where[] = 'm.created_at <= :date_to';
            $params['date_to'] = date('Y-m-d 23:59:59', strtotime((string) $date_to));
        }

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sort = SortOptions::fromArray($data, [
            'id' => 'm.id',
            'ip' => 'm.ip',
            'created_at' => 'm.created_at',
        ]);
        $orderBy = $sort->toOrderByClause('m.id') ?? 'm.id DESC';
        $sql .= " ORDER BY {$orderBy}";

        return [$sql, $params];
    }

    public function toActivityAdminHistoryRowApiArray(array $row): array
    {
        $result = [
            'id' => (int) $row['id'],
            'ip' => $row['ip'],
            'created_at' => DateTimeFormat::format($row['created_at']),
        ];

        if ($row['staff_id'] !== null) {
            $result['staff'] = [
                'id' => (int) $row['staff_id'],
                'name' => $row['name'],
                'email' => $row['email'],
            ];
        }

        return $result;
    }

    public function toActivityAdminHistoryApiArray(ActivityAdminHistory $model): array
    {
        $result = [
            'id' => $model->getId(),
            'ip' => $model->getIp(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
        ];
        $adminId = $model->getAdminId();
        if ($adminId !== null) {
            $admin = $this->di['em']->getRepository(Admin::class)->find($adminId);
            if ($admin instanceof Admin && $admin->getId() !== null) {
                $result['staff']['id'] = $admin->getId();
                $result['staff']['name'] = $admin->getName();
                $result['staff']['email'] = $admin->getEmail();
            }
        }

        return $result;
    }

    public function authorizeAdmin($email, $plainTextPassword): ?Admin
    {
        $model = $this->getAdminRepository()->findOneByEmailAndActive($email);
        if ($model instanceof Admin && $model->isCron()) {
            $model = null;
        }

        if ($model === null) {
            $this->di['password']->dummyVerify($plainTextPassword);

            return null;
        }

        if ($this->di['password']->verify($plainTextPassword, $model->getPass())) {
            if ($this->di['password']->needsRehash($model->getPass())) {
                $model->setPass($this->di['password']->hashIt($plainTextPassword));
                $this->di['em']->persist($model);
                $this->di['em']->flush();
            }

            return $model;
        }

        return null;
    }

    private function getLoggedInAdminOrCronAdmin(): Admin
    {
        if (isset($this->di['auth']) && !$this->di['auth']->isAdminLoggedIn()) {
            if (isset($this->di['is_cron']) && $this->di['is_cron'] === true) {
                return $this->getCronAdmin();
            }
        }

        return $this->di['loggedin_admin'];
    }

    private function getAdminRepository(): AdminRepository
    {
        return $this->di['em']->getRepository(Admin::class);
    }
}
