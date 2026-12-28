<?php

declare(strict_types=1);

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

dataset('registrars', [
    'ResellerClub' => [Registrar_Adapter_Resellerclub::class, ['userid' => '12345', 'api-key' => 'topsecret']],
    'Namecheap' => [Registrar_Adapter_Namecheap::class, ['username' => 'user', 'api-key' => 'topsecret', 'ip' => '127.0.0.1']],
]);

test('failed registrar requests never log or surface the API key', function (string $class, array $config, array $responseInfo): void {
    $adapter = Mockery::mock($class . '[getHttpClient]', [$config]);
    $adapter->shouldReceive('getHttpClient')->andReturn(new MockHttpClient(
        fn (string $method, string $url): MockResponse => new MockResponse('', isset($responseInfo['error'])
            ? ['error' => $responseInfo['error'] . ' for "' . $url . '".']
            : $responseInfo)
    ));

    $logger = new class extends Psr\Log\AbstractLogger {
        public array $lines = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->lines[] = (string) $message;
        }
    };
    $adapter->setLog($logger);

    $domain = (new Registrar_Domain())->setSld('example')->setTld('.com');

    try {
        $adapter->isDomainAvailable($domain);
        $this->fail('Expected a Registrar_Exception');
    } catch (Registrar_Exception $e) {
        expect($e->getMessage())->not->toContain('topsecret');
    }

    expect($logger->lines)->not->toBeEmpty()
        ->and(implode("\n", $logger->lines))->not->toContain('topsecret');
})->with('registrars')->with([
    'network error' => [['error' => 'Could not connect to server']],
]);
