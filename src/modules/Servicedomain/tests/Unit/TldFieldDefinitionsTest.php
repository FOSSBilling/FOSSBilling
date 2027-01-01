<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Box\Mod\Servicedomain\TldFieldDefinitions;
use FOSSBilling\Core\Exception\InformationException;

test('notices preserve their position but never contribute order values', function (): void {
    $fields = TldFieldDefinitions::normalize([
        ['key' => 'number', 'label' => 'Number', 'type' => 'text', 'syntax' => 'Two digits', 'pattern' => '[0-9]{2}|NA'],
        ['key' => 'notice', 'label' => 'Eligibility', 'type' => 'display', 'description' => 'Local applicants only'],
        ['key' => 'agree', 'label' => 'Agree', 'type' => 'checkbox'],
    ]);

    expect(array_column($fields, 'key'))->toBe(['number', 'notice', 'agree'])
        ->and($fields[0]['syntax'])->toBe('Two digits')
        ->and(TldFieldDefinitions::validateValues($fields, ['notice' => 'forged']))->toBe([])
        ->and(TldFieldDefinitions::validateValues($fields, ['number' => ' 12 ', 'agree' => '1']))->toBe(['number' => '12', 'agree' => true])
        ->and(TldFieldDefinitions::validateValues($fields, ['number' => 'NA']))->toBe(['number' => 'NA']);

    foreach (['123', 'xNA'] as $value) {
        expect(fn () => TldFieldDefinitions::validateValues($fields, ['number' => $value]))->toThrow(InformationException::class);
    }
});

test('notices cannot be required by a choice', function (): void {
    expect(fn () => TldFieldDefinitions::normalize([
        ['key' => 'notice', 'label' => 'Eligibility', 'type' => 'display'],
        ['key' => 'kind', 'label' => 'Kind', 'type' => 'select', 'options' => [
            ['label' => 'Company', 'value' => 'company', 'requires' => ['notice']],
        ]],
    ]))->toThrow(InformationException::class);
});

test('rejects unsupported registrant definitions', function (array $attributes): void {
    expect(fn () => TldFieldDefinitions::normalize([$attributes + ['key' => 'id', 'label' => 'ID']]))
        ->toThrow(InformationException::class);
})->with([
    [['type' => 'display', 'required' => true]],
    [['type' => 'display', 'pattern' => 'a']],
    [['type' => 'checkbox', 'syntax' => 'Yes']],
    [['type' => 'text', 'syntax' => []]],
    [['type' => 'text', 'pattern' => '[']],
    [['type' => 'text', 'pattern' => 'a)|(?:b']],
    [['type' => 'text', 'pattern' => '(*ACCEPT)']],
    [['type' => 'text', 'pattern' => str_repeat('x', 257)]],
]);

test('pattern execution limits fail closed', function (): void {
    $fields = TldFieldDefinitions::normalize([
        ['key' => 'id', 'label' => 'ID', 'type' => 'text', 'pattern' => '(a+)+'],
    ]);

    expect(fn () => TldFieldDefinitions::validateValues($fields, ['id' => str_repeat('a', 64) . 'b']))
        ->toThrow(InformationException::class);
});
