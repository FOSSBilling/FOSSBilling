<?php

declare(strict_types=1);

dataset('boolean-ish values', [
    'true' => [true, true],
    'false' => [false, false],
    'int 1' => [1, true],
    'int 0' => [0, false],
    "string 'true'" => ['true', true],
    "string 'false'" => ['false', false],
    "string '1'" => ['1', true],
    "string '0'" => ['0', false],
    "string 'yes'" => ['yes', true],
    "string 'no'" => ['no', false],
    "string 'on'" => ['on', true],
    "string 'off'" => ['off', false],
    'null' => [null, null],
    'unrecognized string' => ['locked', null],
    'empty string' => ['', null],
    'whitespace-only string' => ['   ', null],
    "padded string ' true '" => [' true ', true],
    "padded string ' false '" => [' false ', false],
]);

test('setLocked normalizes adapter values to ?bool', function (mixed $input, ?bool $expected): void {
    $domain = new FOSSBilling\Core\Extension\Contract\Registrar\Domain();
    $domain->setLocked($input);

    expect($domain->getLocked())->toBe($expected);
})->with('boolean-ish values');

test('setPrivacyEnabled normalizes adapter values to ?bool', function (mixed $input, ?bool $expected): void {
    $domain = new FOSSBilling\Core\Extension\Contract\Registrar\Domain();
    $domain->setPrivacyEnabled($input);

    expect($domain->getPrivacyEnabled())->toBe($expected);
})->with('boolean-ish values');

test('getLocked returns null before setLocked is called', function (): void {
    expect((new FOSSBilling\Core\Extension\Contract\Registrar\Domain())->getLocked())->toBeNull();
});

test('getPrivacyEnabled returns null before setPrivacyEnabled is called', function (): void {
    expect((new FOSSBilling\Core\Extension\Contract\Registrar\Domain())->getPrivacyEnabled())->toBeNull();
});
