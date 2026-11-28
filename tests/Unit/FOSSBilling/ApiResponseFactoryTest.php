<?php

declare(strict_types=1);

use FOSSBilling\Http\ApiResponseFactory;
use FOSSBilling\Security\RateLimitException;
use FOSSBilling\Security\RateLimitResult;
use Symfony\Component\HttpFoundation\Response;

test('API response factory creates the standard success envelope', function (): void {
    $response = (new ApiResponseFactory())->create(['id' => 42]);

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($response->headers->hasCacheControlDirective('no-cache'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('must-revalidate'))->toBeTrue()
        ->and($response->headers->get('Expires'))->toBe('Mon, 26 Jul 1997 05:00:00 GMT')
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => ['id' => 42],
            'error' => null,
        ]);
});

test('API response factory maps authentication errors to unauthorized responses', function (): void {
    $response = (new ApiResponseFactory())->create(null, new FOSSBilling\Exception('Authentication Failed', null, 201));

    expect($response->getStatusCode())->toBe(Response::HTTP_UNAUTHORIZED)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => null,
            'error' => [
                'message' => 'Authentication Failed',
                'code' => 201,
            ],
        ]);
});

test('API response factory preserves legacy ok status for unmapped application errors', function (): void {
    $response = (new ApiResponseFactory())->create(null, new FOSSBilling\Exception('Unexpected API error', null, 9999));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK);
});

test('API response factory adds retry after header for rate limit errors', function (): void {
    $retryAfter = new DateTimeImmutable('+60 seconds');
    $exception = new RateLimitException(new RateLimitResult('api_guest', true, 10, 0, $retryAfter));

    $response = (new ApiResponseFactory())->create(null, $exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_TOO_MANY_REQUESTS)
        ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});

test('API response factory does not crash on non-integer exception codes', function (): void {
    // PDOException (and other libraries) can carry a string SQLSTATE code instead of an int.
    $exception = new class('Table does not exist') extends PDOException {
        public function __construct(string $message)
        {
            parent::__construct($message);
            $this->code = '42S02';
        }
    };

    $response = (new ApiResponseFactory())->create(null, $exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => null,
            'error' => [
                'message' => 'Table does not exist',
                'code' => '42S02',
            ],
        ]);
});

test('API response factory maps numeric string exception codes like their integer equivalents', function (): void {
    $exception = new class('Forbidden') extends Exception {
        public function __construct(string $message)
        {
            parent::__construct($message);
            $this->code = '403';
        }
    };

    $response = (new ApiResponseFactory())->create(null, $exception);

    expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
});

test('API response factory substitutes invalid UTF-8 instead of failing to encode the response', function (): void {
    // An invalid two-byte UTF-8 sequence, e.g. from a mis-encoded form field or a third-party API response.
    $response = (new ApiResponseFactory())->create(['name' => "Caf\xE9"]);

    expect($response->getStatusCode())->toBe(Response::HTTP_OK);

    $decoded = json_decode((string) $response->getContent(), true);
    expect($decoded['error'])->toBeNull()
        ->and($decoded['result']['name'])->toContain('Caf');
});

test('API response factory maps standard HTTP status codes and custom application codes', function (int $code, int $expectedStatus): void {
    $response = (new ApiResponseFactory())->create(null, new FOSSBilling\Exception('Error occurred', null, $code));

    expect($response->getStatusCode())->toBe($expectedStatus);
})->with([
    [400, Response::HTTP_BAD_REQUEST],
    [401, Response::HTTP_UNAUTHORIZED],
    [403, Response::HTTP_FORBIDDEN],
    [404, Response::HTTP_NOT_FOUND],
    [405, Response::HTTP_METHOD_NOT_ALLOWED],
    [422, Response::HTTP_UNPROCESSABLE_ENTITY],
    [429, Response::HTTP_TOO_MANY_REQUESTS],
    [500, Response::HTTP_INTERNAL_SERVER_ERROR],
    [503, Response::HTTP_SERVICE_UNAVAILABLE],
    // Application codes colliding with the HTTP range map to 400.
    [413, Response::HTTP_BAD_REQUEST],
    [436, Response::HTTP_BAD_REQUEST],
    [437, Response::HTTP_BAD_REQUEST],
    [498, Response::HTTP_BAD_REQUEST],
    [701, Response::HTTP_BAD_REQUEST],
    [740, Response::HTTP_NOT_FOUND],
    [879, Response::HTTP_BAD_REQUEST],
    // Negative domain availability answers must not change the HTTP status.
    [708, Response::HTTP_OK],
    [711, Response::HTTP_OK],
]);

test('API response factory reports exceptions without a code as 9999 with HTTP 200', function (): void {
    $response = (new ApiResponseFactory())->create(null, new FOSSBilling\Exception('Domain availability could not be determined. TLD is not configured.'));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => null,
            'error' => [
                'message' => 'Domain availability could not be determined. TLD is not configured.',
                'code' => 9999,
            ],
        ]);
});

test('API response factory preserves the application code for colliding codes', function (): void {
    $response = (new ApiResponseFactory())->create(null, new FOSSBilling\Exception('Domain product exists', null, 413));

    expect($response->getStatusCode())->toBe(Response::HTTP_BAD_REQUEST)
        ->and(json_decode((string) $response->getContent(), true))->toBe([
            'result' => null,
            'error' => [
                'message' => 'Domain product exists',
                'code' => 413,
            ],
        ]);
});

test('API errors preserve date-like text as part of the exception message', function (): void {
    $exception = new RuntimeException('Temporarily unavailable until 2026-07-19T10:00:00Z.', 400);
    $response = (new ApiResponseFactory())->error($exception);

    expect(json_decode((string) $response->getContent(), true)['error'])
        ->toBe(['message' => $exception->getMessage(), 'code' => 400]);
});
