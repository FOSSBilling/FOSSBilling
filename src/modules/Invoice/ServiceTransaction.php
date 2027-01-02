<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Invoice;

use Box\Mod\Client\Entity\Client;
use Box\Mod\Client\Entity\ClientBalance;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\Event\AfterAdminTransactionCreateEvent;
use Box\Mod\Invoice\Event\AfterAdminTransactionProcessEvent;
use Box\Mod\Invoice\Event\AfterAdminTransactionUpdateEvent;
use Box\Mod\Invoice\Event\BeforeAdminTransactionCreateEvent;
use Box\Mod\Invoice\Event\BeforeAdminTransactionUpdateEvent;
use Box\Mod\Invoice\Repository\TransactionRepository;
use FOSSBilling\Core\Api\DateTimeFormat;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use FOSSBilling\Core\Doctrine\EntityManagerFactory;
use FOSSBilling\Core\Doctrine\NamedLock;
use FOSSBilling\Core\Doctrine\RowLock;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Extension\Contract\Payment\EventKind;
use FOSSBilling\Core\Extension\Contract\Payment\Exception as PaymentException;
use FOSSBilling\Core\Extension\Contract\Payment\HandlesWebhooks;
use FOSSBilling\Core\Extension\Contract\Payment\PaymentEvent;
use FOSSBilling\Core\Extension\Contract\Payment\WebhookRequest;
use FOSSBilling\Core\Payment\OwnershipLost;
use FOSSBilling\Core\Payment\ProcessingFence;

class ServiceTransaction implements InjectionAwareInterface
{
    private const int PROCESSING_RECOVERY_TIMEOUT = 300;

    private const string COMPLETION_READY = '(gateway_completion_state IN ('
        . Transaction::GATEWAY_COMPLETION_PENDING . ', ' . Transaction::GATEWAY_SETTLEMENT_PENDING . ')'
        . ' OR (gateway_completion_state IN (' . Transaction::GATEWAY_COMPLETION_RUNNING . ', ' . Transaction::GATEWAY_SETTLEMENT_RUNNING . ')'
        . ' AND (updated_at IS NULL OR updated_at <= ?)))';

    /** @var list<string> */
    private const array CREATE_EVENT_INPUT_FIELDS = [
        'amount', 'currency', 'gateway_id', 'invoice_id', 'skip_validation', 'source', 'txn_id', 'txn_status', 'type',
    ];

    protected ?\Pimple\Container $di = null;
    private ?bool $transactionIpnHashColumnExists = null;

    /** @var array<int, string> tokens acquired by this worker, independent of ORM refreshes */
    private array $processingTokens = [];

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getTransactionRepository(): TransactionRepository
    {
        // Another service can replace a closed entity manager during recovery.
        // Repositories belong to their manager and must not outlive it.
        return $this->di['em']->getRepository(Transaction::class);
    }

    protected function resetEntityManager(): void
    {
        $connection = $this->di['em']->getConnection();
        unset($this->di['em']);
        $this->di['em'] = $this->createEntityManager($connection);
    }

    protected function createEntityManager(?\Doctrine\DBAL\Connection $connection = null): \Doctrine\ORM\EntityManagerInterface
    {
        return EntityManagerFactory::create($connection);
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function processReceivedATransactions(): bool
    {
        $this->di['logger']->info('Executed action to process received transactions');
        $received = $this->getReceived();
        foreach ($received as $transaction) {
            $txId = $transaction['id'] ?? null;
            $model = $this->getTransactionRepository()->find((int) $txId);
            if ($model === null) {
                continue;
            }

            // Offline gateways settle through explicit admin approval, never
            // through callback retries: the cron has no approval authority.
            $gateway = $model->getGateway();
            if ($gateway instanceof PayGateway && ServicePayGateway::isManualApprovalGateway($gateway->getGateway())) {
                $this->di['logger']->info('Skipped processing transaction #{id}: manual approval required', ['id' => $model->getId()]);

                continue;
            }

            try {
                $this->preProcessTransaction($model);
            } catch (\Throwable $exception) {
                if ($exception instanceof OwnershipLost) {
                    break;
                }
                if ($exception instanceof Exception\RetryableCallbackException) {
                    // Expected temporary refusal (e.g. a deletion hold): the
                    // transaction was restored to RECEIVED for a later run.
                    // Rebuild the manager if the guard closed it and move on,
                    // so this row cannot starve older rows in this run.
                    if (!$this->di['em']->isOpen()) {
                        $this->resetEntityManager();
                    }

                    continue;
                }
                // A closed manager cannot safely claim more work for this batch.
                if (!$this->di['em']->isOpen()) {
                    break;
                }
            }
        }

        return true;
    }

    /** Serialize transaction edits with settlement and validate current financial history. */
    public function update(Transaction $model, array $data): bool
    {
        $em = $this->di['em'];

        $updated = $em->wrapInTransaction(function () use ($em, $model, $data): bool {
            $db = $em->getConnection();
            $table = $db->quoteSingleIdentifier('transaction');
            $id = (int) $model->getId();
            if ($db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                $db->executeStatement("UPDATE {$table} SET status = status WHERE id = ?", [$id]);
            }
            $status = $db->fetchOne("SELECT status FROM {$table} WHERE id = ?" . RowLock::suffix($db), [$id]);
            if ($status === false) {
                throw new InformationException('Transaction not found.');
            }
            if ($status === Transaction::STATUS_PROCESSING && ProcessingFence::claims() === []
                && array_diff(array_keys($data), ['id', 'note', 'error', 'error_code']) !== []) {
                throw new InformationException('Release the interrupted transaction before editing payment fields.');
            }
            $receiptBacked = $this->hasGatewayReceipt($model);
            if ($status === Transaction::STATUS_PROCESSED || $status !== $model->getStatus() || $receiptBacked) {
                $em->refresh($model);
            }

            return $this->applyUpdate($model, $data, $receiptBacked);
        });
        $this->di['event_dispatcher']->dispatch(new AfterAdminTransactionUpdateEvent((int) $model->getId()));

        return $updated;
    }

    private function hasGatewayReceipt(Transaction $model): bool
    {
        $id = (int) $model->getId();
        if ($id <= 0) {
            return false;
        }

        return $this->di['em']->getConnection()->fetchOne(
            'SELECT 1 FROM client_balance WHERE gateway_transaction_id = ? AND gateway_receipt_key IS NOT NULL LIMIT 1',
            [$id],
        ) !== false;
    }

    private function applyUpdate(Transaction $model, array $data, bool $receiptBacked = false): bool
    {
        $transactionId = (int) $model->getId();
        $this->di['event_dispatcher']->dispatch(new BeforeAdminTransactionUpdateEvent($transactionId));

        // A processed transaction, or one with a linked verified gateway
        // receipt, records money that already moved. Its history fields are
        // frozen; only operational annotations (note, error, error code) may
        // still be edited, so a deferred receipt stays bound to its invoice
        // and amount until settlement completes.
        if ($model->getStatus() === Transaction::STATUS_PROCESSED || $receiptBacked) {
            $this->assertNoProcessedHistoryChange($model, $data);
        }

        $invoice = !empty($data['invoice_id'])
            ? $this->di['em']->getRepository(Invoice::class)->find((int) $data['invoice_id'])
            : $model->getInvoice();
        if ($model->getStatus() !== Transaction::STATUS_PROCESSED
            && ($data['status'] ?? $model->getStatus()) === Transaction::STATUS_PROCESSED
            && (float) ($data['amount'] ?? $model->getAmount()) != 0.0 && $invoice instanceof Invoice
            && strcasecmp((string) ($data['currency'] ?? $model->getCurrency()), (string) $invoice->getCurrency()) !== 0) {
            throw new InformationException('Payment currency does not match the invoice.');
        }
        if (!empty($data['invoice_id'])) {
            $invoice = $this->di['em']->getRepository(Invoice::class)->find((int) $data['invoice_id']);
            if (!$invoice instanceof Invoice) {
                throw new InformationException('Invoice not found');
            }
            if ($model->getStatus() !== Transaction::STATUS_PROCESSED) {
                $this->assertInvoiceAcceptsTransactions($invoice);
            }
            $model->setInvoice($invoice);
        }
        $model->setTxnId(isset($data['txn_id']) ? (string) $data['txn_id'] : $model->getTxnId());
        $model->setTxnStatus($data['txn_status'] ?? $model->getTxnStatus());
        if (!empty($data['gateway_id'])) {
            $gateway = $this->di['em']->getRepository(PayGateway::class)->find((int) $data['gateway_id']);
            if (!$gateway instanceof PayGateway) {
                throw new InformationException('Payment gateway not found');
            }
            $model->setGateway($gateway);
        }
        $model->setAmount(isset($data['amount']) ? (string) $data['amount'] : $model->getAmount());
        $model->setCurrency($data['currency'] ?? $model->getCurrency());
        $model->setType($data['type'] ?? $model->getType());
        $model->setSId($data['s_id'] ?? $model->getSId());
        $model->setSPeriod($data['s_period'] ?? $model->getSPeriod());
        $model->setNote($data['note'] ?? $model->getNote());
        $model->setStatus($data['status'] ?? $model->getStatus());
        $model->setError($data['error'] ?? $model->getError());
        $model->setErrorCode(isset($data['error_code']) ? (int) $data['error_code'] : $model->getErrorCode());
        $model->setUpdatedAt(new \DateTimeImmutable());
        $this->di['em']->flush();

        $this->di['logger']->info('Updated transaction #{model_id}', ['model_id' => $model->getId()]);

        return true;
    }

    public function createAndProcess($ipn): ?int
    {
        $id = $this->create($ipn);

        $tx = $this->getTransactionRepository()->find((int) $id);
        if ($tx === null) {
            return $id;
        }
        if ($tx->getStatus() === Transaction::STATUS_PROCESSED && empty($tx->getError()) && $tx->getGatewayCompletionState() === Transaction::GATEWAY_COMPLETION_DONE) {
            return $id;
        }

        // A duplicate IPN delivery may be creating-and-processing the same
        // logical payment concurrently; the loser returns the id untouched.
        if (!$this->claimForProcessing((int) $id)) {
            $this->di['logger']->info('Skipped processing transaction #{id}: already claimed by another worker', ['id' => $id]);

            return $id;
        }

        $this->processTransactionWithErrorHandling((int) $id);

        return $id;
    }

    /**
     * Process a transaction by ID, catching and logging any errors.
     *
     * Used for asynchronous webhook processing where the HTTP response has
     * already been sent (e.g. via fastcgi_finish_request). Ensures errors
     * are recorded on the transaction without propagating to the caller.
     */
    public function processAndCatchErrors(int $id): void
    {
        $tx = $this->getTransactionRepository()->find($id);
        if ($tx === null) {
            return;
        }
        if ($tx->getStatus() === Transaction::STATUS_PROCESSED && empty($tx->getError()) && $tx->getGatewayCompletionState() === Transaction::GATEWAY_COMPLETION_DONE) {
            return;
        }

        // Webhook retries can arrive while an earlier delivery is still
        // being processed; the loser leaves the row to its owner.
        if (!$this->claimForProcessing($id)) {
            return;
        }

        try {
            $this->processTransaction($id);
        } catch (\Throwable $e) {
            $this->markTransactionError($id, $e);
        }
    }

    private function processTransactionWithErrorHandling(int $id): mixed
    {
        try {
            return $this->processTransaction($id);
        } catch (\Throwable $e) {
            $this->markTransactionError($id, $e);

            throw $e;
        }
    }

    public const MAX_CALLBACK_BODY_SIZE = 1048576;

    /**
     * The only parts of a callback's $_SERVER that are stored with the transaction. Everything else is
     * dropped, in particular the Cookie header (session ids), Authorization and PHP_AUTH_* credentials, and
     * the process environment that PHP-FPM exposes through $_SERVER. REQUEST_TIME_FLOAT stays: the IPN
     * hash below covers the stored payload, and it is what keeps two identical callbacks apart.
     */
    private const array STORED_SERVER_KEYS = [
        'REMOTE_ADDR', 'REQUEST_METHOD', 'REQUEST_URI', 'QUERY_STRING', 'REQUEST_TIME', 'REQUEST_TIME_FLOAT',
        'REQUEST_SCHEME', 'SERVER_NAME', 'SERVER_PORT', 'HTTPS', 'CONTENT_TYPE', 'CONTENT_LENGTH',
        'HTTP_HOST', 'HTTP_USER_AGENT', 'HTTP_REFERER', 'HTTP_ORIGIN',
        'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP',
    ];

    /** Webhook signature headers (Stripe-Signature, PayPal-Transmission-Sig...) stay with the stored callback. */
    private const string SIGNATURE_HEADER_PATTERN = '/^HTTP_[A-Z0-9_]*(?:SIGNATURE|_SIG|HMAC|DIGEST)(?:_[0-9]+)?$/';

    private function authenticateJsonCallback(array $data): ?int
    {
        $rawBody = $data['http_raw_post_data'] ?? '';
        if (!is_string($rawBody) || strlen($rawBody) > self::MAX_CALLBACK_BODY_SIZE) {
            throw new InformationException('Invalid callback body');
        }

        $body = ltrim($rawBody);
        $server = is_array($data['server'] ?? null) ? $data['server'] : [];
        $contentType = $server['CONTENT_TYPE'] ?? '';
        $isJson = str_starts_with($body, '{') || str_starts_with($body, '[')
            || (is_string($contentType) && str_contains(strtolower($contentType), 'json'))
            || isset($server['HTTP_STRIPE_SIGNATURE'])
            || ($body !== '' && json_validate($rawBody));
        if (!$isJson) {
            return null;
        }

        // Authenticate before lifecycle listeners, deduplication, logging or storage.
        // Neither the claimed source nor skip_validation grants callback authority.
        $gateway = empty($data['gateway_id']) ? null
            : $this->di['em']->getRepository(PayGateway::class)->find((int) $data['gateway_id']);
        if (!$gateway instanceof PayGateway) {
            throw new InformationException('Invalid payment gateway');
        }
        $adapter = $this->di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
        if (!$adapter instanceof \FOSSBilling\Core\Payment\JsonWebhookAuthenticatorInterface) {
            throw new InformationException('Payment gateway does not support authenticated JSON callbacks');
        }
        $adapter->authenticateJsonWebhook($data);

        return $gateway->getId();
    }

    public function create(array $data): ?int
    {
        $authenticatedGatewayId = $this->authenticateJsonCallback($data);
        $this->di['event_dispatcher']->dispatch(new BeforeAdminTransactionCreateEvent($this->getSafeCreateEventInput($data)));

        $skip_validation = \FOSSBilling\Core\Utils\Normalizer::normalizeBoolean($data['skip_validation'] ?? false);
        if (!empty($data['gateway_id'])) {
            try {
                $gateway = $this->di['em']->getRepository(PayGateway::class)->find((int) $data['gateway_id']);
            } catch (\Exception) {
                $gateway = null;
            }
            if ($gateway === null) {
                if (isset($this->di['logger'])) {
                    $this->di['logger']->warning('IPN with invalid gateway_id rejected: ' . $data['gateway_id']);
                }

                throw new InformationException('Invalid payment gateway');
            }
        }
        if (!$skip_validation) {
            if (!isset($data['invoice_id'])) {
                throw new InformationException('Transaction invoice ID is missing');
            }

            if (!isset($data['gateway_id'])) {
                throw new InformationException('Payment gateway ID is missing');
            }
            $invoice = $this->di['em']->getRepository(Invoice::class)->find($data['invoice_id']);
            if ($invoice === null) {
                throw new InformationException('Invoice was not found');
            }
            if ($this->di['em']->getRepository(PayGateway::class)->find((int) $data['gateway_id']) === null) {
                throw new \FOSSBilling\Core\Exception\BaseException('Gateway was not found');
            }
        }

        // Early duplicate check: if gateway + external transaction identifier already exists
        // and is processed, return the existing transaction id to ensure idempotency.
        $txnIdCandidate = $data['txn_id']
            ?? ($data['post']['txn_id'] ?? null)
            ?? ($data['get']['txn_id'] ?? null)
            ?? ($data['post']['payment_intent'] ?? null)
            ?? ($data['get']['payment_intent'] ?? null);
        if ($txnIdCandidate && !empty($data['gateway_id'])) {
            $existing = $this->getTransactionRepository()->findOneByTxnIdAndGatewayId((string) $txnIdCandidate, (int) $data['gateway_id']);
            if ($existing !== null && $existing->getStatus() === Transaction::STATUS_PROCESSED) {
                $this->di['logger']->info('Duplicate transaction ignored, returning existing processed transaction #{existing_id}', ['existing_id' => $existing->getId()]);

                return $existing->getId();
            }
        }

        // Provenance metadata only: `source` records where the payload claims
        // to come from, but it never authorizes settlement. Offline payments
        // settle through explicit admin approval, automated ones through
        // gateway-signed verification — never through this string.
        $ipn = [
            'source' => is_string($data['source'] ?? null) ? $data['source'] : null,
            'get' => (isset($data['get']) && is_array($data['get'])) ? $data['get'] : null,
            'post' => (isset($data['post']) && is_array($data['post'])) ? $data['post'] : null,
            'http_raw_post_data' => $data['http_raw_post_data'] ?? null,
            'server' => $this->filterServerData($data['server'] ?? null),
        ];

        // Fallback dedupe: compute a canonical hash of the IPN payload and
        // look up an existing transaction by (gateway_id, ipn_hash).
        $ipn_hash = $this->ipnHash($ipn);
        if ($authenticatedGatewayId !== null) {
            $ipn['authenticated_gateway_id'] = $authenticatedGatewayId;
        }
        $supportsIpnHash = $this->supportsTransactionIpnHash();
        if ($supportsIpnHash && !empty($data['gateway_id']) && !empty($ipn_hash)) {
            $existingByHash = $this->getTransactionRepository()->findOneByGatewayIdAndIpnHash((int) $data['gateway_id'], $ipn_hash);
            if ($existingByHash !== null) {
                $this->di['logger']->info('Duplicate transaction detected by IPN hash, returning existing transaction #{transaction_id}', ['transaction_id' => $existingByHash->getId()]);

                return $existingByHash->getId();
            }
        }

        $transaction = new Transaction();
        if (isset($data['gateway_id'])) {
            $transaction->setGateway($this->di['em']->getRepository(PayGateway::class)->find((int) $data['gateway_id']));
        }
        if (isset($data['invoice_id'])) {
            $transaction->setInvoice($this->di['em']->getRepository(Invoice::class)->find((int) $data['invoice_id']));
        }
        $transaction->setTxnId($data['txn_id'] ?? null);
        if ($supportsIpnHash) {
            $transaction->setIpnHash($ipn_hash ?? null);
        }
        $transaction->setStatus(Transaction::STATUS_RECEIVED);
        $transaction->setIp($this->di['request']->getClientIp());
        $transaction->setIpn($ipn);
        $transaction->setNote($data['note'] ?? null);
        $this->di['em']->persist($transaction);
        $this->di['em']->flush();
        $newId = (int) $transaction->getId();

        $this->di['logger']->info('Received transaction {transaction_id} from payment gateway {gateway_id}', ['transaction_id' => $newId, 'gateway_id' => $transaction->getGateway()?->getId()]);

        $this->di['event_dispatcher']->dispatch(new AfterAdminTransactionCreateEvent($newId));

        return $newId;
    }

    /**
     * Reduce a callback's $_SERVER to what is worth keeping with the transaction, which admins can read
     * through the API.
     */
    private function filterServerData(mixed $server): ?array
    {
        if (!is_array($server)) {
            return null;
        }

        $kept = [];
        foreach ($server as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::STORED_SERVER_KEYS, true) || preg_match(self::SIGNATURE_HEADER_PATTERN, $key) === 1) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    private function supportsTransactionIpnHash(): bool
    {
        if ($this->transactionIpnHashColumnExists !== null) {
            return $this->transactionIpnHashColumnExists;
        }

        try {
            $schemaManager = $this->di['em']->getConnection()->createSchemaManager();
            $table = $schemaManager->introspectTableByUnquotedName('transaction');
            $supported = $table->hasColumn('ipn_hash') && $table->hasIndex('transaction_ipn_hash_idx');
        } catch (\Throwable $e) {
            if (isset($this->di['logger'])) {
                $this->di['logger']->warning('Could not determine whether transaction.ipn_hash exists; disabling IPN hash dedupe: {exception}', ['exception' => $e]);
            }

            return false;
        }

        $this->transactionIpnHashColumnExists = $supported;

        return $this->transactionIpnHashColumnExists;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, bool|float|int|string|null>
     */
    private function getSafeCreateEventInput(array $data): array
    {
        $input = [];
        foreach (self::CREATE_EVENT_INPUT_FIELDS as $field) {
            if (array_key_exists($field, $data) && ($data[$field] === null || is_scalar($data[$field]))) {
                $input[$field] = $data[$field];
            }
        }

        return $input;
    }

    public function delete(Transaction $model): bool
    {
        $id = (int) $model->getId();
        if ($model->getStatus() === Transaction::STATUS_PROCESSED) {
            throw new InformationException('Processed transactions cannot be deleted because they record money that already moved.');
        }
        $connection = $this->di['em']->getConnection();
        if ($connection->isTransactionActive()) {
            throw new InformationException('Transaction deletion cannot run inside a database transaction.');
        }
        $lock = 'paypal_receipt_' . $id;
        if (!NamedLock::acquire($connection, $lock, 10)) {
            throw new InformationException('Another worker is processing this receipt. Please retry.');
        }

        try {
            $connection->transactional(function () use ($connection, $model, $id): void {
                $table = $connection->quoteSingleIdentifier('transaction');
                $status = $connection->fetchOne('SELECT status FROM ' . $table . ' WHERE id = :id' . RowLock::suffix($connection), ['id' => $id]);
                if ($status === false) {
                    throw new InformationException('Transaction not found');
                }
                if ($status === Transaction::STATUS_PROCESSED) {
                    throw new InformationException('Processed transactions cannot be deleted because they record money that already moved.');
                }
                if ($status === Transaction::STATUS_PROCESSING) {
                    throw new InformationException('A transaction being processed cannot be deleted.');
                }
                if ($connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                    $connection->executeStatement('UPDATE ' . $table . ' SET status = status WHERE id = :id', ['id' => $id]);
                }
                if ($connection->fetchOne(
                    'SELECT id FROM client_balance WHERE (type = :credit AND rel_id = :id) OR type = :refund OR gateway_transaction_id = :transaction_id LIMIT 1',
                    ['credit' => ClientBalance::TYPE_PAYPAL_DEFERRED, 'id' => (string) $id, 'refund' => ClientBalance::TYPE_PAYPAL_DEFERRED_REFUND_PREFIX . $id, 'transaction_id' => $id],
                ) !== false) {
                    throw new InformationException('Transactions backing gateway receipt balance entries cannot be deleted.');
                }
                $this->di['em']->refresh($model);
                $balances = $this->di['em']->getRepository(ClientBalance::class)->findBy(['type' => 'transaction', 'relId' => (string) $id]);
                foreach ($balances as $balance) {
                    $this->di['em']->remove($balance);
                }
                $this->di['em']->remove($model);
                $this->di['em']->flush();
            });
        } finally {
            NamedLock::release($connection, $lock);
        }
        $this->di['logger']->info('Removed transaction #{id}', ['id' => $id]);

        return true;
    }

    /**
     * Refuse changes to a processed transaction's money/history fields.
     * Only operational annotations may still be edited.
     */
    private function assertNoProcessedHistoryChange(Transaction $model, array $data): void
    {
        // Forms round-trip API renderings: '42.5' for a stored DECIMAL '42.50', '' for
        // nulls. Compare amounts numerically at 2dp and treat '' as null so
        // re-submitting unchanged values is not flagged as a history change.
        $norm = static fn ($v): ?string => ($v === null || $v === '') ? null : (string) $v;
        $differs = static fn (string $key, $current): bool => array_key_exists($key, $data) && $norm($data[$key]) !== $norm($current);
        $changed = [];
        if (!empty($data['invoice_id']) && (int) $data['invoice_id'] !== (int) $model->getInvoice()?->getId()) {
            $changed[] = 'invoice_id';
        }
        if (array_key_exists('amount', $data) && $norm($data['amount']) !== null
            && number_format((float) $data['amount'], 2, '.', '') !== number_format((float) $model->getAmount(), 2, '.', '')) {
            $changed[] = 'amount';
        }
        if ($differs('currency', $model->getCurrency())) {
            $changed[] = 'currency';
        }
        if (!empty($data['gateway_id']) && (int) $data['gateway_id'] !== (int) $model->getGateway()?->getId()) {
            $changed[] = 'gateway_id';
        }
        if ($differs('type', $model->getType())) {
            $changed[] = 'type';
        }
        if ($differs('txn_id', $model->getTxnId())) {
            $changed[] = 'txn_id';
        }
        if ($differs('txn_status', $model->getTxnStatus())) {
            $changed[] = 'txn_status';
        }
        if ($differs('s_id', $model->getSId())) {
            $changed[] = 's_id';
        }
        if ($differs('s_period', $model->getSPeriod())) {
            $changed[] = 's_period';
        }
        if ($differs('status', $model->getStatus())) {
            $changed[] = 'status';
        }
        if ($changed !== []) {
            throw new InformationException('Processed transactions cannot change :fields because they record money that already moved.', [':fields' => implode(', ', $changed)]);
        }
    }

    /**
     * Refuse to link a transaction to an invoice that can no longer accept
     * payments. Paid invoices are allowed: a payment arriving for an invoice
     * that was just paid concurrently is credited to the client balance.
     */
    private function assertInvoiceAcceptsTransactions(Invoice $invoice): void
    {
        if ($invoice->getStatus() === Invoice::STATUS_CANCELED
            || $invoice->getStatus() === Invoice::STATUS_REFUNDED
            || $invoice->getReplacedByInvoiceId() !== null
        ) {
            throw new InformationException('Transactions cannot be linked to a canceled, refunded, or replaced invoice.');
        }
    }

    public function toApiArray(Transaction $model, $deep = false, $identity = null): array
    {
        $gateway = null;
        $gatewayCode = null;
        $gtw = $model->getGateway();
        if ($gtw instanceof PayGateway) {
            $gateway = $gtw->getName();
            $gatewayCode = $gtw->getGateway();
        }

        $result = [
            'id' => $model->getId(),
            'invoice_id' => $model->getInvoice()?->getId(),
            'txn_id' => $model->getTxnId(),
            'txn_status' => $model->getTxnStatus(),
            'gateway_id' => $model->getGateway()?->getId(),
            'gateway' => $gateway,
            'gateway_code' => $gatewayCode,
            'requires_manual_approval' => ServicePayGateway::isManualApprovalGateway($gatewayCode),
            'amount' => (float) ($model->getAmount() ?? 0),
            'currency' => $model->getCurrency(),
            'type' => $model->getType(),
            'status' => $model->getStatus(),
            'completion_pending' => $model->getGatewayCompletionState() !== Transaction::GATEWAY_COMPLETION_DONE,
            'ip' => $model->getIp(),
            'error' => $model->getError(),
            'error_code' => $model->getErrorCode(),
            'note' => $model->getNote(),
            'created_at' => DateTimeFormat::format($model->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($model->getUpdatedAt()),
        ];
        if ($deep) {
            $result['ipn'] = $this->getIpnPayload($model);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function getIpnPayload(Transaction $model): array
    {
        // New rows store the payload as an array; the entity rejects anything
        // else at its boundary, so there is no legacy string form to decode.
        return $model->getIpn() ?? [];
    }

    /**
     * Decode the stored IPN payload into the array shape adapters consume.
     * Alias for getIpnPayload() for gateway code written against the extensions branch.
     *
     * @return array<string, mixed>
     */
    public function getDecodedIpn(Transaction $model): array
    {
        return $this->getIpnPayload($model);
    }

    /**
     * Convert a transaction list result into the API shape without loading the
     * transaction's gateway again.
     *
     * The gateway name is provided by the list query itself (a LEFT JOIN to
     * `pay_gateway`), avoiding the per-row lookup that `toApiArray()` performs.
     */
    public function transactionResultToApiArray(Transaction $transaction, ?string $gateway, ?string $gatewayCode = null): array
    {
        return [
            'id' => $transaction->getId(),
            'invoice_id' => $transaction->getInvoice()?->getId(),
            'txn_id' => $transaction->getTxnId(),
            'txn_status' => $transaction->getTxnStatus(),
            'gateway_id' => $transaction->getGateway()?->getId(),
            'gateway' => $gateway,
            'gateway_code' => $gatewayCode,
            'requires_manual_approval' => ServicePayGateway::isManualApprovalGateway($gatewayCode),
            'amount' => (float) ($transaction->getAmount() ?? 0),
            'currency' => $transaction->getCurrency(),
            'type' => $transaction->getType(),
            'status' => $transaction->getStatus(),
            'completion_pending' => $transaction->getGatewayCompletionState() !== Transaction::GATEWAY_COMPLETION_DONE,
            'ip' => $transaction->getIp(),
            'error' => $transaction->getError(),
            'error_code' => $transaction->getErrorCode(),
            'note' => $transaction->getNote(),
            'created_at' => DateTimeFormat::format($transaction->getCreatedAt()),
            'updated_at' => DateTimeFormat::format($transaction->getUpdatedAt()),
        ];
    }

    public function counter(): array
    {
        // `transaction` is a reserved word (bare use is a syntax error on SQLite): quote it.
        $table = $this->di['em']->getConnection()->quoteSingleIdentifier('transaction');
        $sql = "SELECT status, count(id) as counter
            FROM {$table}
            GROUP BY status";
        $rows = $this->di['em']->getConnection()->fetchAllAssociative($sql);
        $data = [];
        foreach ($rows as $row) {
            $data[$row['status']] = $row['counter'];
        }

        return [
            'total' => array_sum($data),
            Transaction::STATUS_RECEIVED => $data[Transaction::STATUS_RECEIVED] ?? 0,
            Transaction::STATUS_APPROVED => $data[Transaction::STATUS_APPROVED] ?? 0,
            Transaction::STATUS_PROCESSING => $data[Transaction::STATUS_PROCESSING] ?? 0,
            Transaction::STATUS_PROCESSED => $data[Transaction::STATUS_PROCESSED] ?? 0,
            Transaction::STATUS_ERROR => $data[Transaction::STATUS_ERROR] ?? 0,
        ];
    }

    public function getStatusPairs(): array
    {
        return [
            Transaction::STATUS_RECEIVED => 'Received',
            Transaction::STATUS_APPROVED => 'Approved',
            Transaction::STATUS_PROCESSING => 'Processing',
            Transaction::STATUS_PROCESSED => 'Processed',
            Transaction::STATUS_ERROR => 'Error',
        ];
    }

    public function getStatuses(): array
    {
        return [
            Transaction::STATUS_RECEIVED => 'Received',
            Transaction::STATUS_APPROVED => 'Approved/Verified',
            Transaction::STATUS_PROCESSING => 'Processing',
            Transaction::STATUS_PROCESSED => 'Processed',
            Transaction::STATUS_ERROR => 'Error',
        ];
    }

    public function getGatewayStatuses(): array
    {
        return [
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::STATUS_SUCCEEDED => 'Succeeded',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::STATUS_COMPLETE => 'Complete',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::STATUS_PENDING => 'Pending validation',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::STATUS_FAILED => 'Failed',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::STATUS_UNKNOWN => 'Unknown',
        ];
    }

    public function getTypes(): array
    {
        return [
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::TXTYPE_PAYMENT => 'Payment',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::TXTYPE_REFUND => 'Refund',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::TXTYPE_SUBSCR_CREATE => 'Subscription create',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::TXTYPE_SUBSCR_CANCEL => 'Subscription cancel',
            \FOSSBilling\Core\Extension\Contract\Payment\Transaction::TXTYPE_UNKNOWN => 'Unknown',
        ];
    }

    public function getReceived()
    {
        // `transaction` is a reserved word (bare use is a syntax error on SQLite): quote it.
        $table = $this->di['em']->getConnection()->quoteSingleIdentifier('transaction');
        $ready = self::COMPLETION_READY;
        $sql = "SELECT *
                FROM {$table}
                WHERE status = ? OR (status = ? AND {$ready})
                ORDER BY id DESC";

        return $this->di['em']->getConnection()->fetchAllAssociative($sql, [
            Transaction::STATUS_RECEIVED,
            Transaction::STATUS_PROCESSED,
            $this->getProcessingRecoveryThreshold(),
        ]);
    }

    private function getProcessingRecoveryThreshold(): string
    {
        return date('Y-m-d H:i:s', time() - self::PROCESSING_RECOVERY_TIMEOUT);
    }

    /** Claim unprocessed work without assuming that an old worker has stopped. */
    public function claimForProcessing(int $id): bool
    {
        $connection = $this->di['em']->getConnection();
        $table = $connection->quoteSingleIdentifier('transaction');
        $token = bin2hex(random_bytes(16));
        $ready = self::COMPLETION_READY;
        $settlementPending = Transaction::GATEWAY_SETTLEMENT_PENDING;
        $settlementRunning = Transaction::GATEWAY_SETTLEMENT_RUNNING;
        $completionRunning = Transaction::GATEWAY_COMPLETION_RUNNING;
        $affectedRows = $connection->executeStatement(
            "UPDATE {$table}
             SET gateway_completion_state = CASE
                 WHEN status <> 'processed' THEN gateway_completion_state
                 WHEN gateway_completion_state IN ({$settlementPending}, {$settlementRunning}) THEN {$settlementRunning}
                 ELSE {$completionRunning}
             END,
                 status = CASE WHEN status = 'processed' THEN status ELSE ? END,
                 updated_at = ?, processing_token = ?
             WHERE id = ? AND (status IN (?, ?, ?) OR (status = 'processed' AND {$ready}))",
            [Transaction::STATUS_PROCESSING, date('Y-m-d H:i:s'), $token, $id, Transaction::STATUS_RECEIVED, Transaction::STATUS_ERROR, Transaction::STATUS_APPROVED, $this->getProcessingRecoveryThreshold()]
        );

        if ($affectedRows > 0) {
            $this->processingTokens[$id] = $token;
        }

        return $affectedRows > 0;
    }

    /** Release only after staff has stopped the old worker and checked the gateway outcome. */
    public function releaseStaleProcessing(int $id, ?int $staffId = null, ?string $expectedToken = null): bool
    {
        $db = $this->di['em']->getConnection();
        $table = $db->quoteSingleIdentifier('transaction');
        $owner = $expectedToken === null ? 'processing_token IS NULL' : 'processing_token = ?';
        $parameters = [Transaction::STATUS_ERROR, 'Processing was interrupted. Verify the gateway outcome before retrying.', date('Y-m-d H:i:s'), $id, Transaction::STATUS_PROCESSING, $this->getProcessingRecoveryThreshold()];
        if ($expectedToken !== null) {
            $parameters[] = $expectedToken;
        }
        $updated = $db->executeStatement(
            "UPDATE {$table} SET status = ?, error = ?, error_code = NULL, updated_at = ?, processing_token = NULL WHERE id = ? AND status = ? AND (updated_at IS NULL OR updated_at <= ?) AND {$owner}",
            $parameters
        );
        if ($updated === 0) {
            throw new InformationException('This transaction is not eligible for recovery yet or its status has changed.');
        }
        $this->di['logger']->warning('Staff member #{staff} released stale transaction #{id} after confirming that processing stopped and the gateway outcome was checked.', ['staff' => $staffId, 'id' => $id]);

        return true;
    }

    /** Explicit staff reconciliation for historic wallet credits without an idempotency key. */
    public function reconcileWalletCredit(int $id, ?int $creditId, bool $noCredit, ?string $expectedToken, int $staffId, string $note): bool
    {
        if (trim($note) === '' || ($creditId === null) === !$noCredit) {
            throw new InformationException('Choose an existing wallet credit or confirm that no credit exists, and enter a reconciliation note.');
        }
        $em = $this->di['em'];
        $em->wrapInTransaction(function () use ($em, $id, $creditId, $noCredit, $expectedToken, $staffId, $note): void {
            $db = $em->getConnection();
            $table = $db->quoteSingleIdentifier('transaction');
            if ($db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                $db->executeStatement("UPDATE {$table} SET status = status WHERE id = ?", [$id]);
            }
            $row = $db->fetchAssociative("SELECT status, processing_token FROM {$table} WHERE id = ?" . RowLock::suffix($db), [$id]);
            if (!$row || $row['status'] === Transaction::STATUS_PROCESSED || $row['processing_token'] !== $expectedToken) {
                throw new InformationException('The transaction or its processing claim changed. Reload it before reconciling the wallet.');
            }
            $model = $em->find(Transaction::class, $id);
            if (!$model instanceof Transaction) {
                throw new InformationException('Transaction not found.');
            }
            $em->refresh($model);
            if (!$noCredit) {
                $credit = $db->fetchAssociative('SELECT client_id, amount, type, payment_key, gateway_transaction_id, gateway_receipt_key FROM client_balance WHERE id = ?' . RowLock::suffix($db), [$creditId]);
                $type = match ($model->getGateway()?->getGateway()) {
                    'Stripe' => 'transaction', 'PayPalEmail', 'PayPalAutoPay' => 'PayPal', 'Custom' => 'gift',
                    default => throw new InformationException('This gateway does not support linking a wallet credit.'),
                };
                if (!$credit || $model->getInvoice() === null || (int) $credit['client_id'] !== $model->getInvoice()->getClientId()
                    || $model->getAmount() === null || (float) $credit['amount'] <= 0 || round((float) $credit['amount'], 2) !== round((float) $model->getAmount(), 2) || $credit['type'] !== $type) {
                    throw new InformationException('The wallet credit must match this invoice client, payment amount and gateway credit type.');
                }
                $reference = PaymentCredit::reference($model, []);
                if ($model->getGateway()->getGateway() !== 'Custom' && ($reference === '' || str_starts_with($reference, 'transaction:'))) {
                    throw new InformationException('Record the verified gateway payment reference in the transaction details before linking a wallet credit.');
                }
                $key = PaymentCredit::forTransaction($model, ['type' => $type]);
                if ($credit['payment_key'] !== null && $credit['payment_key'] !== $key) {
                    throw new InformationException('This wallet entry already belongs to another payment.');
                }
                if ($credit['gateway_transaction_id'] !== null && (int) $credit['gateway_transaction_id'] !== $id) {
                    throw new InformationException('This wallet entry already belongs to another payment.');
                }
                $receiptFields = ['payment_key' => $key];
                if ($model->getGateway()->getGateway() !== 'Custom') {
                    $receiptFields['gateway_receipt_key'] = hash('sha256', $model->getGateway()->getId() . ':' . $reference);
                    $receiptFields['gateway_transaction_id'] = $id;
                    if ($credit['gateway_receipt_key'] !== null && !hash_equals($credit['gateway_receipt_key'], $receiptFields['gateway_receipt_key'])) {
                        throw new InformationException('This wallet entry already belongs to another payment.');
                    }
                }
                $db->update('client_balance', $receiptFields, ['id' => $creditId]);
            }
            $model->setProcessingToken(null)->setCreditRecoveryState($noCredit ? 1 : Transaction::WALLET_CREDIT_LINKED);
            if (ServicePayGateway::getReconciledPaymentReceiptType($model) !== null) {
                $invoice = $model->getInvoice();
                $client = $em->find(Client::class, (int) $invoice?->getClientId());
                $currency = (string) $model->getCurrency();
                if (!$client instanceof Client || $currency === ''
                    || strcasecmp($currency, (string) $client->getCurrency()) !== 0
                    || strcasecmp($currency, (string) $invoice?->getCurrency()) !== 0) {
                    throw new InformationException('The wallet credit currency must match the transaction and invoice.');
                }
                // Reserve the already received funds as soon as staff links them.
                $model->setStatus(Transaction::STATUS_PROCESSED)->setGatewayCompletionState(Transaction::GATEWAY_SETTLEMENT_PENDING);
            } else {
                $model->setStatus(Transaction::STATUS_ERROR);
            }
            $model->setNote(trim($model->getNote() . "\nStaff #{$staffId} reconciled wallet credit " . ($noCredit ? 'absence' : '#' . $creditId) . ': ' . mb_substr($note, 0, 1000)));
            $model->setError('Wallet history reconciled. Process the existing gateway payment to finish settlement.');
            $model->setUpdatedAt(new \DateTimeImmutable());
            $em->flush();
        });
        $this->di['logger']->warning('Staff #{staff} reconciled wallet history for transaction #{id}', ['staff' => $staffId, 'id' => $id]);

        return true;
    }

    public function preProcessTransaction(Transaction $model): bool
    {
        // Serialize concurrent processing attempts on the atomic claim: a
        // double-clicked Process button or overlapping cron runs converge on
        // a single processor instead of invoking the gateway adapter twice.
        if (!$this->claimForProcessing((int) $model->getId())) {
            $this->di['logger']->info('Skipped processing transaction #{id}: already claimed by another worker', ['id' => $model->getId()]);

            return true;
        }

        // Processing failures throw, so reaching this point means the
        // transaction was handled successfully regardless of what the
        // gateway adapter itself returns (some return void).
        $this->processTransactionWithErrorHandling((int) $model->getId());

        if (!$this->di['em']->contains($model)) {
            return true;
        }
        $this->withProcessingFence((int) $model->getId(), fn () => $this->di['event_dispatcher']->dispatch(new AfterAdminTransactionProcessEvent((int) $model->getId())));
        $this->di['logger']->info('Processed transaction #{model_id}', ['model_id' => $model->getId()]);

        return true;
    }

    /** Record a processing failure without overwriting a concurrently settled transaction. */
    private function markTransactionError(int $id, \Throwable $e): void
    {
        // A failed transaction may have closed Doctrine's manager. Update
        // the live row directly, guarded by the processing ownership token.
        $db = $this->di['em']->getConnection();
        $table = $db->quoteSingleIdentifier('transaction');
        $retryable = $e instanceof Exception\RetryableCallbackException;
        $settlementPending = Transaction::GATEWAY_SETTLEMENT_PENDING;
        $settlementRunning = Transaction::GATEWAY_SETTLEMENT_RUNNING;
        $completionPending = Transaction::GATEWAY_COMPLETION_PENDING;
        $updated = $db->executeStatement(
            "UPDATE {$table}
             SET gateway_completion_state = CASE
                 WHEN status <> 'processed' THEN gateway_completion_state
                 WHEN gateway_completion_state IN ({$settlementPending}, {$settlementRunning}) THEN {$settlementPending}
                 ELSE {$completionPending}
             END,"
            . ($retryable
                ? " status = CASE WHEN status = 'processing' THEN 'received' ELSE status END,"
                : " status = CASE WHEN status = 'processed' THEN status ELSE 'error' END,")
            . ' error = ?, error_code = ?, updated_at = ?'
            . " WHERE id = ? AND (status <> 'processed' OR gateway_completion_state <> 0) AND processing_token = ?",
            [$e->getMessage(), (int) $e->getCode(), date('Y-m-d H:i:s'), $id, $this->processingTokens[$id] ?? null]
        );
        if ($this->di['em']->isOpen()) {
            $transaction = $this->getTransactionRepository()->find($id);
            if ($transaction instanceof Transaction) {
                $this->di['em']->refresh($transaction);
            }
        }
        if ($updated > 0) {
            $this->di['logger']->error('Failed to process transaction #{id}: {exception}', ['id' => $id, 'exception' => $e]);
        }
    }

    /**
     * New simplified transaction processing logic.
     *
     * @since 2.9.11
     *
     * @param int $id
     *
     * @throws \FOSSBilling\Core\Exception\BaseException
     */
    /**
     * Dispatch a transaction to its payment adapter. This is the single funnel all adapter
     * invocations pass through, and every caller (preProcessTransaction, createAndProcess,
     * processAndCatchErrors) holds the processing claim on entry — adapters must not
     * re-claim the row, or the claim fails and the payment is silently skipped.
     *
     * Offline gateways never reach an adapter here: without a verifiable
     * callback there is nothing to process, so they fail with a clear
     * approval error instead of a TypeError on a missing payload.
     */
    public function processTransaction($id)
    {
        $tx = $this->getTransactionRepository()->find((int) $id);
        if ($tx === null) {
            throw new \FOSSBilling\Core\Exception\BaseException('Transaction :id not found.', ['id' => $id], 404);
        }

        $gtw = $tx->getGateway();
        if (!$gtw instanceof PayGateway) {
            throw new \FOSSBilling\Core\Exception\BaseException('Cannot handle transaction received from unknown payment gateway: :id', [':id' => $tx->getGateway()?->getId()], 704);
        }

        if (ServicePayGateway::isManualApprovalGateway($gtw->getGateway())) {
            throw $this->manualApprovalException($gtw);
        }

        return $this->withProcessingFence((int) $id, function () use ($tx, $gtw, $id) {
            // The claim leaves financially committed receipts processed. Their
            // remaining work is local, so recovery must never recreate a provider
            // subscription or resolve a different latest renewal invoice.
            $this->di['em']->refresh($tx);
            if ($tx->getStatus() === Transaction::STATUS_PROCESSED) {
                if ($tx->getGatewayCompletionState() !== Transaction::GATEWAY_COMPLETION_DONE) {
                    $this->di['mod_service']('Invoice')->completeGatewayPayment($tx);
                }

                return true;
            }

            if ($tx->getStatus() === Transaction::STATUS_PROCESSING && ServicePayGateway::getReconciledPaymentReceiptType($tx) !== null) {
                // Older reconciliations linked the credit but left the row unprocessed.
                $this->di['mod_service']('Invoice')->completeGatewayPayment($tx);

                return true;
            }

            $payGatewayService = $this->di['mod_service']('Invoice', 'PayGateway');
            $adapter = $payGatewayService->getPaymentAdapter($gtw);

            if ($adapter instanceof HandlesWebhooks) {
                return $this->settleWebhook($tx, (int) $gtw->getId(), $adapter);
            }

            // PayPalEmail still settles its own webhooks via
            // processTransaction()/isIpnValid() rather than implementing
            // HandlesWebhooks. Delete this branch once it is migrated.
            if (!method_exists($adapter, 'processTransaction')) {
                throw new \FOSSBilling\Core\Exception\BaseException('Payment adapter :adapter does not support action :action', [':adapter' => $gtw->getName(), ':action' => 'processTransaction'], 705);
            }

            $ipn = $this->getIpnPayload($tx);

            return $adapter->processTransaction($this->di['api_system'], (int) $id, $ipn, (int) $gtw->getId());
        });
    }

    /**
     * Ask a HandlesWebhooks gateway to classify its own webhook payload,
     * then settle the events it returns. The gateway parses; core settles —
     * it applies payments, records refunds and starts/cancels subscriptions,
     * rather than being handed the admin API proxy the way processTransaction()
     * gateways are.
     */
    private function settleWebhook(Transaction $tx, int $gatewayId, HandlesWebhooks $adapter): ?string
    {
        $ipn = $this->getDecodedIpn($tx);

        $request = new WebhookRequest(
            query: is_array($ipn['get'] ?? null) ? $ipn['get'] : [],
            body: is_array($ipn['post'] ?? null) ? $ipn['post'] : [],
            rawBody: (string) ($ipn['http_raw_post_data'] ?? ''),
            headers: $this->headersFromServerArray(is_array($ipn['server'] ?? null) ? $ipn['server'] : []),
        );

        $result = $adapter->handleWebhook($request);

        if ($result->events === []) {
            // Informational or foreign events carry nothing to settle. Like the
            // old per-gateway handlers, drop the transaction so unhandled
            // deliveries do not accumulate in the processing list.
            $this->di['em']->remove($tx);
            $this->di['em']->flush();

            return $result->responseBody;
        }

        foreach ($result->events as $event) {
            $this->settlePaymentEvent($tx, $gatewayId, $event);
        }

        $tx->setStatus(Transaction::STATUS_PROCESSED);
        $tx->setUpdatedAt(new \DateTimeImmutable());
        $this->di['em']->flush();

        return $result->responseBody;
    }

    /**
     * Apply one PaymentEvent to core state.
     *
     * Dedupes on (gateway, reference) as §3.3 of the gateway API design
     * requires — `findOneByTxnIdAndGatewayId()` scopes the match to this
     * gateway, unlike the old (now-removed) `hasProcessedTransaction()`,
     * which matched `txn_id` globally across every gateway and could in
     * principle treat two different gateways' identically-valued references
     * as the same transaction.
     */
    private function settlePaymentEvent(Transaction $tx, int $gatewayId, PaymentEvent $event): void
    {
        $existing = $this->getTransactionRepository()->findOneByTxnIdAndGatewayId($event->reference, $gatewayId);
        if ($existing instanceof Transaction && $existing->getStatus() === Transaction::STATUS_PROCESSED && $existing->getId() !== $tx->getId()) {
            $this->di['logger']->info('Duplicate payment event ignored: gateway #{gateway_id} reference {reference} already processed as transaction #{existing_id}', [
                'gateway_id' => $gatewayId,
                'reference' => $event->reference,
                'existing_id' => $existing->getId(),
            ]);

            return;
        }

        $tx->setTxnId($event->reference);
        $tx->setAmount((string) $event->amount);
        $tx->setCurrency($event->currency);
        if ($event->invoiceId !== null && $event->kind === EventKind::Captured && $event->subscriptionReference !== null) {
            // Recurring subscription payments name the original invoice in
            // their metadata while the transaction is bound to its renewal
            // target. Select (or generate) that target and record through the
            // legacy receipt path, which owns renewal holds, exhausted-quote
            // retention and exactly-once completion for these payments.
            $this->settleSubscriptionCharge($tx, $gatewayId, $event);

            return;
        }
        if ($event->invoiceId !== null) {
            $bound = $tx->getInvoice();
            if (!$bound instanceof Invoice) {
                $invoice = $this->di['em']->getRepository(Invoice::class)->find($event->invoiceId);
                if ($invoice instanceof Invoice) {
                    $tx->setInvoice($invoice);
                }
            } elseif ((int) $bound->getId() !== $event->invoiceId) {
                // A one-time payment is bound once, at intake or checkout, from
                // verified metadata; a webhook pointing it at a different
                // invoice is rejected rather than re-pointed.
                throw new \FOSSBilling\Core\Exception\BaseException('Transaction :id is not associated with invoice :invoice.', [':id' => $tx->getId(), ':invoice' => $event->invoiceId], 702);
            }
        }
        $this->di['em']->flush();

        match ($event->kind) {
            EventKind::Captured => $this->settleCaptured($tx),
            EventKind::Refunded => $this->settleRefunded($tx, $event),
            EventKind::SubscriptionStarted => $this->settleSubscriptionStarted($tx, $gatewayId, $event),
            EventKind::SubscriptionCancelled => $this->settleSubscriptionCancelled($event),
        };
    }

    /**
     * Settle a recurring subscription charge: resolve the renewal invoice for
     * the subscription, then record through the legacy receipt path.
     *
     * This ports the selection half of the old per-gateway subscription
     * handlers into core. Initial payments (source invoice still unpaid) pay
     * the source directly; renewals pay a generated renewal invoice, or are
     * preserved as unallocated credit when no renewal can be issued. The
     * recording itself stays on `recordGatewayPayment()`, which owns
     * exactly-once completion for these payments.
     */
    private function settleSubscriptionCharge(Transaction $tx, int $gatewayId, PaymentEvent $event): void
    {
        $sourceId = $event->invoiceId;
        $stored = $tx->getInvoice();
        if ($this->subscriptionReceiptBelongsToTransaction($tx, $gatewayId, $event->reference)) {
            // A retry resuming its own committed receipt keeps the stored
            // binding without re-verifying it, exactly like the legacy
            // receipt path does.
        } elseif ($stored instanceof Invoice && $sourceId !== null && (int) $stored->getId() !== $sourceId) {
            // The renewal target was selected on an earlier attempt; keep it.
            if ((int) $tx->getOriginalInvoiceId() !== $sourceId) {
                throw new InformationException('Stripe subscription payment needs staff review because its stored invoice could not be verified.');
            }
        } else {
            [$tx, $initial] = $this->bindSubscriptionSource($tx, $gatewayId, $event);
            if ($initial === null) {
                // No renewal could be issued (hold, exhausted quote): the
                // money stays as unallocated credit, as the old handlers did.
                $this->settleUnallocatedSubscriptionPayment($tx, $event);
            } else {
                $this->recordSubscriptionPayment($tx, $event, $initial);
            }

            return;
        }

        $this->recordSubscriptionPayment($tx, $event, false);
    }

    /**
     * Bind the transaction to its subscription target, selecting or generating
     * a renewal invoice for recurring charges.
     *
     * @return array{0: Transaction, 1: bool|null} reloaded transaction plus true for an initial payment on the source invoice, false once bound to a renewal target, null when no renewal could be issued
     */
    private function bindSubscriptionSource(Transaction $tx, int $gatewayId, PaymentEvent $event): array
    {
        $source = $event->invoiceId !== null ? $this->di['em']->getRepository(Invoice::class)->find($event->invoiceId) : null;
        if ($source instanceof Invoice && $source->getStatus() === Invoice::STATUS_UNPAID) {
            $tx->setInvoice($source);
            $this->di['em']->flush();

            return [$tx, true];
        }

        $clientId = (int) ($source?->getClientId() ?? 0);
        if (!$source instanceof Invoice || $clientId <= 0) {
            throw new InformationException('Client not found');
        }
        $sourceId = (int) $source->getId();
        $target = $this->di['mod_service']('Invoice')->generateRenewalInvoiceForSubscriptionPayment($event->subscriptionReference ?? '', $clientId, $gatewayId, $sourceId, (int) $tx->getId());
        $tx = $this->refreshDetachedSubscriptionTransaction($tx, $event);
        if (!$this->di['em']->contains($source)) {
            $source = $this->di['em']->getRepository(Invoice::class)->find($sourceId);
        }
        if (!$target instanceof Invoice) {
            return [$tx, null];
        }
        if ((int) $target->getClientId() !== $clientId) {
            throw new InformationException('Unable to select the subscription renewal invoice.');
        }
        if (!$source instanceof Invoice) {
            throw new InformationException('Unable to reload the subscription invoice.');
        }
        $tx->setOriginalInvoiceId((int) $source->getId());
        $tx->setInvoice($target);
        $this->di['em']->flush();
        if (!$target->isIssued()) {
            $this->di['mod_service']('Invoice')->issueInvoice($target, ['use_credits' => false]);
        }

        return [$tx, false];
    }

    /**
     * Re-read entities renewal generation may have detached: it recovers a
     * closed manager by replacing the container's entity manager, which
     * detaches everything the caller holds.
     */
    private function refreshDetachedSubscriptionTransaction(Transaction $tx, PaymentEvent $event): Transaction
    {
        if (!$this->di['em']->contains($tx)) {
            $reloaded = $this->di['em']->getRepository(Transaction::class)->find((int) $tx->getId());
            if (!$reloaded instanceof Transaction) {
                throw new InformationException('Unable to reload the subscription payment.');
            }
            $reloaded->setTxnId($event->reference);
            $reloaded->setAmount((string) $event->amount);
            $reloaded->setCurrency($event->currency);

            return $reloaded;
        }

        return $tx;
    }

    private function settleUnallocatedSubscriptionPayment(Transaction $tx, PaymentEvent $event): void
    {
        $sourceId = (int) $event->invoiceId;
        $tx->setOriginalInvoiceId($sourceId);
        $this->di['em']->flush();
        $source = $this->di['em']->getRepository(Invoice::class)->find($sourceId);
        $client = $source instanceof Invoice ? $this->di['em']->getRepository(Client::class)->find((int) $source->getClientId()) : null;
        if (!$client instanceof Client) {
            throw new InformationException('Client not found');
        }
        $this->di['mod_service']('Invoice')->recordGatewayPayment($tx, $client, $event->reference, 'Stripe subscription recurring payment ' . $event->reference, 'transaction', (string) $tx->getId());
    }

    private function recordSubscriptionPayment(Transaction $tx, PaymentEvent $event, bool $initial): void
    {
        $invoice = $tx->getInvoice();
        if (!$invoice instanceof Invoice) {
            throw new \FOSSBilling\Core\Exception\BaseException('Transaction :id is not associated with an invoice.', [':id' => $tx->getId()], 702);
        }
        $client = $this->di['em']->getRepository(Client::class)->find((int) $invoice->getClientId());
        if (!$client instanceof Client) {
            throw new InformationException('Client not found');
        }
        $description = ($initial ? 'Stripe subscription initial payment ' : 'Stripe subscription recurring payment ') . $event->reference;
        $this->di['mod_service']('Invoice')->recordGatewayPayment($tx, $client, $event->reference, $description, 'transaction', (string) $tx->getId());
    }

    private function subscriptionReceiptBelongsToTransaction(Transaction $tx, int $gatewayId, string $reference): bool
    {
        if ($tx->getId() === null) {
            return false;
        }
        $receipt = $this->di['em']->getConnection()->fetchAssociative(
            'SELECT gateway_transaction_id FROM client_balance WHERE gateway_receipt_key = ?',
            [hash('sha256', $gatewayId . ':' . $reference)]
        );
        if ($receipt === false) {
            return false;
        }

        return (int) ($receipt['gateway_transaction_id'] ?? 0) === $tx->getId();
    }

    private function settleCaptured(Transaction $tx): void
    {
        $invoice = $tx->getInvoice();
        if (!$invoice instanceof Invoice) {
            throw new \FOSSBilling\Core\Exception\BaseException('Transaction :id is not associated with an invoice.', [':id' => $tx->getId()], 702);
        }
        $client = $this->di['em']->getRepository(Client::class)->find((int) $invoice->getClientId());
        if (!$client instanceof Client) {
            throw new InformationException('Client not found');
        }

        // Record through the shared atomic path, exactly like the legacy
        // adapter and the subscription flow do: receipt, invoice payment and
        // hosting-queue selection commit together, so a mid-settlement
        // failure rolls everything back instead of stranding a receipt
        // without its payment.
        $reference = $tx->getTxnId() ?? '';
        $this->di['mod_service']('Invoice')->recordGatewayPayment($tx, $client, $reference, 'Stripe transaction ' . $reference, 'transaction', (string) $tx->getId());
    }

    private function settleRefunded(Transaction $tx, PaymentEvent $event): void
    {
        $invoice = $tx->getInvoice();
        if (!$invoice instanceof Invoice) {
            return;
        }

        $this->di['mod_service']('Invoice')->refundInvoice($invoice, sprintf('Refund %s', $event->reference));
    }

    private function settleSubscriptionStarted(Transaction $tx, int $gatewayId, PaymentEvent $event): void
    {
        $invoice = $tx->getInvoice();
        if ($event->subscriptionReference === null || !$invoice instanceof Invoice) {
            return;
        }

        $existing = $this->di['em']->getRepository(Subscription::class)->findOneBy(['sid' => $event->subscriptionReference]);
        if ($existing instanceof Subscription) {
            return;
        }

        $subscriptionService = $this->di['mod_service']('Invoice', 'Subscription');
        $period = $subscriptionService->getSubscriptionPeriod($invoice);

        $s = new Subscription();
        $s->setClientId($invoice->getClientId());
        $s->setPayGateway($this->di['em']->getReference(PayGateway::class, $gatewayId));
        $s->setSid($event->subscriptionReference);
        $s->setPeriod($period);
        $s->setRelType('invoice');
        $s->setRelId($invoice->getId());
        $s->setAmount((string) $event->amount);
        $s->setCurrency($event->currency);
        $s->setStatus('active');
        $this->di['em']->persist($s);
        $this->di['em']->flush();
    }

    private function settleSubscriptionCancelled(PaymentEvent $event): void
    {
        if ($event->subscriptionReference === null) {
            return;
        }

        $model = $this->di['em']->getRepository(Subscription::class)->findOneBySid($event->subscriptionReference);
        if (!$model instanceof Subscription) {
            return;
        }

        $this->di['mod_service']('Invoice', 'Subscription')->unsubscribe($model);
    }

    /**
     * Turn the $_SERVER-shaped array stored on a transaction's IPN payload
     * into an HTTP header map, e.g. HTTP_STRIPE_SIGNATURE -> Stripe-Signature.
     * Signature verification used to have to reach into $_SERVER itself for
     * this; WebhookRequest::$headers is what it reaches into now.
     *
     * @param array<mixed, mixed> $server
     *
     * @return array<string, string>
     */
    private function headersFromServerArray(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, 'HTTP_')) {
                continue;
            }

            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
            $headers[$name] = (string) $value;
        }

        return $headers;
    }

    /**
     * Approve an offline payment after an administrator confirmed the money arrived.
     *
     * Mirrors preProcessTransaction's claim-and-dispatch shape, but routes to
     * the adapter's approval action instead of callback processing. Only
     * reachable through the permission-checked admin approve action.
     */
    public function approveTransaction(Transaction $model): bool
    {
        $gtw = $model->getGateway();
        if (!$gtw instanceof PayGateway || !ServicePayGateway::isManualApprovalGateway($gtw->getGateway())) {
            throw new \FOSSBilling\Core\Exception\BaseException('This payment gateway does not require manual approval.', [], 7003);
        }

        // Serialize concurrent approvals the same way processing claims do:
        // a double-clicked Approve button converges on a single approver.
        if (!$this->claimForProcessing((int) $model->getId())) {
            $this->di['logger']->info('Skipped approving transaction #{id}: already claimed by another worker', ['id' => $model->getId()]);

            return true;
        }

        $this->withProcessingFence((int) $model->getId(), function () use ($model, $gtw): void {
            $this->di['em']->refresh($model);

            try {
                if ($model->getStatus() === Transaction::STATUS_PROCESSED) {
                    $this->di['mod_service']('Invoice')->completeOfflinePayment($model);
                } else {
                    $model->setError(null);
                    $model->setErrorCode(null);
                    $this->di['em']->flush();
                    $payGatewayService = $this->di['mod_service']('Invoice', 'PayGateway');
                    $adapter = $payGatewayService->getPaymentAdapter($gtw);
                    $this->di['logger']->info('Confirmed offline payment for transaction #{id}: settling', ['id' => $model->getId()]);
                    if (method_exists($adapter, 'approveTransaction')) {
                        $adapter->approveTransaction($this->di['api_system'], (int) $model->getId(), (int) $gtw->getId());
                    } else {
                        // New manual-approval gateways (e.g. Custom) have no adapter settlement;
                        // core settles the approved payment itself.
                        $this->settleApprovedTransaction($model, $gtw);
                    }
                }
            } catch (\Throwable $e) {
                $this->markTransactionError((int) $model->getId(), $e);

                throw $e;
            }

            $this->di['event_dispatcher']->dispatch(new AfterAdminTransactionProcessEvent((int) $model->getId()));
            $this->di['logger']->info('Approved transaction #{model_id}', ['model_id' => $model->getId()]);
        });

        return true;
    }

    /**
     * Credit the client and settle the invoice for a payment an administrator confirmed.
     *
     * Core does this rather than the gateway: an offline gateway has nothing to
     * verify and no need to reach into the application, and the money is only
     * known to have arrived because an administrator said so.
     */
    protected function settleApprovedTransaction(Transaction $tx, PayGateway $gateway): void
    {
        $invoice = $tx->getInvoice()
            ?? throw new InformationException('Invoice not found');

        $clientService = $this->di['mod_service']('Client');
        $client = $clientService->get(['id' => $invoice->getClientId()]);

        $invoiceService = $this->di['mod_service']('Invoice');
        $invoiceTotal = $invoiceService->getTotalWithTax($invoice);

        $gatewayName = $gateway->getName() ?: $gateway->getGateway();
        $description = $gatewayName . ' transaction No: ' . $tx->getTxnId();
        $clientService->addFunds($client, $invoiceTotal, $description, []);
        $invoiceService->markAsPaid($invoice, true, true);

        $tx->setStatus(Transaction::STATUS_PROCESSED);
        $tx->setAmount((string) $invoiceTotal);
        $tx->setNote($description);
        $tx->setCurrency($invoice->getCurrency());
        $tx->setUpdatedAt(new \DateTimeImmutable());
        $this->di['em']->persist($tx);
        $this->di['em']->flush();
    }

    private function withProcessingFence(int $id, callable $work): mixed
    {
        $token = $this->processingTokens[$id] ?? null;
        if ($token === null) {
            throw new OwnershipLost('This worker has no processing claim for the transaction.');
        }

        try {
            return ProcessingFence::transaction($this->di['em']->getConnection(), $id, $token, $work);
        } catch (\Throwable $exception) {
            // A retryable callback can resume in this request after discarding
            // its uncommitted objects. An enclosing payment worker owns its
            // own recovery; displaced workers must keep their manager closed.
            $manager = $this->di['em'];
            if ($exception instanceof Exception\RetryableCallbackException && $manager->isOpen()
                && ProcessingFence::claims() === [] && !$manager->getConnection()->isTransactionActive()) {
                $manager->clear();
            } else {
                $manager->close();
            }

            throw $exception;
        }
    }

    /** Builds the short approval error shown to admins. */
    public function manualApprovalException(PayGateway $gateway): PaymentException
    {
        if ($gateway->getGateway() === 'Custom') {
            return new PaymentException('Custom payments must be approved by an administrator.', [], 7002);
        }

        return new PaymentException('This payment must be approved by an administrator.', [], 7002);
    }

    /**
     * Recursively sort array keys to produce a deterministic representation.
     */
    private function recursiveKsort($arr)
    {
        if (!is_array($arr)) {
            return $arr;
        }

        foreach ($arr as $k => $v) {
            if (is_array($v)) {
                $arr[$k] = $this->recursiveKsort($v);
            }
        }

        ksort($arr);

        return $arr;
    }

    /**
     * Normalize IPN payload into canonical JSON string.
     */
    private function normalizeIpn($ipn)
    {
        if (!is_array($ipn)) {
            return '';
        }

        $sorted = $this->recursiveKsort($ipn);

        return json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Compute SHA-256 hash of normalized IPN payload.
     */
    private function ipnHash($ipn): ?string
    {
        $norm = $this->normalizeIpn($ipn);
        if (empty($norm)) {
            return null;
        }

        return hash('sha256', (string) $norm);
    }
}
