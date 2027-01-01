<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

declare(strict_types=1);

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Service;
use Doctrine\DBAL\DriverManager;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

beforeEach(function (): void {
    $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $this->connection->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, email_approved BOOLEAN DEFAULT false)');
    $this->connection->executeStatement('CREATE TABLE extension_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, extension TEXT, meta_key TEXT, meta_value TEXT, rel_type TEXT, rel_id TEXT, created_at TEXT, updated_at TEXT)');
    $this->connection->executeStatement('CREATE TABLE client_password_reset (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, hash TEXT)');

    $this->connection->insert('client', ['id' => 1, 'email' => 'owner@example.com', 'email_approved' => 1]);
    $this->connection->insert('client', ['id' => 2, 'email' => 'other@example.com', 'email_approved' => 1]);
    $this->connection->insert('extension_meta', [
        'client_id' => 1,
        'extension' => 'mod_client',
        'meta_key' => 'confirm_email',
        'meta_value' => 'old-confirmation-token',
        'rel_type' => 'email_confirmation_v1',
        'rel_id' => hash('sha256', 'owner@example.com'),
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    $this->connection->insert('extension_meta', [
        'client_id' => 2,
        'extension' => 'mod_client',
        'meta_key' => 'confirm_email',
        'meta_value' => 'other-confirmation-token',
        'rel_type' => 'email_confirmation_v1',
        'rel_id' => hash('sha256', 'other@example.com'),
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    $this->connection->insert('client_password_reset', ['client_id' => 1, 'hash' => 'pending-reset']);
    $this->connection->insert('client_password_reset', ['client_id' => 2, 'hash' => 'other-reset']);

    $this->client = createEntity(Client::class, [
        'id' => 1,
        'email' => 'owner@example.com',
        'email_approved' => true,
    ]);

    $this->di = container();
    $this->di['em']->shouldReceive('getConnection')->andReturn($this->connection);
    $this->di['em']->getRepository(Client::class)->shouldReceive('find')->with(1)->andReturn($this->client);
    $url = Mockery::mock(FOSSBilling\Core\Url::class);
    $url->shouldReceive('link')->andReturnUsing(fn (string $path): string => $path);
    $this->di['url'] = $url;
    $this->di['logger'] = new Tests\Helpers\TestLogger();
    $this->emailService = Mockery::mock(Box\Mod\Email\Service::class);

    $this->makeService = function (bool $confirmationRequired): Service {
        $this->di['mod_config'] = $this->di->protect(fn () => ['require_email_confirmation' => $confirmationRequired]);
        $this->di['mod_service'] = $this->di->protect(fn (string $name) => $this->emailService);
        $service = new Service();
        $service->setDi($this->di);

        return $service;
    };
});

test('applyEmailChange resets approval, revokes confirmations, and deletes pending reset links', function (): void {
    $service = ($this->makeService)(false);
    $this->emailService->shouldNotReceive('sendTemplate');

    $service->applyEmailChange($this->client, 'new@example.com');

    expect($this->client->getEmail())->toBe('new@example.com')
        ->and($this->client->getEmailApproved())->toBeFalse()
        ->and((bool) $this->connection->fetchOne('SELECT email_approved FROM client WHERE id = 1'))->toBeFalse()
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM extension_meta WHERE client_id = 1'))->toBe(0)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_password_reset WHERE client_id = 1'))->toBe(0)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM extension_meta WHERE client_id = 2'))->toBe(1)
        ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM client_password_reset WHERE client_id = 2'))->toBe(1);
});

test('applyEmailChange sends a confirmation for the new address only when required', function (bool $confirmationRequired): void {
    $service = ($this->makeService)($confirmationRequired);
    $sent = null;

    if ($confirmationRequired) {
        $this->emailService->shouldReceive('sendTemplate')->once()->andReturnUsing(function (array $data) use (&$sent): bool {
            $sent = $data;

            return true;
        });
    } else {
        $this->emailService->shouldNotReceive('sendTemplate');
    }

    $service->applyEmailChange($this->client, 'new@example.com');

    if ($confirmationRequired) {
        expect($sent)->toBeArray()
            ->and($sent['code'])->toBe('mod_client_confirm')
            ->and($sent['to_client'])->toBe(1)
            ->and($sent['require_email_confirmation'])->toBeTrue()
            ->and($sent['email_confirmation_link'])->toContain('/client/confirm-email/')
            ->and((int) $this->connection->fetchOne('SELECT COUNT(*) FROM extension_meta WHERE client_id = 1'))->toBe(1);
    } else {
        expect((int) $this->connection->fetchOne('SELECT COUNT(*) FROM extension_meta WHERE client_id = 1'))->toBe(0);
    }
})->with([false, true]);

test('client module exposes the change_email permission', function (): void {
    expect((new Service())->getModulePermissions())->toHaveKey('change_email');
});
