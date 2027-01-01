<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use Box\Mod\Client\Entity\Client;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceCredit;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\Transaction;
use Box\Mod\Invoice\ServiceInvoiceItem;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;

require_once dirname(__DIR__) . '/Fixtures/GatewayReceiptContext.php';

beforeEach(function (): void {
    $this->originalClock = Clock::get();
    $this->originalTimezone = date_default_timezone_get();
    date_default_timezone_set('UTC');
    Clock::set(new MockClock('2026-12-15 14:30:00 UTC'));

    [$this->service, $this->em, $this->client] = receiptTestContext();
    $this->client->setFirstName('Ada')->setLastName('Byron')->setCompany('Engines Ltd');
    $this->em->flush();

    $di = $this->service->getDi();
    $di['mod_service'] = $di->protect(static fn (string $module, string $sub = ''): object => match ([strtolower($module), $sub]) {
        ['invoice', 'InvoiceItem'] => new ServiceInvoiceItem(),
        ['invoice', 'Subscription'] => Mockery::mock(Box\Mod\Invoice\ServiceSubscription::class, ['getSubscriptionPeriod' => null]),
        ['client', ''] => Mockery::mock(Box\Mod\Client\Service::class, ['toApiArray' => []]),
        ['system', ''] => Mockery::mock(Box\Mod\System\Service::class, ['getCompany' => [], 'getParamValue' => null]),
    });
});

afterEach(function (): void {
    Clock::set($this->originalClock);
    date_default_timezone_set($this->originalTimezone);
});

/**
 * An issued unpaid USD invoice with one line of 100, due yesterday, unless told otherwise.
 *
 * @param list<array{0: float|string, 1?: int, 2?: bool, 3?: string|null}> $lines price, quantity, taxed, type
 */
function agedInvoice(EntityManager $em, ?Client $client, ?string $due = '2026-12-14 09:00:00', array $lines = [[100]], ?string $currency = 'USD', float $taxRate = 0): Invoice
{
    $invoice = (new Invoice())->setClientId($client?->getId())->setCurrency($currency)->setStatus(Invoice::STATUS_UNPAID)->setIssued(true)
        ->setTaxrate((string) $taxRate)->setDueAt($due === null ? null : new DateTimeImmutable($due))->setHash(bin2hex(random_bytes(8)));
    $em->persist($invoice);
    foreach ($lines as $line) {
        $em->persist((new InvoiceItem())->setInvoice($invoice)->setPrice($line[0])->setQuantity($line[1] ?? 1)->setTaxed($line[2] ?? false)
            ->setType(array_key_exists(3, $line) ? $line[3] : InvoiceItem::TYPE_CUSTOM)->setStatus(InvoiceItem::STATUS_PENDING_PAYMENT)->setCharged(false));
    }
    $em->flush();

    return $invoice;
}

function agedPayment(EntityManager $em, Invoice $invoice, string $amount, string $status = Transaction::STATUS_PROCESSED, string $currency = 'USD'): void
{
    $em->persist((new Transaction())->setInvoice($invoice)->setAmount($amount)->setCurrency($currency)->setStatus($status));
    $em->flush();
}

function agedCredit(EntityManager $em, Invoice $invoice, string $amount): void
{
    $em->persist((new InvoiceCredit())->setInvoice($invoice)->setAmount($amount));
    $em->flush();
}

/** @return array<string, float> buckets that are not zero */
function agedBuckets(array $group): array
{
    return array_filter($group['buckets'], static fn (float $amount): bool => $amount !== 0.0);
}

test('each invoice lands in the bucket for its days past due', function (?string $due, string $bucket): void {
    agedInvoice($this->em, $this->client, $due);

    $report = $this->service->getAgedReceivables();

    expect($report['as_of'])->toBe('2026-12-15')
        ->and($report['currencies'])->toHaveCount(1)
        ->and(agedBuckets($report['currencies'][0]))->toBe([$bucket => 100.0]);
})->with([
    'due tomorrow' => ['2026-12-16 00:00:00', 'not_due'],
    'due later today' => ['2026-12-15 23:59:59', 'not_due'],
    'due earlier today' => ['2026-12-15 00:00:00', 'not_due'],
    '1 day' => ['2026-12-14 23:59:59', 'days_1_30'],
    '30 days' => ['2026-11-15 00:00:00', 'days_1_30'],
    '31 days' => ['2026-11-14 23:59:59', 'days_31_60'],
    '60 days' => ['2026-10-16 00:00:00', 'days_31_60'],
    '61 days' => ['2026-10-15 23:59:59', 'days_61_90'],
    '90 days' => ['2026-09-16 00:00:00', 'days_61_90'],
    '91 days' => ['2026-09-15 23:59:59', 'days_over_90'],
    'no due date' => [null, 'no_due_date'],
]);

test('today follows the configured time zone and clock changes do not move a bucket', function (): void {
    date_default_timezone_set('America/New_York');
    // 22:30 on 30 November in New York, already 1 December in UTC. Clocks went back on 1 November.
    Clock::set(new MockClock('2026-12-01 03:30:00 UTC'));
    agedInvoice($this->em, $this->client, '2026-11-30 08:00:00', [[1]]);
    agedInvoice($this->em, $this->client, '2026-10-31 23:30:00', [[2]]);
    agedInvoice($this->em, $this->client, '2026-10-30 23:30:00', [[4]]);

    $report = $this->service->getAgedReceivables();

    expect($report['as_of'])->toBe('2026-11-30')
        ->and(agedBuckets($report['currencies'][0]))->toBe(['not_due' => 1.0, 'days_1_30' => 2.0, 'days_31_60' => 4.0]);
});

test('tax is added and part payments and applied credit are taken off', function (): void {
    $invoice = agedInvoice($this->em, $this->client, lines: [[50, 2, true], [10]], taxRate: 20);
    agedPayment($this->em, $invoice, '30.00');
    agedPayment($this->em, $invoice, '99.00', Transaction::STATUS_RECEIVED);
    agedCredit($this->em, $invoice, '15.50');

    // 100 taxed at 20% plus 10 untaxed is 130, less 30 paid and 15.50 credit. The received payment has not cleared.
    expect($this->service->getAgedReceivables()['currencies'][0]['total'])->toBe(84.5);
});

test('currencies are kept apart', function (): void {
    agedInvoice($this->em, $this->client, lines: [[100]], currency: 'USD');
    agedInvoice($this->em, $this->client, lines: [[40]], currency: 'EUR');
    agedInvoice($this->em, $this->client, lines: [[7]], currency: null);

    $totals = array_column($this->service->getAgedReceivables()['currencies'], 'total', 'currency');

    expect($totals)->toBe(['' => 7.0, 'EUR' => 40.0, 'USD' => 100.0]);
});

test('clients are listed separately, largest balance first', function (): void {
    $other = (new Client())->setFirstName('Grace')->setLastName('Hopper')->setCurrency('USD');
    $this->em->persist($other);
    $this->em->flush();
    agedInvoice($this->em, $this->client, lines: [[10]]);
    agedInvoice($this->em, $other, lines: [[20]]);
    agedInvoice($this->em, $other, null, [[5]]);
    agedInvoice($this->em, null, lines: [[1]]);

    $group = $this->service->getAgedReceivables()['currencies'][0];

    expect(array_map(static fn (array $client): array => [$client['client_id'], $client['name'], $client['company'], $client['invoices'], $client['total']], $group['clients']))->toBe([
        [$other->getId(), 'Grace Hopper', null, 2, 25.0],
        [$this->client->getId(), 'Ada Byron', 'Engines Ltd', 1, 10.0],
        [null, '', null, 1, 1.0],
    ])
        ->and(agedBuckets($group['clients'][0]))->toBe(['days_1_30' => 20.0, 'no_due_date' => 5.0])
        ->and($group['invoices'])->toBe(4)
        ->and($group['total'])->toBe(36.0);
});

test('invoices that are not owed are left out', function (Closure $change, array $lines = [[100]]): void {
    $invoice = agedInvoice($this->em, $this->client, lines: $lines);
    $change($invoice, $this->em);
    $this->em->flush();

    expect($this->service->getAgedReceivables())->toBe(['as_of' => '2026-12-15', 'currencies' => [], 'unresolved' => []]);
})->with([
    'draft' => [fn (Invoice $invoice) => $invoice->setIssued(false)],
    'paid' => [fn (Invoice $invoice) => $invoice->setStatus(Invoice::STATUS_PAID)],
    'canceled' => [fn (Invoice $invoice) => $invoice->setStatus(Invoice::STATUS_CANCELED)],
    'refunded' => [fn (Invoice $invoice) => $invoice->setStatus(Invoice::STATUS_REFUNDED)],
    'credit note' => [fn (Invoice $invoice) => $invoice->setCreditNoteForInvoiceId(999)],
    'replaced' => [fn (Invoice $invoice) => $invoice->setReplacedByInvoiceId(999)],
    'negative' => [fn (Invoice $invoice) => $invoice, [[-100]]],
    'covered by credit' => [fn (Invoice $invoice, EntityManager $em) => agedCredit($em, $invoice, '100.00')],
    'overpaid' => [fn (Invoice $invoice, EntityManager $em) => agedPayment($em, $invoice, '150.00')],
    'add funds request' => [fn (Invoice $invoice) => $invoice, [[100, 1, false, InvoiceItem::TYPE_DEPOSIT]]],
    'subscription payment draft' => [function (Invoice $invoice): void {
        $invoice->setIssued(false);
        $invoice->setSubscriptionPaymentDraft();
    }],
]);

test('invoices that are owed despite an unusual origin are kept', function (Closure $change, array $lines = [[100]]): void {
    $change(agedInvoice($this->em, $this->client, lines: $lines));
    $this->em->flush();

    expect($this->service->getAgedReceivables()['currencies'][0]['total'])->toBe(100.0);
})->with([
    'debit note' => [fn (Invoice $invoice) => $invoice->setDebitNoteForInvoiceId(999)],
    'replacement' => [fn (Invoice $invoice) => $invoice->setReplacesInvoiceId(999)],
    'issued subscription renewal' => [fn (Invoice $invoice) => $invoice->setSubscriptionPaymentDraft()],
    'deposit and service lines' => [fn (Invoice $invoice) => $invoice, [[60, 1, false, InvoiceItem::TYPE_DEPOSIT], [40]]],
    'deposit and untyped lines' => [fn (Invoice $invoice) => $invoice, [[60, 1, false, InvoiceItem::TYPE_DEPOSIT], [40, 1, false, null]]],
]);

test('a payment in another currency is reported and does not hide the other invoices', function (): void {
    agedInvoice($this->em, $this->client, lines: [[10]]);
    $mismatched = agedInvoice($this->em, $this->client, lines: [[500]]);
    agedPayment($this->em, $mismatched, '20.00', currency: 'EUR');
    $partPaid = agedInvoice($this->em, $this->client, lines: [[30]]);
    agedPayment($this->em, $partPaid, '5.00');

    $report = $this->service->getAgedReceivables();

    expect($report['unresolved'])->toBe([$mismatched->getId()])
        ->and($report['currencies'][0]['invoices'])->toBe(2)
        ->and($report['currencies'][0]['total'])->toBe(35.0)
        ->and(fn () => $this->service->getBalanceDue($mismatched))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('every amount agrees with the balance due on the invoice', function (): void {
    $cases = [
        // Added up as floats these lines give one cent less tax than their exact sum does.
        ['2026-12-20 00:00:00', [['0.69', 1, true], ['0.41', 1, true]], 5],
        ['2026-11-20 00:00:00', [['19.99', 3, true], ['0.01', 1, false]], 8.25],
        ['2026-10-20 00:00:00', [['100.00', 1, true], ['-12.34', 1, true]], 20],
        ['2026-09-20 00:00:00', [['33.33', 3, true], ['0.04']], 10],
        ['2026-01-01 00:00:00', [['250.00']], 20],
        [null, [['5.55', 2, true]], 21],
    ];
    for ($i = 1; $i <= 30; ++$i) {
        $price = static fn (int $factor): string => number_format(($i * $factor % 20000 + 1) / 100, 2, '.', '');
        $cases[] = ['2026-12-01 00:00:00', [[$price(7919), 1, true], [$price(6133), 1, true], [$price(3571), 1, true]], 12.5];
    }

    $sum = 0.0;
    $invoices = [];
    foreach ($cases as $index => [$due, $lines, $taxRate]) {
        $client = (new Client())->setCurrency('USD');
        $this->em->persist($client);
        $this->em->flush();
        $invoice = agedInvoice($this->em, $client, $due, $lines, taxRate: $taxRate);
        if ($index % 3 === 0) {
            agedPayment($this->em, $invoice, '0.35');
        }
        $invoices[$client->getId()] = $invoice;
    }

    $group = $this->service->getAgedReceivables()['currencies'][0];
    $reported = array_column($group['clients'], 'total', 'client_id');
    foreach ($invoices as $clientId => $invoice) {
        $balance = $this->service->toApiArray($invoice, false)['balance_due'];
        expect($reported[$clientId] ?? 0.0)->toBe($balance, "invoice {$invoice->getId()}");
        $sum = round($sum + $balance, 2);
    }

    expect($group['total'])->toBe($sum)
        ->and(round(array_sum($group['buckets']), 2))->toBe($sum)
        ->and($group['invoices'])->toBe(count($cases));
});

test('invoices are still counted once when there are more than one batch of them', function (): void {
    $connection = $this->em->getConnection();
    $connection->beginTransaction();
    for ($id = 1; $id <= 1001; ++$id) {
        $connection->insert('invoice', ['id' => $id, 'client_id' => $this->client->getId(), 'currency' => 'USD', 'status' => 'unpaid', 'issued' => 1, 'due_at' => '2026-12-01 00:00:00', 'subscription_payment_draft' => 0, 'issue_notification_state' => 0]);
        $connection->insert('invoice_item', ['invoice_id' => $id, 'price' => '1.01', 'quantity' => 1, 'attempts' => 0]);
    }
    $connection->commit();

    $group = $this->service->getAgedReceivables()['currencies'][0];

    expect($group['invoices'])->toBe(1001)->and($group['total'])->toBe(1011.01);
});

test('the screen shows each amount under its own heading', function (): void {
    foreach (['2026-12-16', '2026-12-01', '2026-11-01', '2026-10-01', '2026-01-01', null] as $index => $due) {
        agedInvoice($this->em, $this->client, $due, [[11 * ($index + 1)]], null);
    }
    $unresolved = agedInvoice($this->em, $this->client);
    agedPayment($this->em, $unresolved, '1.00', currency: 'EUR');

    $html = (new StrictTemplateRenderer())->renderTemplate(
        PATH_MODS . '/Invoice/templates/admin/mod_invoice_aged_receivables.html.twig',
        ['admin' => new PermissiveStub(['invoice_get_aged_receivables' => $this->service->getAgedReceivables()])],
        emailMode: false,
    );
    $cells = static fn (string $section, string $cell): array => preg_match("/<{$section}>.*?<\/{$section}>/s", $html, $part) && preg_match_all("/<{$cell}[^>]*>(.*?)<\/{$cell}>/s", $part[0], $match)
        ? array_map(static fn (string $text): string => trim(strip_tags($text)), $match[1]) : [];

    expect($cells('thead', 'th'))->toBe(['No Currency', 'Invoices', 'Not Yet Due', '1-30 Days', '31-60 Days', '61-90 Days', 'Over 90 Days', 'No Due Date', 'Total'])
        ->and($cells('tfoot', 'td'))->toBe(['Total', '6', '11.00', '22.00', '33.00', '44.00', '55.00', '66.00', '231.00'])
        ->and(array_slice($cells('tbody', 'td'), 1))->toBe(array_slice($cells('tfoot', 'td'), 1))
        ->and($html)->toContain("#{$unresolved->getId()}</a>");
});

test('the report date does not shift for staff in another time zone', function (): void {
    $source = (new Symfony\Component\Filesystem\Filesystem())->readFile(PATH_MODS . '/Invoice/templates/admin/mod_invoice_aged_receivables.html.twig');
    expect(preg_match('/report\.as_of\|format_date[^ ]*/', $source, $match))->toBe(1);
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader(['date' => "{{ {$match[0]} }}"]));
    $twig->addExtension(new Twig\Extra\Intl\IntlExtension());
    $twig->getExtension(Twig\Extension\CoreExtension::class)->setTimezone('America/Los_Angeles');

    expect($twig->render('date', ['report' => ['as_of' => '2026-12-15']]))->toContain('15');
});
