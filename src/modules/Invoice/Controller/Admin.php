<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Invoice\Controller;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class Admin implements \FOSSBilling\Core\Container\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'group' => [
                'index' => 400,
                'location' => 'invoice',
                'label' => __trans('Invoices'),
                'uri' => $this->di['url']->adminLink('invoice'),
                'class' => 'receipt',
            ],
            'subpages' => [
                [
                    'location' => 'invoice',
                    'label' => __trans('Overview'),
                    'uri' => $this->di['url']->adminLink('invoice'),
                    'index' => 100,
                    'class' => '',
                ],
                [
                    'location' => 'invoice',
                    'label' => __trans('Aged Receivables'),
                    'uri' => $this->di['url']->adminLink('invoice/aged-receivables'),
                    'index' => 200,
                    'class' => '',
                ],
                [
                    'location' => 'invoice',
                    'label' => __trans('Subscriptions'),
                    'uri' => $this->di['url']->adminLink('invoice/subscriptions'),
                    'index' => 300,
                    'class' => '',
                ],
                [
                    'location' => 'invoice',
                    'label' => __trans('Transactions'),
                    'uri' => $this->di['url']->adminLink('invoice/transactions'),
                    'index' => 400,
                    'class' => '',
                ],
                [
                    'location' => 'invoice',
                    'label' => __trans('Failed Items'),
                    'uri' => $this->di['url']->adminLink('invoice/failed-items'),
                    'index' => 500,
                    'class' => '',
                ],
                [
                    'location' => 'system',
                    'label' => __trans('Tax Rules'),
                    'uri' => $this->di['url']->adminLink('invoice/tax'),
                    'index' => 180,
                    'class' => '',
                ],
                [
                    'location' => 'system',
                    'label' => __trans('Payment Gateways'),
                    'uri' => $this->di['url']->adminLink('invoice/gateways'),
                    'index' => 160,
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\FOSSBilling\Core\Http\App &$app): void
    {
        $app->get('/invoice', 'get_index', [], static::class);
        $app->get('/invoice/aged-receivables', 'get_aged_receivables', [], static::class);
        $app->get('/invoice/subscriptions', 'get_subscriptions', [], static::class);
        $app->get('/invoice/payment-recovery', 'get_payment_recovery', [], static::class);
        $app->get('/invoice/transactions', 'get_transactions', [], static::class);
        $app->get('/invoice/failed-items', 'get_failed_items', [], static::class);
        $app->get('/invoice/gateways', 'get_gateways', [], static::class);
        $app->get('/invoice/gateway/:id', 'get_gateway', ['id' => '[0-9]+'], static::class);
        $app->get('/invoice/manage/:id', 'get_invoice', ['id' => '[0-9]+'], static::class);
        $app->get('/invoice/manage/:id/journal-download', 'get_journal_download', ['id' => '[0-9]+'], static::class);
        $app->get('/invoice/transaction/:id', 'get_transaction', ['id' => '[0-9]+'], static::class);
        $app->get('/invoice/subscription/:id', 'get_subscription', ['id' => '[0-9]+'], static::class);
        $app->get('/invoice/tax', 'get_taxes', [], static::class);
        $app->get('/invoice/tax/:id', 'get_tax', [], static::class);
        $app->get('/invoice/pdf/:hash', 'get_pdf', ['hash' => '[a-z0-9]+'], static::class);
    }

    public function get_taxes(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_tax');
    }

    public function get_tax(\FOSSBilling\Core\Http\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $tax = $api->invoice_tax_get(['id' => $id]);

        return $app->render('mod_invoice_taxupdate', ['tax' => $tax]);
    }

    public function get_index(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_index');
    }

    public function get_aged_receivables(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_aged_receivables');
    }

    public function get_invoice(\FOSSBilling\Core\Http\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $invoice = $api->invoice_get(['id' => $id]);

        // Loaded here rather than in Twig so an unknown id degrades to no
        // selection instead of breaking the whole invoice page.
        $attachProduct = null;
        $attachProductId = $app->getRequest()->query->get('attach_product_id');
        if ($attachProductId !== null && (string) $attachProductId !== '') {
            try {
                $attachProduct = $api->product_get(['id' => (int) $attachProductId]);
            } catch (\Exception) {
                $attachProduct = null;
            }
        }

        return $app->render('mod_invoice_invoice', ['invoice' => $invoice, 'attach_product' => $attachProduct]);
    }

    public function get_transaction(\FOSSBilling\Core\Http\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $tx = $api->invoice_transaction_get(['id' => $id]);

        return $app->render('mod_invoice_transaction', ['transaction' => $tx]);
    }

    public function get_payment_recovery(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_payment_recovery');
    }

    public function get_transactions(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_transactions');
    }

    public function get_failed_items(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_failed_items');
    }

    public function get_subscriptions(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_subscriptions');
    }

    public function get_subscription(\FOSSBilling\Core\Http\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $tx = $api->invoice_subscription_get(['id' => $id]);

        return $app->render('mod_invoice_subscription', ['subscription' => $tx]);
    }

    public function get_gateways(\FOSSBilling\Core\Http\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_invoice_gateways');
    }

    public function get_gateway(\FOSSBilling\Core\Http\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $gateway = $api->invoice_gateway_get(['id' => $id]);

        return $app->render('mod_invoice_gateway', ['gateway' => $gateway]);
    }

    public function get_pdf(\FOSSBilling\Core\Http\App $app, $hash): Response
    {
        // Staff without invoice view must not open invoices/PDFs through direct links.
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('invoice', 'view');

        $api = $this->di['api_guest'];
        $data = [
            'hash' => $hash,
        ];
        $response = $api->invoice_pdf($data);

        if (!$response instanceof Response) {
            throw new \FOSSBilling\Core\Exception\BaseException('Invoice PDF response could not be generated');
        }

        return $response;
    }

    public function get_journal_download(\FOSSBilling\Core\Http\App $app, $id): Response
    {
        $this->di['is_admin_logged'];

        $api = $this->di['api_admin'];
        $journal = $api->invoice_journal(['id' => $id]);

        $eventId = $app->getRequest()->query->getInt('event', 0);
        if ($eventId > 0) {
            $journal = array_values(array_filter(
                $journal,
                static fn (array $entry): bool => (int) ($entry['id'] ?? 0) === $eventId
            ));
        }

        $response = new Response(
            json_encode($journal, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            Response::HTTP_OK,
            ['Content-Type' => 'application/json']
        );
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'invoice-' . ((int) $id) . '-journal.json'));

        return $response;
    }
}
