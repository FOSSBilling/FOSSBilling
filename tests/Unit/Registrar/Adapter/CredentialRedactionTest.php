<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

dataset('registrar failures', [
    'ResellerClub network error' => [
        FOSSBilling\Extension\Registrar\Resellerclub\Resellerclub::class,
        ['userid' => '12345', 'api-key' => 'topsecret'],
        'Failed to domains/available with the ResellerClub registrar, check the error logs for further details',
        ['error' => 'Could not connect to server'],
    ],
    'ResellerClub HTTP 500 JSON decoding failure' => [
        FOSSBilling\Extension\Registrar\Resellerclub\Resellerclub::class,
        ['userid' => '12345', 'api-key' => 'topsecret'],
        'Failed to domains/available with the ResellerClub registrar, check the error logs for further details',
        ['http_code' => 500],
    ],
    'Namecheap network error' => [
        FOSSBilling\Extension\Registrar\Namecheap\Namecheap::class,
        ['username' => 'user', 'api-key' => 'topsecret', 'ip' => '127.0.0.1'],
        'Failed to namecheap.domains.check with the Namecheap registrar, check the error logs for further details',
        ['error' => 'Could not connect to server'],
    ],
    'Namecheap HTTP 500 exception' => [
        FOSSBilling\Extension\Registrar\Namecheap\Namecheap::class,
        ['username' => 'user', 'api-key' => 'topsecret', 'ip' => '127.0.0.1'],
        'Failed to namecheap.domains.check with the Namecheap registrar, check the error logs for further details',
        ['http_code' => 500],
    ],
]);

test('failed registrar requests never log or surface the API key', function (string $class, array $config, string $expectedMessage, array $responseInfo): void {
    $adapter = Mockery::mock($class . '[getHttpClient]', [$config]);
    $adapter->shouldReceive('getHttpClient')->andReturn(new MockHttpClient(
        function (string $method, string $url) use ($responseInfo): MockResponse {
            if (isset($responseInfo['error'])) {
                return new MockResponse('', ['error' => $responseInfo['error'] . ' for "' . $url . '".']);
            }

            return new MockResponse('', $responseInfo);
        }
    ));

    $logger = new class extends Psr\Log\AbstractLogger {
        /** @var list<string> */
        public array $lines = [];

        /** @var list<string> */
        public array $errorLines = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $line = (string) $message;
            $this->lines[] = $line;
            if ($level === Psr\Log\LogLevel::ERROR) {
                $this->errorLines[] = $line;
            }
        }
    };
    $adapter->setLog($logger);

    $domain = (new FOSSBilling\Core\Extension\Contract\Registrar\Domain())->setSld('example')->setTld('.com');

    try {
        $adapter->isDomainAvailable($domain);
        $this->fail('Expected a registrar exception');
    } catch (FOSSBilling\Core\Extension\Contract\Registrar\Exception $e) {
        expect($e->getMessage())->toBe($expectedMessage);
    }

    $logged = implode("\n", $logger->lines);
    expect($logged)->toContain('API REQUEST:')
        ->and($logger->errorLines)->not->toBeEmpty()
        ->and($logged)->not->toContain('topsecret')
        ->and($logged)->not->toContain('12345');
})->with('registrar failures');
