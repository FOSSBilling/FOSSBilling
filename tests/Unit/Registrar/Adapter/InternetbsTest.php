<?php

declare(strict_types=1);

// cspell:words dotfrcontactentityname expirationdate phonenumber postalcode

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

function createInternetbsAdapter(HttpClientInterface $httpClient): FOSSBilling\Extension\Registrar\Internetbs\Internetbs
{
    return new class($httpClient) extends FOSSBilling\Extension\Registrar\Internetbs\Internetbs {
        public function __construct(private readonly HttpClientInterface $httpClient)
        {
            parent::__construct(['apikey' => 'test-key', 'password' => 'test-password']);
        }

        public function getHttpClient(): HttpClientInterface
        {
            return $this->httpClient;
        }
    };
}

test('Internetbs wraps client failures in a registrar exception without logging credentials', function (array $responseInfo): void {
    $adapter = createInternetbsAdapter(new MockHttpClient(
        function (string $method, string $url) use ($responseInfo): MockResponse {
            if (isset($responseInfo['error'])) {
                return new MockResponse('', ['error' => $responseInfo['error'] . ' for "' . $url . '?apikey=test-key".']);
            }

            return new MockResponse('', $responseInfo);
        }
    ));

    $logger = new class extends Psr\Log\AbstractLogger {
        /** @var list<string> */
        public array $lines = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->lines[] = (string) $message;
        }
    };
    $adapter->setLog($logger);

    $domain = (new FOSSBilling\Core\Extension\Contract\Registrar\Domain())->setSld('example')->setTld('.com');

    try {
        $adapter->isDomainAvailable($domain);
        $this->fail('Expected a registrar exception');
    } catch (FOSSBilling\Core\Extension\Contract\Registrar\Exception $e) {
        expect($e->getMessage())->toBe('Failed to /Domain/Check with the Internetbs registrar, check the error logs for further details');
    }

    $logged = implode("\n", $logger->lines);
    expect($logger->lines)->not->toBeEmpty()
        ->and($logged)
            ->not->toContain('test-key')
            ->not->toContain('test-password');

    if (isset($responseInfo['error'])) {
        expect($logged)->toContain('apikey=***REDACTED***');
    }
})->with([
    'network error' => [['error' => 'Could not connect to server']],
    'HTTP error' => [['http_code' => 500]],
]);

test('Internetbs reads French registrant names with and without leading TLD dots', function (string $tld, ?string $entityName, string $expectedName): void {
    $fields = ['status=SUCCESS', 'expirationdate=2030-10-06', 'contacts_registrant_firstname=Test', 'contacts_registrant_lastname=Registrant'];
    if ($entityName !== null) {
        $fields[] = 'contacts_registrant_dotfrcontactentityname=' . $entityName;
    }
    $adapter = createInternetbsAdapter(new MockHttpClient(new MockResponse(implode("\n", $fields))));
    $domain = (new FOSSBilling\Core\Extension\Contract\Registrar\Domain())->setSld('example')->setTld($tld);

    expect($adapter->getDomainDetails($domain)->getContactRegistrar()->getName())->toBe($expectedName);
})->with([
    'dotted French TLD' => ['.fr', 'French Entity', 'French Entity'],
    'French TLD without leading dot' => ['fr', 'French Entity', 'French Entity'],
    'missing French entity name' => ['.fr', null, 'Test Registrant'],
    'other TLD uses ordinary name' => ['.com', 'French Entity', 'Test Registrant'],
]);

test('Internetbs normalizes stored phone numbers for every contact role', function (string $operation): void {
    $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
        parse_str($options['body'], $params);
        foreach (['Registrant', 'Admin', 'Technical', 'Billing'] as $role) {
            expect($params[$role . '_PhoneNumber'])->toBe('+225.0100000000');
        }

        return new MockResponse("status=SUCCESS\nproduct_0_status=SUCCESS");
    });
    $adapter = createInternetbsAdapter($httpClient);
    $contact = (new FOSSBilling\Core\Extension\Contract\Registrar\Domain\Contact())
        ->setTelCc('225')
        ->setTel("\u{202A}010 000-0000\u{202C}");
    $domain = (new FOSSBilling\Core\Extension\Contract\Registrar\Domain())
        ->setSld('example')
        ->setTld('.com')
        ->setRegistrationPeriod(1)
        ->setContactRegistrar($contact);

    expect($adapter->{$operation}($domain))->toBeTrue()
        ->and($httpClient->getRequestsCount())->toBe(1);
})->with(['registerDomain', 'transferDomain', 'modifyContact']);

test('Internetbs reads expiration dates when registrant fields are missing', function (array $contactFields): void {
    $response = implode("\n", ['status=SUCCESS', 'expirationdate=2030-10-06', 'nameserver_0=ns1.example.com']);
    foreach ($contactFields as $field => $value) {
        $response .= "\ncontacts_registrant_{$field}={$value}";
    }
    $adapter = createInternetbsAdapter(new MockHttpClient(new MockResponse($response)));
    $domain = (new FOSSBilling\Core\Extension\Contract\Registrar\Domain())->setSld('example')->setTld('.com');

    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    try {
        $result = $adapter->getDomainDetails($domain);
    } finally {
        restore_error_handler();
    }
    $contact = $result->getContactRegistrar();

    expect($result)->toBe($domain)
        ->and($result->getExpirationTime())->toBe(strtotime('2030-10-06'))
        ->and($result->getNs1())->toBe('ns1.example.com')
        ->and($contact->getAddress2())->toBe('')
        ->and($contact->getAddress3())->toBe('')
        ->and($contact->getCountry())->toBe('')
        ->and($contact->getEmail())->toBe($contactFields['email'] ?? '')
        ->and($contact->getTel())->toBe(($contactFields['phonenumber'] ?? '') === '+225.0100000000' ? '0100000000' : '');
})->with([
    'missing optional address fields' => [['firstname' => 'Test', 'email' => 'test@example.com', 'phonenumber' => '+225.0100000000', 'street' => 'Example Street', 'city' => 'Example City', 'postalcode' => '12345']],
    'missing all contact fields' => [[]],
    'phone without separator' => [['phonenumber' => '+225']],
]);
