<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace FOSSBilling\Extension\Gateway\Stripe;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\PayGatewayCustomer;
use Box\Mod\Invoice\Entity\PayGatewayProduct;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Exception\RetryableCallbackException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use FOSSBilling\Core\Doctrine\DriverManagerFactory;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\NamedLock;
use FOSSBilling\Core\Extension\Contract\Payment\CancelsSubscriptions;
use FOSSBilling\Core\Extension\Contract\Payment\CancelsSubscriptionsAtPeriodEnd;
use FOSSBilling\Core\Extension\Contract\Payment\Checkout;
use FOSSBilling\Core\Extension\Contract\Payment\CheckoutRequest;
use FOSSBilling\Core\Extension\Contract\Payment\CheckoutUrls;
use FOSSBilling\Core\Extension\Contract\Payment\EventKind;
use FOSSBilling\Core\Extension\Contract\Payment\Exception as PaymentException;
use FOSSBilling\Core\Extension\Contract\Payment\Gateway;
use FOSSBilling\Core\Extension\Contract\Payment\HandlesWebhooks;
use FOSSBilling\Core\Extension\Contract\Payment\PaymentEvent;
use FOSSBilling\Core\Extension\Contract\Payment\SupportsSavedCards;
use FOSSBilling\Core\Extension\Contract\Payment\SupportsSubscriptions;
use FOSSBilling\Core\Extension\Contract\Payment\ValidatesSettings;
use FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest;
use FOSSBilling\Core\Extension\Contract\Payment\WebhookResult;
use FOSSBilling\Core\Period;
use Pimple\Container;
use Stripe\StripeClient;

class Stripe implements \FOSSBilling\Core\Container\InjectionAwareInterface, \FOSSBilling\Core\Payment\JsonWebhookAuthenticatorInterface, Gateway, SupportsSubscriptions, CancelsSubscriptions, CancelsSubscriptionsAtPeriodEnd, HandlesWebhooks, ValidatesSettings, SupportsSavedCards
{
    /** The bank debit clients can save for each currency, besides cards (Stripe needs it on in the dashboard). */
    private const array BANK_DEBITS = ['aud' => 'au_becs_debit', 'eur' => 'sepa_debit', 'gbp' => 'bacs_debit'];

    /**
     * Stripe's zero-decimal currencies for charges (https://docs.stripe.com/currencies).
     * UGX is on Stripe's published zero-decimal list, but its special-case row requires charge amounts ×100,
     * so it is deliberately excluded here. ISK was never on the list and likewise uses two decimals for
     * charges; HUF and TWD are zero-decimal for payouts only, so they stay ×100 here. This helper is
     * charge-side only (PaymentIntents, Prices) and must not be reused for payouts.
     */
    private const array STRIPE_ZERO_DECIMAL_CHARGE_CURRENCIES = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /**
     * Stripe's three-decimal currencies for charges (https://docs.stripe.com/currencies).
     */
    private const array STRIPE_THREE_DECIMAL_CURRENCIES = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    protected ?Container $di = null;

    private StripeClient $stripe;

    /**
     * Overrides how newIsolatedEntityManager() obtains its EntityManager -
     * null in production. Tests substitute a mock via reflection instead of
     * exercising the real factory.
     */
    /** @phpstan-ignore property.unusedType (only ever set via reflection, from tests) */
    private ?\Closure $entityManagerFactory = null;

    /**
     * Memoized isolated EntityManager - see newIsolatedEntityManager().
     */
    private ?\Doctrine\ORM\EntityManagerInterface $isolatedEntityManager = null;

    /**
     * Stripe webhook event types that this adapter classifies.
     * Events not in this list are acknowledged without events for core to
     * settle. See handleWebhook().
     */
    public const HANDLED_EVENT_TYPES = [
        'customer.subscription.created',
        'customer.subscription.deleted',
        'invoice.payment_succeeded',
        'invoice.paid',
        'invoice_payment.paid',
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'setup_intent.succeeded',
        'setup_intent.setup_failed',
        'charge.refunded',
        'refund.created',
    ];

    public function setDi(Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Container
    {
        return $this->di;
    }

    public static function requiresManualApproval(): bool
    {
        return false;
    }

    /**
     * Building this opens a genuinely separate database connection - see
     * cacheGatewayCustomer() for why isolation from $this->di['em'] is
     * needed. DriverManagerFactory only isolates callers that ask for their
     * own connection via getConnection(), rather than the process-wide
     * shared one every other caller reuses via getSharedConnection().
     *
     * Memoized per adapter instance (one request each) so that resolving
     * both a customer and a product/price on the same checkout - the common
     * case for a client's first invoice - doesn't pay for that connection,
     * and EntityManagerFactory::create()'s metadata/cache bootstrap, twice.
     * A flush() that hits a unique constraint violation leaves Doctrine's
     * EntityManager closed (it does this itself, regardless of what callers
     * do), so the memoized instance is discarded and rebuilt once that
     * happens rather than reused into an unusable state.
     */
    private function newIsolatedEntityManager(): \Doctrine\ORM\EntityManagerInterface
    {
        if ($this->entityManagerFactory === null && \FOSSBilling\Core\Payment\ProcessingFence::claims() !== []
            && $this->di['em']->getConnection()->isTransactionActive()) {
            // A second session would wait on this session's own fence row lock.
            return EntityManagerFactory::create($this->di['em']->getConnection());
        }
        if ($this->isolatedEntityManager !== null && $this->isolatedEntityManager->isOpen()) {
            return $this->isolatedEntityManager;
        }

        return $this->isolatedEntityManager = $this->entityManagerFactory !== null
            ? ($this->entityManagerFactory)()
            : EntityManagerFactory::create(DriverManagerFactory::getConnection());
    }

    private function debugLog(string $message): void
    {
        // @phpstan-ignore if.alwaysFalse (DEBUG is a runtime constant that may be true during debugging)
        if (DEBUG) {
            $this->di['logger']->debug($message);
        }
    }

    public function __construct(private $config)
    {
        if ($this->config['test_mode']) {
            if (!isset($this->config['test_api_key'])) {
                throw new PaymentException('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'Test API Key'], 4001);
            }
            if (!isset($this->config['test_pub_key'])) {
                throw new PaymentException('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'Test publishable key'], 4001);
            }

            $this->stripe = new StripeClient($this->config['test_api_key']);
        } else {
            if (!isset($this->config['api_key'])) {
                throw new PaymentException('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'API key'], 4001);
            }
            if (!isset($this->config['pub_key'])) {
                throw new PaymentException('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'Publishable key'], 4001);
            }

            $this->stripe = new StripeClient($this->config['api_key']);
        }
    }

    /**
     * Encode a value as a JS string literal for the inline checkout forms.
     * The HEX flags keep it safe inside a <script> block (including
     * `</script>` breakouts) while preserving the exact value.
     */
    private static function encodeJsString(string $value): string
    {
        $encoded = json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : "''";
    }

    /**
     * Gateway checkout: render the inline Stripe Elements form.
     *
     * One-time payments create a PaymentIntent up front; subscriptions create
     * a SetupIntent (the subscription itself is created when Stripe redirects
     * back or posts the webhook — see handleWebhook()). Amounts, titles and
     * metadata are computed exactly like the legacy inline form did; only the
     * URLs now come from core instead of smuggled settings.
     *
     * The save-card box and customer session need the container (logged-in
     * client, invoice pricing); without one the plain form still pays.
     * Transitional, like the rest of this bundle's container use.
     */
    public function checkout(CheckoutRequest $request): Checkout
    {
        $settings = $this->config;
        $pubKey = $request->testMode
            ? ($settings['test_pub_key'] ?? null)
            : ($settings['pub_key'] ?? null);
        if (!is_string($pubKey) || $pubKey === '') {
            throw new PaymentException('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => $request->testMode ? 'Test publishable key' : 'Publishable key'], 4001);
        }

        if ($this->di === null) {
            throw new PaymentException('Stripe checkout needs the application container, which core always provides.');
        }
        $invoice = $this->di['em']->getRepository(Invoice::class)->find($request->invoice->id);
        if (!$invoice instanceof Invoice) {
            throw new PaymentException('Invoice not found');
        }

        if ($request->subscription) {
            return Checkout::html($this->_generateSubscriptionForm($invoice, $request->urls));
        }

        return Checkout::html($this->_generateForm($invoice, $request->urls));
    }

    /**
     * Classify a Stripe notification for core to settle. A gateway parses;
     * core settles — this method never touches invoices, credit or
     * transaction rows.
     *
     * Two shapes arrive here: real webhook POSTs (verified by signature) and
     * browser redirects from Stripe.js (payment/setup intent ids in the
     * query, created by checkout() above). Both are reduced to PaymentEvents;
     * anything else — unlisted event types, foreign objects, dashboard
     * refunds — is ignored for core to leave alone.
     */
    public function handleWebhook(WebhookRequest $request): WebhookResult
    {
        if (isset($request->query['payment_intent']) || isset($request->query['setup_intent'])) {
            return new WebhookResult($this->classifyReturnCallback($request->query));
        }

        $event = $this->verifiedEvent($request->rawBody, $request->headers);

        return new WebhookResult($this->classifyEvent($event));
    }

    /**
     * The settings schema (extension.json) already validates shape; this is
     * for semantics it cannot express: each mode's key set is all or nothing.
     */
    public function validateSettings(array $settings): void
    {
        foreach ([['api_key', 'pub_key', 'webhook_secret'], ['test_api_key', 'test_pub_key', 'test_webhook_secret']] as $keys) {
            $filled = array_filter($keys, static fn (string $key): bool => isset($settings[$key]) && (string) $settings[$key] !== '');
            if ($filled !== [] && count($filled) !== count($keys)) {
                throw new PaymentException('Stripe needs a complete key set per mode: secret key, publishable key and webhook signing secret together, or none of them.', [], 819);
            }
        }
    }

    /**
     * Verify a raw webhook body against the configured signing secret.
     *
     * Freshness is enforced at intake (`authenticateJsonWebhook` uses
     * Stripe's default tolerance); settlement replays the stored payload,
     * which may be arbitrarily delayed by the worker queue, so the timestamp
     * check is skipped here the way the old adapter skipped it for
     * intake-authenticated replays. The signature itself is always verified.
     *
     * @throws PaymentException when the payload is missing, unsigned or forged
     */
    private function verifiedEvent(string $rawBody, array $headers): \Stripe\Event
    {
        $sigHeader = '';
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'stripe-signature') {
                $sigHeader = (string) $value;

                break;
            }
        }

        $webhookSecret = !empty($this->config['test_mode'])
            ? ($this->config['test_webhook_secret'] ?? '')
            : ($this->config['webhook_secret'] ?? '');
        if ($webhookSecret === '') {
            throw new PaymentException('Stripe webhook signing secret is not configured');
        }
        if ($sigHeader === '') {
            throw new PaymentException('Missing Stripe webhook signature');
        }

        try {
            return \Stripe\Webhook::constructEvent($rawBody, $sigHeader, $webhookSecret, 0);
        } catch (\UnexpectedValueException) {
            throw new PaymentException('Invalid Stripe webhook payload');
        } catch (\Stripe\Exception\SignatureVerificationException) {
            throw new PaymentException('Invalid Stripe webhook signature');
        }
    }

    /**
     * Handle the browser redirect back from Stripe.js: the query carries the
     * payment or setup intent the checkout form confirmed.
     *
     * @param array<string, mixed> $query
     *
     * @return list<PaymentEvent>
     */
    private function classifyReturnCallback(array $query): array
    {
        $gatewayId = (int) ($this->config['gateway_id'] ?? 0);

        if (isset($query['payment_intent'])) {
            $intent = $this->stripe->v1->paymentIntents->retrieve((string) $query['payment_intent'], []);
            $this->assertIntentOwnership($intent, $gatewayId, 'payment_intent');

            if ($intent->status !== 'succeeded') {
                throw new PaymentException('The Stripe payment did not complete (:status).', [':status' => (string) ($intent->status ?? 'unknown')]);
            }

            $this->rememberSettledCard($intent);

            return [new PaymentEvent(
                kind: EventKind::Captured,
                reference: (string) $intent->id,
                amount: $this->getAmountFromMinorUnits((int) $intent->amount, (string) $intent->currency),
                currency: strtoupper((string) $intent->currency),
                invoiceId: $this->numericMetadata($intent, 'invoice_id'),
            )];
        }

        $setupIntent = $this->stripe->v1->setupIntents->retrieve((string) $query['setup_intent'], []);
        $targets = $this->setupIntentTargets($setupIntent, $gatewayId);
        if ($setupIntent->status !== 'succeeded') {
            throw new PaymentException('The Stripe setup did not complete (:status).', [':status' => (string) ($setupIntent->status ?? 'unknown')]);
        }

        $subscription = $this->ensureStripeSubscription($targets['customerId'], $targets['priceId'], $setupIntent, $targets['invoiceId'], $gatewayId);

        return [$this->subscriptionStartedEvent($subscription, $targets['invoiceId'])];
    }

    /**
     * @throws PaymentException when the intent belongs to another gateway
     */
    private function assertIntentOwnership(object $intent, int $gatewayId, string $what): void
    {
        $owner = $intent->metadata->gateway_id ?? null;
        if (!is_numeric($owner) || (int) $owner !== $gatewayId) {
            throw new PaymentException('This Stripe :what does not belong to this payment gateway.', [':what' => $what]);
        }
    }

    /**
     * @return array{customerId: string, priceId: string, invoiceId: int}
     *
     * @throws PaymentException when the setup intent was not stamped by our checkout
     */
    private function setupIntentTargets(object $setupIntent, int $gatewayId): array
    {
        $this->assertIntentOwnership($setupIntent, $gatewayId, 'setup_intent');

        $invoiceId = $this->numericMetadata($setupIntent, 'invoice_id');
        $customerId = is_string($setupIntent->customer ?? null) && $setupIntent->customer !== '' ? $setupIntent->customer : null;
        $priceId = is_string($setupIntent->metadata->price_id ?? null) && $setupIntent->metadata->price_id !== '' ? (string) $setupIntent->metadata->price_id : null;
        if ($invoiceId === null || $customerId === null || $priceId === null) {
            throw new PaymentException('This Stripe setup intent was not created for a FOSSBilling subscription checkout.');
        }

        return ['customerId' => $customerId, 'priceId' => $priceId, 'invoiceId' => $invoiceId];
    }

    private function numericMetadata(object $stripeObject, string $key): ?int
    {
        $value = $stripeObject->metadata->{$key} ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Create the Stripe subscription for a confirmed setup intent, or return
     * the one a concurrent return/webhook already created: creation is keyed
     * by invoice, so simultaneous callbacks converge on one subscription.
     */
    private function ensureStripeSubscription(string $customerId, string $priceId, object $setupIntent, int $invoiceId, int $gatewayId): \Stripe\Subscription
    {
        $idempotencyKey = sprintf(
            'subscription_invoice_%d_gateway_%d_%s',
            $invoiceId,
            $gatewayId,
            hash('sha256', json_encode([$customerId, $priceId, (string) ($setupIntent->id ?? '')], JSON_THROW_ON_ERROR))
        );

        try {
            return $this->stripe->v1->subscriptions->create([
                'customer' => $customerId,
                'items' => [['price' => $priceId]],
                'default_payment_method' => $setupIntent->payment_method,
                'description' => $this->buildSubscriptionDescription($invoiceId),
                'metadata' => [
                    'invoice_id' => (string) $invoiceId,
                    'gateway_id' => (string) $gatewayId,
                ],
                'payment_behavior' => 'default_incomplete',
                'payment_settings' => ['save_default_payment_method' => 'on_subscription'],
                'expand' => ['latest_invoice.payment_intent'],
                'off_session' => true,
            ], ['idempotency_key' => $idempotencyKey]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            // The setup_intent.succeeded webhook raced this return flow with
            // the same idempotency key: look the winner up instead of failing.
            if ($e->getStripeCode() === 'idempotency_key_in_use') {
                foreach ($this->stripe->v1->subscriptions->search(['query' => "metadata['invoice_id']:'" . $invoiceId . "'"], [])->data ?? [] as $existing) {
                    if ((string) ($existing->metadata->gateway_id ?? '') === (string) $gatewayId) {
                        return $existing;
                    }
                }
            }

            throw $e;
        }
    }

    private function buildSubscriptionDescription(int $invoiceId): string
    {
        return 'Subscription for invoice ' . $invoiceId;
    }

    /**
     * Classify a verified webhook event into core-settleable events.
     *
     * @return list<PaymentEvent>
     */
    private function classifyEvent(\Stripe\Event $event): array
    {
        $gatewayId = (int) ($this->config['gateway_id'] ?? 0);

        return match ($event->type) {
            'payment_intent.succeeded' => $this->classifyPaymentIntentSucceeded($event->data->object, $gatewayId),
            'payment_intent.payment_failed' => throw new PaymentException('Stripe payment failed: :reason', [':reason' => (string) ($event->data->object->last_payment_error->message ?? $event->data->object->status ?? 'unknown')]),
            'setup_intent.succeeded' => $this->classifySetupIntentSucceeded($event->data->object, $gatewayId),
            'setup_intent.setup_failed' => throw new PaymentException('Stripe setup failed, no subscription was created.'),
            'invoice.payment_succeeded', 'invoice.paid', 'invoice_payment.paid' => $this->classifyInvoicePaid($event->data->object, $gatewayId),
            'customer.subscription.created' => $this->classifySubscriptionCreated($event->data->object, $gatewayId),
            'customer.subscription.deleted' => $this->classifySubscriptionDeleted($event->data->object, $gatewayId),
            // Informational or provider-internal: acknowledged, nothing to settle.
            // customer.subscription.updated only mirrors status core already tracks.
            // charge.refunded duplicates refund.created, which core also leaves
            // to the admin (recording a partial dashboard refund automatically
            // would misattribute amounts) — like partials, full dashboard
            // refunds are recorded manually for now.
            default => [],
        };
    }

    /**
     * @return list<PaymentEvent>
     */
    private function classifyPaymentIntentSucceeded(object $paymentIntent, int $gatewayId): array
    {
        try {
            $belongs = $this->stripeObjectBelongsToGateway($paymentIntent, $gatewayId);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            throw $this->asRetryableOrThrow($e);
        }
        if (!$belongs) {
            return [];
        }

        if (($paymentIntent->status ?? null) !== 'succeeded') {
            return [];
        }

        $this->rememberSettledCard($paymentIntent);

        return [new PaymentEvent(
            kind: EventKind::Captured,
            reference: (string) $paymentIntent->id,
            amount: $this->getAmountFromMinorUnits((int) ($paymentIntent->amount ?? 0), (string) ($paymentIntent->currency ?? '')),
            currency: strtoupper((string) ($paymentIntent->currency ?? '')),
            invoiceId: $this->numericMetadata($paymentIntent, 'invoice_id'),
        )];
    }

    /**
     * Keep a card the client chose to save while paying, without ever
     * disturbing settlement: keeping the card must not stop the payment
     * being recorded, so every failure here is logged and swallowed. Core
     * dedupes replays before settling, which subsumes the legacy
     * already-processed check this helper used to perform itself.
     */
    private function rememberSettledCard(object $paymentIntent): void
    {
        if ($this->di === null) {
            return;
        }

        try {
            $invoiceId = $this->numericMetadata($paymentIntent, 'invoice_id');
            $clientId = 0;
            if ($invoiceId !== null) {
                $invoice = $this->di['em']->getRepository(Invoice::class)->find($invoiceId);
                if ($invoice instanceof Invoice) {
                    $clientId = (int) $invoice->getClientId();
                }
            }
            if ($clientId <= 0) {
                $clientId = $this->numericMetadata($paymentIntent, 'client_id') ?? 0;
            }
            $this->rememberPaidCard($paymentIntent, $clientId, null);
        } catch (\Throwable $e) {
            $this->debugLog('Stripe: the card saved with payment ' . ($paymentIntent->id ?? '') . ' was not kept: ' . $e->getMessage());
        }
    }

    /**
     * @return list<PaymentEvent>
     */
    private function classifySetupIntentSucceeded(object $setupIntent, int $gatewayId): array
    {
        try {
            $targets = $this->setupIntentTargets($setupIntent, $gatewayId);
        } catch (PaymentException) {
            return [];
        }
        if (($setupIntent->status ?? null) !== 'succeeded') {
            return [];
        }

        $subscription = $this->ensureStripeSubscription($targets['customerId'], $targets['priceId'], $setupIntent, $targets['invoiceId'], $gatewayId);

        return [$this->subscriptionStartedEvent($subscription, $targets['invoiceId'])];
    }

    private function subscriptionStartedEvent(object $subscription, ?int $invoiceId): PaymentEvent
    {
        $amount = 0.0;
        $currency = '';
        $item = $subscription->items->data[0] ?? null;
        $price = $item->price ?? null;
        if (is_object($price) && isset($price->unit_amount, $price->currency)) {
            $currency = strtoupper((string) $price->currency);
            $amount = $this->getAmountFromMinorUnits((int) $price->unit_amount, (string) $price->currency);
        }

        return new PaymentEvent(
            kind: EventKind::SubscriptionStarted,
            reference: (string) $subscription->id,
            amount: $amount,
            currency: $currency,
            invoiceId: $invoiceId,
            subscriptionReference: (string) $subscription->id,
        );
    }

    /**
     * @return list<PaymentEvent>
     */
    private function classifyInvoicePaid(object $paymentObject, int $gatewayId): array
    {
        $stripeInvoice = $this->resolveStripeInvoice($paymentObject);
        $subscriptionId = $stripeInvoice !== null ? $this->extractSubscriptionId($stripeInvoice) : null;
        if ($stripeInvoice === null || $subscriptionId === null) {
            return [];
        }

        try {
            $subscription = $this->stripe->v1->subscriptions->retrieve($subscriptionId, []);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            throw $this->asRetryableOrThrow($e);
        }

        try {
            $belongs = $this->stripeObjectBelongsToGateway($subscription, $gatewayId);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            throw $this->asRetryableOrThrow($e);
        }
        if (!$belongs) {
            return [];
        }

        $invoiceId = $this->numericMetadata($subscription, 'invoice_id');
        $amount = $this->getAmountFromMinorUnits((int) ($stripeInvoice->amount_paid ?? 0), (string) ($stripeInvoice->currency ?? ''));
        if ($amount <= 0.0) {
            return [];
        }

        return [new PaymentEvent(
            kind: EventKind::Captured,
            reference: (string) $stripeInvoice->id,
            amount: $amount,
            currency: strtoupper((string) ($stripeInvoice->currency ?? '')),
            invoiceId: $invoiceId,
            subscriptionReference: (string) $subscription->id,
        )];
    }

    /**
     * @return list<PaymentEvent>
     */
    private function classifySubscriptionCreated(object $stripeSubscription, int $gatewayId): array
    {
        if (!$this->stripeObjectBelongsToGateway($stripeSubscription, $gatewayId)) {
            return [];
        }

        $invoiceId = $this->numericMetadata($stripeSubscription, 'invoice_id');
        $clientId = $this->numericMetadata($stripeSubscription, 'client_id');
        if ($invoiceId === null || $clientId === null) {
            return [];
        }

        return [$this->subscriptionStartedEvent($stripeSubscription, $invoiceId)];
    }

    /**
     * @return list<PaymentEvent>
     */
    private function classifySubscriptionDeleted(object $stripeSubscription, int $gatewayId): array
    {
        if (!$this->stripeObjectBelongsToGateway($stripeSubscription, $gatewayId)) {
            return [];
        }

        return [new PaymentEvent(
            kind: EventKind::SubscriptionCancelled,
            reference: (string) $stripeSubscription->id,
            amount: 0.0,
            currency: '',
            subscriptionReference: (string) $stripeSubscription->id,
        )];
    }

    /**
     * Whether a Stripe object was created for this gateway installation.
     * New objects always carry gateway_id metadata; objects predating it
     * are resolved through the Stripe API (subscription/invoice metadata),
     * never the database — this method is callable without a container.
     */
    private function stripeObjectBelongsToGateway(object $stripeObject, int $gatewayId): bool
    {
        $owner = $stripeObject->metadata->gateway_id ?? null;
        if (is_numeric($owner)) {
            return (int) $owner === $gatewayId;
        }

        // Objects predating gateway_id metadata: resolve ownership through
        // the subscription they belong to, via the Stripe API. Anything that
        // still cannot be attributed is ignored rather than risk settling
        // another installation's payment. Stripe API errors bubble up so core
        // answers with a retryable failure instead of acknowledging.
        $subscriptionId = $stripeObject->subscription ?? $this->extractSubscriptionId($stripeObject);
        if (is_string($subscriptionId) && $subscriptionId !== '') {
            $subscription = $this->stripe->v1->subscriptions->retrieve($subscriptionId, []);
            $owner = $subscription->metadata->gateway_id ?? null;

            return is_numeric($owner) && (int) $owner === $gatewayId;
        }

        return false;
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        $subscription = $this->stripe->v1->subscriptions->retrieve($subscriptionId, []);
        if ($subscription->status === \Stripe\Subscription::STATUS_CANCELED) {
            return;
        }

        $this->stripe->v1->subscriptions->cancel($subscriptionId, []);
    }

    public function cancelSubscriptionAtPeriodEnd(string $subscriptionId): void
    {
        $subscription = $this->stripe->v1->subscriptions->retrieve($subscriptionId, []);
        if ($subscription->status === \Stripe\Subscription::STATUS_CANCELED || ($subscription->cancel_at_period_end ?? false)) {
            return;
        }

        $this->stripe->v1->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true]);
    }

    public static function supportsRefunds(): bool
    {
        return true;
    }

    /**
     * Issue a refund in Stripe for a previous payment.
     *
     * @param string               $txnId    PaymentIntent (pi_), charge (ch_), or Stripe invoice (in_) ID
     * @param float                $amount   Refund amount in major units
     * @param string               $currency ISO currency code of the original payment
     * @param array<string,string> $metadata Stamped onto the Stripe refund
     *
     * @return string The created Stripe refund ID (re_...)
     */
    public function refundPayment(string $txnId, float $amount, string $currency, array $metadata = []): string
    {
        $txnId = trim($txnId);
        if ($txnId === '') {
            throw new PaymentException('Cannot issue a Stripe refund without the original Stripe transaction ID.');
        }

        $fractionDigits = $this->getCurrencyFractionDigits($currency);
        $minorUnits = (int) round($amount * (10 ** $fractionDigits));
        if ($minorUnits <= 0) {
            throw new PaymentException('Refund amount must be greater than zero.');
        }

        $params = [
            'amount' => $minorUnits,
            'metadata' => array_map(strval(...), $metadata),
            'reason' => 'requested_by_customer',
        ];

        $params += $this->resolveRefundTarget($txnId);

        $idempotencyKey = 'refund_' . hash('sha256', implode('|', [$txnId, (string) $minorUnits, strtoupper($currency), json_encode($params['metadata'])]));

        try {
            $refund = $this->stripe->v1->refunds->create($params, ['idempotency_key' => $idempotencyKey]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $this->debugLog('Stripe refund failed for ' . $txnId . ': ' . $e->getMessage());

            throw new PaymentException('Stripe refund failed: :error', [':error' => $e->getMessage()]);
        }

        if (empty($refund->id)) {
            throw new PaymentException('Stripe did not return a refund ID.');
        }

        return $refund->id;
    }

    /**
     * List refunds Stripe holds against the same charge or payment intent.
     * Used to spot money a previous FOSSBilling attempt already moved before
     * its credit note was recorded, so a retry reuses it instead of refunding
     * twice. Only actionable refunds (succeeded or pending) are returned.
     *
     * @return list<array{id: string, amount: float, invoice_id: ?string, lines: ?string}>
     */
    public function listRefundsForTransaction(string $txnId, string $currency): array
    {
        $filter = $this->resolveRefundTarget($txnId);
        $filter['limit'] = 100;

        $result = [];
        $cursors = [];
        while (true) {
            try {
                $refunds = $this->stripe->v1->refunds->all($filter);
            } catch (\Stripe\Exception\ApiErrorException $e) {
                throw new PaymentException('Could not list Stripe refunds: :error', [':error' => $e->getMessage()]);
            }

            $page = $refunds->data ?? [];
            foreach ($page as $refund) {
                if (in_array($refund->status ?? '', ['failed', 'canceled'], true)) {
                    continue;
                }
                if (!is_string($refund->id ?? null) || $refund->id === '') {
                    continue;
                }
                $lines = $refund->metadata->lines ?? null;
                $result[] = [
                    'id' => $refund->id,
                    'amount' => $this->getAmountFromMinorUnits((int) ($refund->amount ?? 0), $currency),
                    'invoice_id' => is_string($refund->metadata->invoice_id ?? null) ? $refund->metadata->invoice_id : null,
                    'lines' => is_string($lines) && $lines !== '' ? $lines : null,
                ];
            }
            if (!($refunds->has_more ?? false)) {
                break;
            }
            $last = end($page);
            $cursor = is_object($last) ? ($last->id ?? null) : null;
            if (!is_string($cursor) || $cursor === '' || isset($cursors[$cursor])) {
                throw new PaymentException('Could not list Stripe refunds: invalid pagination cursor.');
            }
            $cursors[$cursor] = true;
            $filter['starting_after'] = $cursor;
        }

        return $result;
    }

    /**
     * Map a stored transaction ID onto the charge or payment intent a Stripe
     * refund must target.
     *
     * @return array{payment_intent?: string, charge?: string}
     */
    private function resolveRefundTarget(string $txnId): array
    {
        if (str_starts_with($txnId, 'pi_')) {
            return ['payment_intent' => $txnId];
        }
        if (str_starts_with($txnId, 'ch_')) {
            return ['charge' => $txnId];
        }
        if (str_starts_with($txnId, 'in_')) {
            return $this->resolveRefundTargetForStripeInvoice($txnId);
        }

        throw new PaymentException('Stripe transaction :txn cannot be refunded automatically. Refund it in the Stripe dashboard instead.', [':txn' => $txnId]);
    }

    /**
     * Resolve a Stripe invoice (in_...) to a charge/payment_intent refund target.
     *
     * @return array{payment_intent?: string, charge?: string}
     */
    private function resolveRefundTargetForStripeInvoice(string $stripeInvoiceId): array
    {
        try {
            // Newer Stripe API versions only populate the payments list, so
            // expand it; legacy payment_intent/charge fields are checked first
            // for accounts that still return them.
            $stripeInvoice = $this->stripe->v1->invoices->retrieve($stripeInvoiceId, ['expand' => ['payments']]);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            throw new PaymentException('Could not load the Stripe invoice :invoice: :error', [':invoice' => $stripeInvoiceId, ':error' => $e->getMessage()]);
        }

        $candidates = [$stripeInvoice->payment_intent ?? null, $stripeInvoice->charge ?? null];
        foreach ($stripeInvoice->payments->data ?? [] as $payment) {
            // Entries that never completed carry no usable refund target, but
            // entries without a status predate it, so only skip known misses.
            $status = $payment->status ?? null;
            if ($status !== null && $status !== 'paid') {
                continue;
            }
            $nested = $payment->payment ?? null;
            if (!is_object($nested)) {
                continue;
            }
            // The payment reference is wrapped: the charge or payment intent
            // sits under its own key, either as an ID or an expanded object.
            foreach (['payment_intent', 'charge'] as $field) {
                $ref = $nested->{$field} ?? null;
                $candidates[] = is_object($ref) ? ($ref->id ?? null) : $ref;
            }
            // Fallback for a directly expanded payment object.
            $candidates[] = $nested->id ?? null;
        }
        foreach ($candidates as $candidate) {
            $target = $this->refundTargetFromId($candidate);
            if ($target !== null) {
                return $target;
            }
        }

        throw new PaymentException('Stripe invoice :invoice has no refundable payment. Refund it in the Stripe dashboard instead.', [':invoice' => $stripeInvoiceId]);
    }

    /**
     * Map a Stripe object ID onto the charge or payment intent a refund
     * targets, using the ID prefix. Anything else (setup intents, invoice
     * IDs) cannot be refunded directly.
     *
     * @return array{payment_intent?: string, charge?: string}|null
     */
    private function refundTargetFromId(mixed $candidate): ?array
    {
        if (!is_string($candidate) || $candidate === '') {
            return null;
        }
        if (str_starts_with($candidate, 'pi_')) {
            return ['payment_intent' => $candidate];
        }
        if (str_starts_with($candidate, 'ch_')) {
            return ['charge' => $candidate];
        }

        return null;
    }

    // The subscription price: the full invoice total.
    public function getAmountInCents(Invoice $invoice): int
    {
        return (int) round($this->di['mod_service']('Invoice')->getTotalWithTax($invoice) * 10 ** $this->getCurrencyFractionDigits((string) $invoice->getCurrency()));
    }

    // A one-time payment charges the balance due: received payments and
    // applied credit are already on the invoice.
    public function getAmountInMinorUnits(Invoice $invoice): int
    {
        return (int) round($this->di['mod_service']('Invoice')->getBalanceDue($invoice) * 10 ** $this->getCurrencyFractionDigits((string) $invoice->getCurrency()));
    }

    private function getAmountFromMinorUnits(int $amount, string $currency): float
    {
        $divisor = 10 ** $this->getCurrencyFractionDigits($currency);

        return $amount / $divisor;
    }

    /**
     * Stripe's own decimal rules, not CLDR's: the currencies in STRIPE_ZERO_DECIMAL_CHARGE_CURRENCIES are sent
     * as-is, the ones in STRIPE_THREE_DECIMAL_CURRENCIES keep three digits, and every other currency
     * (including COP, HUF, IDR, ISK, PKR and UGX, which CLDR lists with no decimals) is sent ×100.
     * See https://docs.stripe.com/currencies.
     */
    private function getCurrencyFractionDigits(string $currency): int
    {
        $currency = strtoupper($currency);
        if (in_array($currency, self::STRIPE_ZERO_DECIMAL_CHARGE_CURRENCIES, true)) {
            return 0;
        }
        if (in_array($currency, self::STRIPE_THREE_DECIMAL_CURRENCIES, true)) {
            return 3;
        }

        return 2;
    }

    public function getInvoiceTitle(Invoice $invoice): string
    {
        $invoiceItems = $this->getInvoiceItemTitles($invoice);

        $params = [
            ':id' => sprintf('%05s', $invoice->getNr()),
            ':serie' => $invoice->getSerie(),
            ':title' => $invoiceItems[0]['title'] ?? '',
        ];
        $title = __trans('Payment for invoice :serie:id [:title]', $params);
        if (\FOSSBilling\Core\Utils\Arr::safeCount($invoiceItems) > 1) {
            $title = __trans('Payment for invoice :serie:id', $params);
        }

        return $title;
    }

    private function getInvoiceItemTitles(Invoice $invoice): array
    {
        return $this->di['em']->getConnection()->fetchAllAssociative(
            'SELECT title FROM invoice_item WHERE invoice_id = :invoice_id',
            ['invoice_id' => $invoice->getId()]
        );
    }

    public function inspectPayment(string $reference, int $invoiceId): array
    {
        if (!str_starts_with($reference, 'pi_')) {
            return ['state' => 'unknown', 'reference' => $reference];
        }
        $intent = $this->stripe->v1->paymentIntents->retrieve($reference, []);
        if ($intent->id !== $reference || (string) ($intent->metadata->invoice_id ?? '') !== (string) $invoiceId
            || (string) ($intent->metadata->gateway_id ?? '') !== (string) $this->gatewayId()) {
            throw new PaymentException('Payment does not belong to this invoice and gateway');
        }

        return [
            'state' => match ($intent->status) {
                'succeeded' => 'settled',
                'processing' => 'pending',
                'canceled', 'requires_payment_method' => 'failed',
                default => 'unknown',
            },
            'reference' => $reference, 'provider_status' => $intent->status,
            'amount' => $this->getAmountFromMinorUnits($intent->amount, $intent->currency),
            'currency' => strtoupper($intent->currency),
        ];
    }

    public function authenticateJsonWebhook(array $data): void
    {
        $this->getVerifiedWebhookEvent($data);
    }

    private function getVerifiedWebhookEvent(array $data, bool $authenticatedAtIntake = false): \Stripe\Event
    {
        $rawBody = $data['http_raw_post_data'] ?? '';
        $sigHeader = $data['server']['HTTP_STRIPE_SIGNATURE'] ?? '';
        $webhookSecret = $this->config['test_mode']
            ? ($this->config['test_webhook_secret'] ?? '')
            : ($this->config['webhook_secret'] ?? '');

        // Webhook events credit funds and mark invoices paid based on their
        // contents, so a verified signature is mandatory. Without a signing
        // secret configured there is no way to distinguish a genuine Stripe
        // event from a forged one, so refuse to process the event at all
        // rather than trusting an unsigned payload.
        if (empty($webhookSecret)) {
            throw new \FOSSBilling\Core\Exception\BaseException('Stripe webhook signing secret is not configured');
        }
        if (empty($sigHeader)) {
            throw new \FOSSBilling\Core\Exception\BaseException('Missing Stripe-Signature header');
        }

        try {
            $event = \Stripe\Webhook::constructEvent($rawBody, $sigHeader, $webhookSecret, $authenticatedAtIntake ? 0 : \Stripe\Webhook::DEFAULT_TOLERANCE);
        } catch (\UnexpectedValueException) {
            throw new \FOSSBilling\Core\Exception\BaseException('Invalid Stripe webhook payload');
        } catch (\Stripe\Exception\SignatureVerificationException) {
            throw new \FOSSBilling\Core\Exception\BaseException('Invalid Stripe webhook signature');
        }

        return $event;
    }

    public function getSubscriptionStatus(string $subscriptionId): string
    {
        $subscription = $this->stripe->v1->subscriptions->retrieve($subscriptionId, []);

        return in_array($subscription->status, ['canceled', 'incomplete_expired'], true)
            ? 'canceled'
            : (($subscription->cancel_at_period_end ?? false)
                ? \Box\Mod\Invoice\ServiceSubscription::STATUS_PENDING_CANCELLATION : 'active');
    }

    private function withStripeObjectLock(string $objectId, int $gatewayId, callable $callback): mixed
    {
        $lockName = 'fb:stripe:' . substr(hash('sha256', $gatewayId . ':' . $objectId), 0, 54);
        $waitStartedAt = hrtime(true);

        if (!NamedLock::acquire($this->di['em']->getConnection(), $lockName, 10)) {
            $waitDurationMs = (hrtime(true) - $waitStartedAt) / 1_000_000;
            $this->di['logger']->warning(
                'Timed out after {duration_ms} ms waiting for Stripe object lock {lock_name}',
                ['duration_ms' => $waitDurationMs, 'lock_name' => $lockName]
            );

            throw new RetryableCallbackException('Timed out waiting to process this Stripe payment');
        }

        try {
            return $callback();
        } finally {
            NamedLock::release($this->di['em']->getConnection(), $lockName);
        }
    }

    /**
     * Handle setup_intent.succeeded webhook for subscription creation.
     *
     * Provides reliability when the customer doesn't return via the redirect
     * flow. Uses the subscription creation idempotency key to prevent
     * duplicates if the redirect also fires.
     */
    private function resolveStripeInvoice(object $paymentObject): ?object
    {
        if (($paymentObject->object ?? '') === 'invoice_payment') {
            if (empty($paymentObject->invoice)) {
                return null;
            }

            try {
                return $this->stripe->v1->invoices->retrieve($paymentObject->invoice, []);
            } catch (\Stripe\Exception\ApiErrorException $e) {
                throw $this->asRetryableOrThrow($e);
            }
        }

        return $paymentObject;
    }

    /**
     * Transient provider failures (connection, rate limit, 429, 5xx) leave the
     * transaction queued for retry; anything else is a terminal classification
     * failure. Mirrors the old adapter's webhook error mapping so a blip does
     * not strand a subscription payment as an error.
     */
    private function asRetryableOrThrow(\Stripe\Exception\ApiErrorException $e): PaymentException|RetryableCallbackException
    {
        if ($e instanceof \Stripe\Exception\ApiConnectionException
            || $e instanceof \Stripe\Exception\RateLimitException
            || $e->getHttpStatus() === 429
            || ($e->getHttpStatus() ?? 0) >= 500) {
            return new RetryableCallbackException('Stripe is temporarily unavailable. Please retry the callback.');
        }

        return new PaymentException('There was an error when processing the Stripe webhook');
    }

    /**
     * Extract the subscription ID from a Stripe invoice object.
     *
     * Handles both the legacy API (where subscription is a top-level field)
     * and API version 2026-06-24+ (where it moved to parent.subscription_details).
     *
     * @param object|null $stripeInvoice The invoice object from Stripe
     *
     * @return string|null The subscription ID (e.g. sub_123), or null if not found
     */
    private function extractSubscriptionId(?object $stripeInvoice): ?string
    {
        if ($stripeInvoice === null) {
            return null;
        }

        // Legacy API: top-level subscription field
        if (!empty($stripeInvoice->subscription)) {
            return $stripeInvoice->subscription;
        }

        // New API (2026-06-24+): nested under parent.subscription_details
        if (!empty($stripeInvoice->parent->subscription_details->subscription)) {
            return $stripeInvoice->parent->subscription_details->subscription;
        }

        // Fallback: check line items for subscription reference
        if (!empty($stripeInvoice->lines->data[0]->parent->subscription_item_details->subscription)) {
            return $stripeInvoice->lines->data[0]->parent->subscription_item_details->subscription;
        }

        return null;
    }

    private function escapeStripeSearchValue(string $value): string
    {
        return str_replace(['\\', '\''], ['\\\\', '\\\''], $value);
    }

    /**
     * Resolve the Stripe customer ID for an invoice's client, preferring a
     * locally cached ID (see {@see PayGatewayCustomer}) over asking Stripe.
     *
     * Per Stripe's own recommended integration pattern - look the customer
     * up in your own database first, and only ask Stripe when you don't
     * have an ID yet - this makes repeat lookups a strongly consistent
     * local read instead of relying on the Search API's eventual
     * consistency for dedup.
     */
    private function getOrCreateCustomer(Invoice $invoice): string
    {
        $gatewayId = (int) $this->config['gateway_id'];
        $clientId = $invoice->getClientId();

        if ($clientId === null) {
            return $this->resolveCustomerIdFromStripe($invoice);
        }

        // Test and live keys are separate Stripe customer namespaces sharing
        // one PayGateway row: the lookup must stay in this request's mode.
        $testMode = !empty($this->config['test_mode']);
        $cached = $this->di['em']->getRepository(PayGatewayCustomer::class)
            ->findOneByGatewayAndClient($gatewayId, $clientId, $testMode);
        if ($cached instanceof PayGatewayCustomer) {
            return $cached->getExternalCustomerId();
        }

        $customerId = $this->resolveCustomerIdFromStripe($invoice);

        return $this->cacheGatewayCustomer($gatewayId, $clientId, $customerId, $testMode);
    }

    /**
     * Resolve a Stripe customer ID for an invoice that isn't cached locally
     * yet - via a one-time Search API lookup (so a buyer who already has a
     * Stripe customer from before this cache existed doesn't get a second
     * one created for them), falling back to creating a new customer. Only
     * ever reached on a cache miss, so the Search API's eventual
     * consistency isn't a steady-state concern here the way it was when
     * every checkout depended on it for dedup.
     */
    private function resolveCustomerIdFromStripe(Invoice $invoice): string
    {
        $validatedEmail = filter_var($invoice->getBuyerEmail(), FILTER_VALIDATE_EMAIL);

        if ($validatedEmail !== false) {
            $customers = $this->stripe->v1->customers->search([
                'query' => "email:'" . $this->escapeStripeSearchValue($validatedEmail) . "'",
                'limit' => 1,
            ]);

            if (count($customers->data) > 0) {
                return $customers->data[0]->id;
            }
        }

        return $this->stripe->v1->customers->create([
            'email' => $invoice->getBuyerEmail(),
            'name' => trim($invoice->getBuyerFirstName() . ' ' . $invoice->getBuyerLastName()),
            'address' => [
                'line1' => $invoice->getBuyerAddress(),
                'city' => $invoice->getBuyerCity(),
                'state' => $invoice->getBuyerState(),
                'postal_code' => $invoice->getBuyerZip(),
                'country' => $invoice->getBuyerCountry(),
            ],
        ])->id;
    }

    /**
     * Persist a resolved customer ID so future lookups for this (gateway,
     * client) pair are a local read, and return the ID that ends up
     * cached. Uses its own isolated EntityManager (see
     * newIsolatedEntityManager()) rather than the shared $this->di['em'] -
     * a unique constraint violation would otherwise leave the EntityManager
     * other callers in this request rely on (e.g. to flush the
     * transaction/invoice being processed) in a closed, unusable state.
     *
     * Two requests for the same (gateway, client) can both miss the cache
     * read in getOrCreateCustomer() and each resolve their own Stripe
     * customer before either persists here. The unique constraint on
     * (pay_gateway_id, client_id, test_mode) stops both rows from existing; the
     * loser re-reads and returns the winner's ID instead of its own, so
     * every caller converges on one customer - the loser's own Stripe
     * customer just ends up orphaned, unused but harmless.
     */
    private function cacheGatewayCustomer(int $gatewayId, int $clientId, string $externalCustomerId, bool $testMode): string
    {
        $em = $this->newIsolatedEntityManager();

        try {
            $record = new PayGatewayCustomer();
            $record->setPayGateway($em->getReference(PayGateway::class, $gatewayId));
            $record->setClientId($clientId);
            $record->setTestMode($testMode);
            $record->setExternalCustomerId($externalCustomerId);

            $em->persist($record);
            $em->flush();

            return $externalCustomerId;
        } catch (UniqueConstraintViolationException) {
            // flush() leaves $em itself closed at this point (Doctrine's own
            // behavior on a failed commit) - reads still work fine on a
            // closed EntityManager, only further writes would need
            // newIsolatedEntityManager() to hand out a fresh one.
            /** @var \Box\Mod\Invoice\Repository\PayGatewayCustomerRepository $repository */
            $repository = $em->getRepository(PayGatewayCustomer::class);
            $winner = $repository->findOneByGatewayAndClient($gatewayId, $clientId, $testMode);

            return $winner instanceof PayGatewayCustomer ? $winner->getExternalCustomerId() : $externalCustomerId;
        }
    }

    public function gatewayId(): int
    {
        return (int) $this->config['gateway_id'];
    }

    public function testMode(): bool
    {
        return !empty($this->config['test_mode']);
    }

    /**
     * The client's saved method for automatic charges, if they kept one:
     * {payment_method, card, auto_pay_at}. Saved while paying or on the
     * Payment methods page; charged by the cron, the client, or staff.
     *
     * @return array{payment_method: string, card: string, auto_pay_at: string}|null
     */
    public function savedCard(int $clientId): ?array
    {
        return $this->di['mod_service']('Invoice', 'SavedCards')->saved($this->gatewayId(), $this->testMode(), $clientId);
    }

    /** The Stripe customer that holds the client's saved cards, or null. */
    private function ownedCustomer(int $clientId): ?string
    {
        $row = $this->di['em']->getRepository(PayGatewayCustomer::class)->findOneByGatewayAndClient($this->gatewayId(), $clientId, $this->testMode());
        $customerId = $row?->hasSavedCards() ? $row->getExternalCustomerId() : null;

        return $customerId !== null && $customerId !== '' ? $customerId : null;
    }

    /**
     * Charges the client's saved card for an invoice's balance (the cron or staff), off session.
     * $attempt names the try, so each one is its own idempotent charge. Returns the PaymentIntent id;
     * a declined card throws InformationException with Stripe's reason.
     */
    public function chargeSavedCard(Invoice $invoice, string $attempt): string
    {
        $card = $this->savedCard((int) $invoice->getClientId());
        $customerId = $this->ownedCustomer((int) $invoice->getClientId());
        if ($card === null || $customerId === null) {
            throw new \FOSSBilling\Core\Exception\InformationException('The client has no saved card.');
        }
        $params = [
            'amount' => $this->getAmountInMinorUnits($invoice),
            'currency' => strtolower((string) $invoice->getCurrency()),
            'customer' => $customerId,
            'payment_method' => $card['payment_method'],
            'off_session' => true,
            'confirm' => true,
            // A saved method needs no redirect; without this Stripe asks for a return_url and refuses.
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
            'description' => $this->getInvoiceTitle($invoice),
            'receipt_email' => $invoice->getBuyerEmail(),
            'metadata' => [
                'client_id' => (string) $invoice->getClientId(),
                'invoice_id' => (string) $invoice->getId(),
                'gateway_id' => (string) $this->config['gateway_id'],
                // Marks the payment as automatic (a bank debit that fails days later emails the client once webhooks handle it).
                'auto_pay' => '1',
            ],
        ];

        try {
            $intent = $this->stripe->v1->paymentIntents->create($params, ['idempotency_key' => sprintf('saved_card_invoice_%d_%s_%s', $invoice->getId(), $attempt, hash('sha256', json_encode($params, JSON_THROW_ON_ERROR)))]);
        } catch (\Stripe\Exception\CardException $e) {
            throw new \FOSSBilling\Core\Exception\InformationException('The card was declined: :reason', [':reason' => $e->getMessage()]);
        }
        // A bank debit stays processing until it clears; the gateway's answer then marks the invoice paid.
        if (!in_array($intent->status, ['succeeded', 'processing'], true)) {
            // Off session there is nobody to complete a bank check (3-D Secure): the client pays by hand.
            throw new \FOSSBilling\Core\Exception\InformationException('The card needs the client to confirm the payment.');
        }

        return $intent->id;
    }

    /** The client's saved cards at Stripe for the Payment methods page: {id, card, default} each. */
    public function cards(int $clientId): array
    {
        $customerId = $this->ownedCustomer($clientId);
        if ($customerId === null) {
            return [];
        }
        $default = $this->savedCard($clientId)['payment_method'] ?? '';
        $cards = [];
        foreach ($this->methodTypes($clientId) as $type) {
            foreach ($this->stripe->v1->customers->allPaymentMethods($customerId, ['type' => $type, 'limit' => 20])->data as $method) {
                $cards[] = ['id' => $method->id, 'card' => $this->cardLabel($method), 'default' => $method->id === $default];
            }
        }
        // A bank account saved before saved bank accounts was turned off still pays: it stays listed, so the client can remove it.
        if ($default !== '' && !in_array($default, array_column($cards, 'id'), true)) {
            $method = $this->stripe->v1->paymentMethods->retrieve($default, []);
            if ($method->customer === $customerId) {
                $cards[] = ['id' => $method->id, 'card' => $this->cardLabel($method), 'default' => true];
            }
        }

        return $cards;
    }

    /** The payment method types a client can save: cards, and with saved bank accounts on, the bank debit of the client's currency. */
    private function methodTypes(int $clientId): array
    {
        if ((string) ($this->config['bank_debits'] ?? '') !== '1') {
            return ['card'];
        }
        $client = $this->di['em']->getRepository(Client::class)->find($clientId);
        $currency = strtolower((string) ($client?->getCurrency() ?? ''));

        return array_filter(['card', self::BANK_DEBITS[$currency] ?? null]);
    }

    /** Whether the client can save a bank account (saved bank accounts on, and a bank debit for the client's currency). */
    public function bankDebit(int $clientId): bool
    {
        return count($this->methodTypes($clientId)) > 1;
    }

    /** A Stripe setup for adding a card or bank account on the Payment methods page: {client_secret, pub_key}. */
    public function cardSetup(int $clientId): array
    {
        $params = [
            'customer' => $this->clientCustomer($clientId),
            'usage' => 'off_session',
            'payment_method_types' => $this->methodTypes($clientId),
            'metadata' => ['client_id' => (string) $clientId, 'gateway_id' => (string) $this->config['gateway_id']],
        ];

        try {
            $intent = $this->stripe->v1->setupIntents->create($params);
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            if ($params['payment_method_types'] === ['card']) {
                throw $e;
            }
            // The bank debit is not turned on in the Stripe dashboard: cards only.
            $this->di['logger']->warning('Stripe: {method} is not available, saving cards only: {message}', ['method' => $params['payment_method_types'][1], 'message' => $e->getMessage()]);
            $intent = $this->stripe->v1->setupIntents->create(['payment_method_types' => ['card']] + $params);
        }

        return ['client_secret' => $intent->client_secret, 'pub_key' => $this->testMode() ? $this->config['test_pub_key'] : $this->config['pub_key']];
    }

    /** After the page confirmed a setup: keeps its card, the default one when the client has none. */
    public function cardAdded(int $clientId, string $setupIntentId): void
    {
        $intent = $this->stripe->v1->setupIntents->retrieve($setupIntentId, []);
        $customerId = $this->ownedCustomer($clientId);
        if (!in_array($intent->status, ['succeeded', 'processing'], true) || $customerId === null || $intent->customer !== $customerId || empty($intent->payment_method)) {
            throw new \FOSSBilling\Core\Exception\InformationException('The payment method was not saved. Please try again.');
        }
        $this->rememberCard($clientId, (string) $intent->payment_method, false);
    }

    /** Makes one of the client's cards the one charged automatically. */
    public function cardDefault(int $clientId, string $paymentMethodId): void
    {
        $this->clientMethod($clientId, $paymentMethodId);
        $this->rememberCard($clientId, $paymentMethodId, true);
    }

    /** Removes a card from the client's Stripe customer (and as the default card). */
    public function cardRemove(int $clientId, string $paymentMethodId): void
    {
        $this->clientMethod($clientId, $paymentMethodId);
        $this->stripe->v1->paymentMethods->detach($paymentMethodId, []);
        $row = $this->di['em']->getRepository(PayGatewayCustomer::class)->findOneByGatewayAndClient($this->gatewayId(), $clientId, $this->testMode());
        if ($row instanceof PayGatewayCustomer && $row->getDefaultPaymentMethod() === $paymentMethodId) {
            $row->setDefaultPaymentMethod(null);
            $row->setDefaultCard(null);
            $this->di['em']->flush();
        }
    }

    /**
     * Checks available cards only for clients with an established saved-card
     * customer. Discovery is read-only: the client must choose a card before
     * it can pay invoices automatically. Never adopt customers by email or
     * promote a subscription cache into card ownership.
     * Checks up to $limit clients after $afterId: {checked, found, next}
     * (next: the id to continue after, or null when all were checked).
     */
    public function findCards(int $afterId, int $limit): array
    {
        $connection = $this->di['em']->getConnection();
        $rows = $connection->fetchAllAssociative(
            'SELECT c.id FROM client c LEFT JOIN pay_gateway_customer g ON g.client_id = c.id AND g.pay_gateway_id = ? AND g.test_mode = ?
              WHERE c.id > ? AND (g.default_payment_method IS NULL OR g.default_payment_method = ?) ORDER BY c.id LIMIT ' . max(1, $limit),
            [$this->gatewayId(), (int) $this->testMode(), $afterId, '']
        );
        $found = 0;
        foreach ($rows as $row) {
            $clientId = (int) $row['id'];
            $customerId = $this->ownedCustomer($clientId);
            if ($customerId === null) {
                continue;
            }
            $customer = $this->stripe->v1->customers->retrieve($customerId, []);
            $default = $customer->invoice_settings->default_payment_method ?? null;
            $method = is_string($default) ? $default : ($default->id ?? null);
            $method ??= $this->stripe->v1->customers->allPaymentMethods($customerId, ['type' => 'card', 'limit' => 1])->data[0]->id ?? null;
            if ($method !== null) {
                ++$found;
            }
        }

        return ['checked' => count($rows), 'found' => $found, 'next' => count($rows) < $limit ? null : (int) end($rows)['id']];
    }

    /** The client's "Save this card" choice (and "Use this card for automatic payments") on invoice $invoiceId's card form, set on the payment before it is confirmed. */
    public function cardSaveChoice(int $clientId, int $invoiceId, string $paymentIntentId, bool $save, bool $makeDefault): void
    {
        $intent = $this->stripe->v1->paymentIntents->retrieve($paymentIntentId, []);
        $customerId = $this->ownedCustomer($clientId);
        if (($intent->metadata['invoice_id'] ?? null) !== (string) $invoiceId || ($intent->metadata['gateway_id'] ?? null) !== (string) $this->gatewayId()
            || $customerId === null || $intent->customer !== $customerId
            || !in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
            throw new \FOSSBilling\Core\Exception\InformationException('This payment cannot be changed. Reload the page and try again.');
        }
        // The metadata only the server sets tells rememberPaidCard() to make the paid card the automatic one.
        $this->stripe->v1->paymentIntents->update($paymentIntentId, ['payment_method_options' => ['card' => ['setup_future_usage' => $save ? 'off_session' : '']], 'metadata' => ['make_default' => $makeDefault ? '1' : '']]);
    }

    /** A successful payment the client chose to save the card with: keeps the card (default when none, or when the client chose it). */
    private function rememberPaidCard(object $paymentIntent, int $clientId, ?int $currentTransactionId = null): void
    {
        $save = ($paymentIntent->setup_future_usage ?? null) === 'off_session' || ($paymentIntent->payment_method_options->card->setup_future_usage ?? null) === 'off_session';
        if (($paymentIntent->status ?? '') !== 'succeeded' || !$save
            || empty($paymentIntent->payment_method) || $clientId <= 0
            || ($paymentIntent->customer ?? null) === null || $paymentIntent->customer !== $this->ownedCustomer($clientId)) {
            return;
        }
        $method = is_string($paymentIntent->payment_method) ? $paymentIntent->payment_method : $paymentIntent->payment_method->id;

        // A payment already recorded is a replay (webhook retry, old return link): it must not undo a default chosen since.
        $makeDefault = ($paymentIntent->metadata->make_default ?? '') === '1'
            && !$this->di['em']->getRepository(Transaction::class)->findProcessingOrProcessedByTxnId($paymentIntent->id, $this->gatewayId(), $currentTransactionId)
            && !$this->di['em']->getRepository(\Box\Mod\Client\Entity\ClientBalance::class)->findOneBy([
                'gatewayReceiptKey' => hash('sha256', $this->gatewayId() . ':' . $paymentIntent->id),
            ]);

        try {
            $this->rememberCard($clientId, $method, $makeDefault);
        } catch (\Throwable $e) {
            // Keeping the card must never stop the payment being recorded; the client can add it again.
            $this->di['logger']->warning('Stripe: the card saved with payment {payment} was not kept: {message}', ['payment' => $paymentIntent->id ?? '', 'message' => $e->getMessage()]);
        }
    }

    /** Keeps a card as the client's default: always with $makeDefault, else only when there is none. */
    private function rememberCard(int $clientId, string $paymentMethodId, bool $makeDefault): void
    {
        $method = $this->stripe->v1->paymentMethods->retrieve($paymentMethodId, []);
        // A method Stripe did not save (paid with another way than the card the client chose to save) cannot be charged later.
        if ($method->customer !== $this->ownedCustomer($clientId)) {
            return;
        }
        $row = $this->di['em']->getRepository(PayGatewayCustomer::class)->findOneByGatewayAndClient($this->gatewayId(), $clientId, $this->testMode());
        if (!$row instanceof PayGatewayCustomer || !$row->hasSavedCards()) {
            return;
        }
        if (!$makeDefault && $row->getDefaultPaymentMethod() !== null && $row->getDefaultPaymentMethod() !== '') {
            return;
        }
        $row->setDefaultPaymentMethod($method->id);
        $row->setDefaultCard($this->cardLabel($method));
        // The card a client saved or chose last pays.
        $row->setAutoPayAt(new \DateTimeImmutable());
        $this->di['em']->flush();
    }

    /** The client's payment method, or an error when it is not on the client's Stripe customer. */
    private function clientMethod(int $clientId, string $paymentMethodId): void
    {
        $customerId = $this->ownedCustomer($clientId);
        $method = $customerId === null ? null : $this->stripe->v1->paymentMethods->retrieve($paymentMethodId, []);
        if ($method === null || $method->customer !== $customerId) {
            throw new \FOSSBilling\Core\Exception\InformationException('Payment method not found.');
        }
    }

    /** "Visa •••• 4242 (12/2028)", "BECS Direct Debit •••• 3456 (000-000)". */
    private function cardLabel(object $method): string
    {
        $card = $method->card ?? null;
        $bank = $method->{$method->type} ?? null;

        return match (true) {
            $card !== null => sprintf('%s •••• %s (%02d/%d)', ucfirst((string) $card->brand), (string) $card->last4, (int) $card->exp_month, (int) $card->exp_year),
            $method->type === 'au_becs_debit' => sprintf('BECS Direct Debit •••• %s (%s)', $bank->last4 ?? '', substr_replace((string) ($bank->bsb_number ?? ''), '-', 3, 0)),
            $method->type === 'sepa_debit' => sprintf('SEPA Direct Debit •••• %s (%s)', $bank->last4 ?? '', $bank->country ?? ''),
            $method->type === 'bacs_debit' => sprintf('Bacs Direct Debit •••• %s (%s)', $bank->last4 ?? '', implode('-', str_split((string) ($bank->sort_code ?? ''), 2))),
            default => (string) $method->type,
        };
    }

    /**
     * The client's saved-card customer, made at Stripe when there is none. Never one found by email:
     * a client could take another person's old email and so their cards. A customer cached for a
     * subscription (possibly found by email) is replaced by the new one.
     */
    private function clientCustomer(int $clientId): string
    {
        $customerId = $this->ownedCustomer($clientId);
        if ($customerId !== null) {
            return $customerId;
        }
        $client = $this->di['em']->getRepository(Client::class)->find($clientId);
        if (!$client instanceof Client) {
            throw new \FOSSBilling\Core\Exception\InformationException('Client not found');
        }
        $customerId = $this->stripe->v1->customers->create([
            'email' => $client->getEmail(),
            'name' => trim($client->getFirstName() . ' ' . $client->getLastName()),
            'metadata' => ['client_id' => (string) $clientId],
        ])->id;
        $this->linkCustomer($clientId, $customerId);

        return $this->ownedCustomer($clientId) ?? $customerId;
    }

    /** Makes $customerId the client's saved-card customer (kept with the subscription customer cache). */
    private function linkCustomer(int $clientId, string $customerId): void
    {
        $repository = $this->di['em']->getRepository(PayGatewayCustomer::class);
        $row = $repository->findOneByGatewayAndClient($this->gatewayId(), $clientId, $this->testMode());
        if ($row === null) {
            $row = new PayGatewayCustomer();
            $row->setPayGateway($this->di['em']->getReference(PayGateway::class, $this->gatewayId()));
            $row->setClientId($clientId);
            $row->setTestMode($this->testMode());
            $row->setExternalCustomerId($customerId);
            $row->setSavedCards(true);

            try {
                $this->di['em']->persist($row);
                $this->di['em']->flush();
            } catch (UniqueConstraintViolationException) {
                $row = $repository->findOneByGatewayAndClient($this->gatewayId(), $clientId, $this->testMode());
            }
        }
        if ($row instanceof PayGatewayCustomer && !$row->hasSavedCards()) {
            $row->setExternalCustomerId($customerId);
            $row->setSavedCards(true);
            $row->setDefaultPaymentMethod(null);
            $row->setDefaultCard(null);
            $this->di['em']->flush();
        }
    }

    private function getOrCreatePriceId(Invoice $invoice, ?string $period = null): string
    {
        $period ??= $this->requireSubscriptionPeriod($invoice);
        $gatewayId = (int) $this->config['gateway_id'];
        $productName = $this->getInvoiceProductName($invoice);
        $amount = $this->getAmountInCents($invoice);
        $currency = strtolower((string) $invoice->getCurrency());
        $recurring = $this->getStripeRecurringParams($period);
        $cacheKey = $this->buildProductCacheKey($productName, $currency, $amount, $recurring);

        $cached = $this->di['em']->getRepository(PayGatewayProduct::class)
            ->findOneByGatewayAndCacheKey($gatewayId, $cacheKey);
        if ($cached instanceof PayGatewayProduct) {
            return $cached->getExternalPriceId();
        }

        [$externalProductId, $externalPriceId] = $this->resolvePriceFromStripe($productName, $amount, $currency, $recurring, $invoice);

        return $this->cacheGatewayProduct($gatewayId, $cacheKey, $productName, $externalProductId, $externalPriceId);
    }

    private function getStripeRecurringParams(string $periodCode): array
    {
        $period = new Period($periodCode);
        $interval = $this->convertPeriodToStripe($period);
        $intervalCount = $period->getQty();

        $maxIntervalCount = match ($interval) {
            'day' => 1095,
            'week' => 156,
            'month' => 36,
            'year' => 3,
            default => 1,
        };

        if ($intervalCount > $maxIntervalCount) {
            throw new PaymentException('The billing period ":period" is not supported by the Stripe payment gateway. The maximum supported interval is :max :interval(s)', [':period' => $periodCode, ':max' => $maxIntervalCount, ':interval' => $interval]);
        }

        return [
            'interval' => $interval,
            'interval_count' => $intervalCount,
        ];
    }

    private function convertPeriodToStripe(Period $period): string
    {
        return match ($period->getUnit()) {
            Period::UNIT_DAY => 'day',
            Period::UNIT_WEEK => 'week',
            Period::UNIT_MONTH => 'month',
            Period::UNIT_YEAR => 'year',
            default => 'month',
        };
    }

    private function getInvoiceProductName(Invoice $invoice): string
    {
        $invoiceItems = $this->getInvoiceItemTitles($invoice);

        if (empty($invoiceItems)) {
            throw new \RuntimeException('No invoice items found for invoice ID: ' . $invoice->getId());
        }

        return $invoiceItems[0]['title'];
    }

    /**
     * @param array{interval: string, interval_count: int} $recurring
     */
    private function buildProductCacheKey(string $productName, string $currency, int $amount, array $recurring): string
    {
        return hash('sha256', implode('|', [
            $productName,
            $currency,
            $amount,
            $recurring['interval'],
            $recurring['interval_count'],
        ]));
    }

    /**
     * Resolve a Stripe product/price pair that isn't cached locally yet -
     * via a one-time Search/List lookup, falling back to creating them.
     * Only ever reached on a cache miss - see resolveCustomerIdFromStripe().
     *
     * @param array{interval: string, interval_count: int} $recurring
     *
     * @return array{0: string, 1: string} the external product ID and price ID
     */
    private function resolvePriceFromStripe(string $productName, int $amount, string $currency, array $recurring, Invoice $invoice): array
    {
        $products = $this->stripe->v1->products->search([
            'query' => "name:'" . $this->escapeStripeSearchValue($productName) . "'",
            'limit' => 1,
        ]);

        $product = count($products->data) > 0
            ? $products->data[0]
            : $this->stripe->v1->products->create([
                'name' => $productName,
                'description' => $this->getInvoiceTitle($invoice),
            ]);

        // Stripe's price list filter only supports 'interval' (not 'interval_count') under
        // 'recurring', so the match below must also compare interval_count explicitly -
        // otherwise a monthly price could be reused for a quarterly/yearly one with the
        // same unit_amount.
        $prices = $this->stripe->v1->prices->all([
            'product' => $product->id,
            'recurring' => ['interval' => $recurring['interval']],
            'currency' => $currency,
            'limit' => 100,
        ]);

        foreach ($prices->data as $existingPrice) {
            if ($existingPrice->unit_amount === $amount && ($existingPrice->recurring->interval_count ?? null) === $recurring['interval_count']) {
                return [$product->id, $existingPrice->id];
            }
        }

        $price = $this->stripe->v1->prices->create([
            'product' => $product->id,
            'unit_amount' => $amount,
            'currency' => $currency,
            'recurring' => $recurring,
        ]);

        return [$product->id, $price->id];
    }

    /**
     * Persist a resolved product/price pair and return the price ID that
     * ends up cached - see cacheGatewayCustomer() for why this uses its own
     * isolated EntityManager and re-reads the winner on a unique constraint
     * violation.
     */
    private function cacheGatewayProduct(int $gatewayId, string $cacheKey, string $name, string $externalProductId, string $externalPriceId): string
    {
        $em = $this->newIsolatedEntityManager();

        try {
            $record = new PayGatewayProduct();
            $record->setPayGateway($em->getReference(PayGateway::class, $gatewayId));
            $record->setCacheKey($cacheKey);
            $record->setName($name);
            $record->setExternalProductId($externalProductId);
            $record->setExternalPriceId($externalPriceId);

            $em->persist($record);
            $em->flush();

            return $externalPriceId;
        } catch (UniqueConstraintViolationException) {
            /** @var \Box\Mod\Invoice\Repository\PayGatewayProductRepository $repository */
            $repository = $em->getRepository(PayGatewayProduct::class);
            $winner = $repository->findOneByGatewayAndCacheKey($gatewayId, $cacheKey);

            return $winner instanceof PayGatewayProduct ? $winner->getExternalPriceId() : $externalPriceId;
        }
    }

    private function requireSubscriptionPeriod(Invoice $invoice): string
    {
        return $this->di['mod_service']('Invoice', 'Subscription')->getSubscriptionPeriod($invoice)
            ?? throw new \FOSSBilling\Core\Exception\InformationException('This invoice is no longer eligible for a subscription. Please use a one-time payment.');
    }

    protected function _generateForm(Invoice $invoice, CheckoutUrls $urls): string
    {
        $intentParams = [
            'amount' => $this->getAmountInMinorUnits($invoice),
            'currency' => strtolower((string) $invoice->getCurrency()),
            'description' => $this->getInvoiceTitle($invoice),
            'automatic_payment_methods' => ['enabled' => true],
            'receipt_email' => $invoice->getBuyerEmail(),
            'metadata' => [
                'client_id' => (string) $invoice->getClientId(),
                'invoice_id' => (string) $invoice->getId(),
                'gateway_id' => (string) $this->config['gateway_id'],
                // Lets handleWebhook() verify the charge currency without a database lookup.
                'currency' => strtolower((string) $invoice->getCurrency()),
            ],
        ];
        // A signed-in client paying their own invoice may save the card (and use a saved
        // one), through a customer session.
        $customerSession = null;
        $saveCard = null;
        $autoCard = null;
        $loggedInClientId = isset($this->di['loggedin_client']) ? (int) $this->di['loggedin_client']->getId() : 0;
        if ($loggedInClientId > 0 && $loggedInClientId === (int) $invoice->getClientId()) {
            try {
                $customerId = $this->clientCustomer((int) $invoice->getClientId());
                $autoCard = $this->savedCard((int) $invoice->getClientId());
                $customerSession = $this->stripe->v1->customerSessions->create([
                    'customer' => $customerId,
                    'components' => ['payment_element' => ['enabled' => true, 'features' => [
                        'payment_method_redisplay' => 'enabled',
                        // Cards saved on the Payment methods page are "unspecified", which Stripe hides by default.
                        'payment_method_allow_redisplay_filters' => ['always', 'limited', 'unspecified'],
                        // Our own "Save this card" box: Stripe's box is always unticked.
                        'payment_method_save' => 'disabled',
                        'payment_method_remove' => 'disabled',
                    ]]],
                ]);
                $intentParams['customer'] = $customerId;
                $saveCard = true;
                $intentParams['payment_method_options'] = ['card' => ['setup_future_usage' => 'off_session']];
            } catch (\Throwable $e) {
                // Saving a card is extra: the client can always pay without it.
                $this->di['logger']->warning('Stripe: no saved cards on invoice #{id}: {message}', ['id' => $invoice->getId(), 'message' => $e->getMessage()]);
            }
        }
        $idempotencyKey = sprintf(
            'one_time_invoice_%d_gateway_%d_%s',
            $invoice->getId(),
            $this->config['gateway_id'],
            hash('sha256', json_encode($intentParams, JSON_THROW_ON_ERROR))
        );
        $intent = $this->stripe->v1->paymentIntents->create($intentParams, ['idempotency_key' => $idempotencyKey]);

        $pubKey = ($this->config['test_mode']) ? $this->config['test_pub_key'] : $this->config['pub_key'];

        $form = '<form id="payment-form" data-secret=":intent_secret">
                <div class="loading" style="display:none;"><span>{% trans \'Loading ...\' %}</span></div>
                <script src="https://js.stripe.com/v3/"></script>

                    <div id="error-message">
                        <!-- Error messages will be displayed here -->
                    </div>
                    <div id="payment-element">
                        <!-- Stripe Elements will create form elements here -->
                    </div>
:save_card

                    <button id="submit" class="btn btn-primary mt-2" style="margin-top: 0.5em;">Submit</button>

                <script>
                    const stripe = Stripe(\':pub_key\');

                    var stripeAppearance = {
                        theme: (document.documentElement.getAttribute(\'data-bs-theme\') === \'dark\'
                                || localStorage.getItem(\'theme\') === \'dark\')
                            ? \'night\'
                            : \'stripe\'
                    };

                    var elements = stripe.elements({
                        clientSecret: \':intent_secret\',
                        appearance: stripeAppearance,:customer_session
                      });

                    var paymentElement = elements.create(\'payment\', {
                        billingDetails: {
                            name: \'never\',
                            email: \'never\',
                        },
                    });

                    paymentElement.mount(\'#payment-element\');

                    const form = document.getElementById(\'payment-form\');
                    const saveCard = document.getElementById(\'fb-save-card\');
                    const cardDefault = document.getElementById(\'fb-card-default\');
                    let newCard = true;
                    if (saveCard) {
                        // The save boxes are for a new card only: not a saved method (payment_method).
                        paymentElement.on(\'change\', (event) => {
                            newCard = event.value.type === \'card\' && !event.value.payment_method;
                            document.getElementById(\'fb-save-card-box\').hidden = !newCard;
                        });
                        saveCard.addEventListener(\'change\', () => {
                            if (cardDefault) {
                                document.getElementById(\'fb-card-default-box\').hidden = !saveCard.checked;
                            }
                        });
                    }

                    form.addEventListener(\'submit\', async (event) => {
                    event.preventDefault();

                    if (saveCard) {
                        const save = newCard && saveCard.checked;
                        try {
                            await new Promise((resolve, reject) => {
                                FOSSBilling.api.client.post(\'invoice/card_save_choice\', {hash: \':invoice_hash\', gateway_id: \':gateway_id\', intent: \':intent_id\', save: save ? 1 : 0, make_default: save && cardDefault && cardDefault.checked ? 1 : 0}, resolve, reject);
                            });
                            const updated = await elements.fetchUpdates();
                            if (updated.error) {
                                throw updated.error;
                            }
                        } catch (saveError) {
                            const messageContainer = document.querySelector(\'#error-message\');
                            messageContainer.innerHTML = `<p class="alert alert-danger">${saveError.message}</p>`;
                            return;
                        }
                    }

                    const {error} = await stripe.confirmPayment({
                        elements,
                        confirmParams: {
                            return_url: \':callbackUrl&redirect=true&invoice_hash=:invoice_hash\',
                            payment_method_data: {
                                billing_details: {
                                    name: :buyer_name,
                                    email: :buyer_email,
                                },
                            },
                        },
                    });

                    if (error) {
                        const messageContainer = document.querySelector(\'#error-message\');
                        messageContainer.innerHTML = `<p class="alert alert-danger">${error.message}</p>`;
                    }
                    });

                  </script>
                </form>';

        $bindings = [
            ':pub_key' => $pubKey,
            ':intent_secret' => $intent->client_secret,
            ':intent_id' => $intent->id,
            ':gateway_id' => (string) $this->gatewayId(),
            ':save_card' => $saveCard === null ? '' : sprintf(
                '<div id="fb-save-card-box" class="mt-2"><div class="form-check"><input class="form-check-input" type="checkbox" id="fb-save-card" checked><label class="form-check-label" for="fb-save-card">%s</label><div class="form-text">%s</div></div>%s</div>',
                htmlspecialchars(__trans('Save this card for future invoices'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($autoCard === null
                    ? __trans('This card will pay this account\'s invoices automatically. You can remove it on the Payment methods page.')
                    : __trans('A saved card can pay this account\'s invoices automatically. You can remove it on the Payment methods page.'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                $autoCard === null ? '' : sprintf(
                    '<div class="form-check" id="fb-card-default-box"><input class="form-check-input" type="checkbox" id="fb-card-default"><label class="form-check-label" for="fb-card-default">%s</label></div>',
                    htmlspecialchars(__trans('Use this card for automatic payments instead of :card', [':card' => $autoCard['card']]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            ),
            ':buyer_email' => self::encodeJsString((string) $invoice->getBuyerEmail()),
            ':buyer_name' => self::encodeJsString(trim($invoice->getBuyerFirstName() . ' ' . $invoice->getBuyerLastName())),
            ':callbackUrl' => $urls->callback . '&redirect=true&invoice_hash=' . urlencode((string) $invoice->getHash()),
            ':invoice_hash' => $invoice->getHash(),
            ':customer_session' => $customerSession === null ? '' : ' customerSessionClientSecret: ' . self::encodeJsString((string) $customerSession->client_secret) . ',',
        ];

        return strtr($form, $bindings);
    }

    protected function _generateSubscriptionForm(Invoice $invoice, CheckoutUrls $urls): string
    {
        // This is the sole point where the Stripe customer/product/price are
        // resolved for a subscription checkout, but the checkout page can be
        // loaded more than once for the same invoice (a reload, a duplicate
        // tab, the user pressing back and forward). getOrCreateCustomer()
        // and getOrCreatePriceId() are each individually safe to call from
        // two such loads at once (see their docblocks), but locking on the
        // invoice ID here still avoids two loads redundantly repeating the
        // same cache lookups and Stripe calls, and the idempotency key on
        // setupIntents->create() below makes a second load reuse the very
        // same setup intent instead of creating another one.
        return $this->withStripeObjectLock(
            'gen_subscription_form_invoice_' . $invoice->getId(),
            (int) $this->config['gateway_id'],
            fn (): string => $this->generateSubscriptionFormUnderLock($invoice, $urls)
        );
    }

    private function generateSubscriptionFormUnderLock(Invoice $invoice, CheckoutUrls $urls): string
    {
        $customerId = $this->getOrCreateCustomer($invoice);
        $priceId = $this->getOrCreatePriceId($invoice);

        $setupIntentParams = [
            'customer' => $customerId,
            'allowed_payment_method_types' => ['card'],
            'usage' => 'off_session',
            'metadata' => [
                'invoice_id' => (string) $invoice->getId(),
                'price_id' => $priceId,
                'gateway_id' => (string) $this->config['gateway_id'],
                'currency' => strtolower((string) $invoice->getCurrency()),
            ],
        ];
        // Hashing the resolved params into the key, like _generateForm() does for
        // one-time payments, covers the case where they legitimately differ between
        // two loads of the same invoice's checkout page (e.g. an admin edits the
        // invoice's items/amount between them) - reusing a plain invoice-id key
        // across that would hit the same idempotency_error this file exists to avoid.
        $idempotencyKey = sprintf(
            'setup_invoice_%d_gateway_%d_%s',
            $invoice->getId(),
            $this->config['gateway_id'],
            hash('sha256', json_encode($setupIntentParams, JSON_THROW_ON_ERROR))
        );
        $setupIntent = $this->stripe->v1->setupIntents->create($setupIntentParams, ['idempotency_key' => $idempotencyKey]);

        $pubKey = ($this->config['test_mode']) ? $this->config['test_pub_key'] : $this->config['pub_key'];

        $form = '<form id="subscription-form" data-secret=":setup_intent_secret">
                <div class="loading" style="display:none;"><span>{% trans \'Loading ...\' %}</span></div>
                <script src="https://js.stripe.com/v3/"></script>

                    <div id="error-message">
                    </div>
                    <div id="payment-element">
                    </div>

                    <button id="submit" class="btn btn-primary mt-2" style="margin-top: 0.5em;">Subscribe</button>

                <script>
                    const stripe = Stripe(\':pub_key\');

                    var elements = stripe.elements({
                        clientSecret: \':setup_intent_secret\',
                    });

                    var paymentElement = elements.create(\'payment\', {
                        billingDetails: {
                            name: \'never\',
                            email: \'never\',
                        },
                    });

                    paymentElement.mount(\'#payment-element\');

                    const form = document.getElementById(\'subscription-form\');

                    form.addEventListener(\'submit\', async (event) => {
                        event.preventDefault();

                        const {error} = await stripe.confirmSetup({
                            elements,
                            confirmParams: {
                                return_url: \':callbackUrl&redirect=true&invoice_hash=:invoice_hash\',
                                payment_method_data: {
                                    billing_details: {
                                        name: :buyer_name,
                                        email: :buyer_email,
                                    },
                                },
                            },
                        });

                        if (error) {
                            const messageContainer = document.querySelector(\'#error-message\');
                            messageContainer.innerHTML = `<p class="alert alert-danger">${error.message}</p>`;
                        }
                    });
                </script>
            </form>';

        $bindings = [
            ':pub_key' => $pubKey,
            ':setup_intent_secret' => $setupIntent->client_secret,
            ':buyer_email' => self::encodeJsString($invoice->getBuyerEmail() ?? ''),
            ':buyer_name' => self::encodeJsString(trim($invoice->getBuyerFirstName() . ' ' . $invoice->getBuyerLastName())),
            ':callbackUrl' => $urls->callback . '&redirect=true&invoice_hash=' . urlencode((string) $invoice->getHash()),
            ':invoice_hash' => $invoice->getHash(),
        ];

        return strtr($form, $bindings);
    }
}
