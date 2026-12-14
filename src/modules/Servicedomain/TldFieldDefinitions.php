<?php

declare(strict_types=1);
/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright 2022-2026 FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Servicedomain;

use FOSSBilling\Core\Exception\InformationException;

final class TldFieldDefinitions
{
    private const string PATTERN_PREFIX = '~(*NO_JIT)(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)';

    public static function normalize(mixed $definitions): array
    {
        if (!is_array($definitions) || !array_is_list($definitions)) {
            throw new InformationException('Additional registrant fields must be a list.');
        }

        $fields = [];
        foreach ($definitions as $definition) {
            if (!is_array($definition)) {
                throw new InformationException('Each additional registrant field must have a key, label and type.');
            }

            $key = $definition['key'] ?? null;
            $label = $definition['label'] ?? null;
            $type = $definition['type'] ?? null;
            if (!is_string($key) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $key) || isset($fields[$key])) {
                throw new InformationException('Additional registrant fields must have unique keys starting with a letter and containing only letters, numbers, underscores or hyphens.');
            }
            if (!is_string($label) || trim($label) === '' || !in_array($type, ['text', 'select', 'checkbox', 'display'], true)) {
                throw new InformationException('Registrant field :field must have a label and a supported type.', [':field' => $key]);
            }

            $required = $definition['required'] ?? false;
            $description = $definition['description'] ?? '';
            if (!is_bool($required) || !is_string($description)) {
                throw new InformationException('Registrant field :field requires a boolean required flag and a text description when supplied.', [':field' => $key]);
            }

            $field = ['key' => $key, 'label' => trim($label), 'type' => $type, 'required' => $required];
            if (trim($description) !== '') {
                $field['description'] = trim($description);
            }
            if ($type === 'display' && $required) {
                throw new InformationException('A registrant notice cannot be required.');
            }
            foreach (['syntax', 'pattern'] as $property) {
                if (!array_key_exists($property, $definition)) {
                    continue;
                }
                if ($type !== 'text' || !is_string($definition[$property])) {
                    throw new InformationException('Only text fields can define a syntax hint or validation pattern, both as strings.');
                }
                if (trim($definition[$property]) !== '') {
                    $field[$property] = $definition[$property];
                }
            }
            if (isset($field['pattern'])) {
                self::validatePattern($field['pattern'], $key);
            }
            if ($type === 'select') {
                $field['options'] = self::normalizeOptions($definition['options'] ?? null, $key);
            } elseif (array_key_exists('options', $definition)) {
                throw new InformationException('Only select fields can define choices.');
            }

            $fields[$key] = $field;
        }

        foreach ($fields as $field) {
            foreach ($field['options'] ?? [] as $option) {
                foreach ($option['requires'] ?? [] as $key) {
                    if (!is_string($key) || !isset($fields[$key]) || $fields[$key]['type'] === 'display' || $key === $field['key']) {
                        throw new InformationException('A choice for registrant field :field must require an existing, different field.', [':field' => $field['key']]);
                    }
                }
            }
        }

        return array_values($fields);
    }

    public static function validateValues(array $definitions, mixed $submitted): array
    {
        if (!is_array($submitted)) {
            throw new InformationException('Additional registrant field values must be an array.');
        }

        $values = [];
        $required = [];
        foreach ($definitions as $field) {
            $key = $field['key'];
            if ($field['type'] === 'display') {
                continue;
            }
            if ($field['required']) {
                $required[] = $key;
            }

            $value = $submitted[$key] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            if ($field['type'] === 'checkbox' && in_array($value, [true, false, 1, 0, '1', '0'], true)) {
                $values[$key] = (bool) $value;

                continue;
            }

            if ($field['type'] === 'text' && is_string($value)) {
                $value = trim($value);
                if (isset($field['pattern']) && preg_match(self::pattern($field['pattern']), $value) !== 1) {
                    throw new InformationException('Invalid format for registrant field :field.', [':field' => $field['label']]);
                }
                $values[$key] = $value;

                continue;
            }

            foreach ($field['options'] ?? [] as $option) {
                if ($option['value'] === $value) {
                    $values[$key] = $value;
                    array_push($required, ...($option['requires'] ?? []));

                    continue 2;
                }
            }

            throw new InformationException('Invalid value for registrant field :field.', [':field' => $field['label']]);
        }

        foreach ($definitions as $field) {
            $key = $field['key'];
            if (in_array($key, $required, true) && (!isset($values[$key]) || $values[$key] === false)) {
                throw new InformationException('Registrant field :field is required.', [':field' => $field['label']]);
            }
        }

        return $values;
    }

    private static function pattern(string $pattern): string
    {
        return self::PATTERN_PREFIX . '\A(?:' . $pattern . ')\z~u';
    }

    private static function validatePattern(string $pattern, string $key): void
    {
        // Reject control verbs and extended groups. Compile the fragment separately
        // so unmatched parentheses cannot escape the full-value anchors.
        if (strlen($pattern) > 256 || str_contains($pattern, '~') || str_contains($pattern, '(*')
            || str_contains(str_replace('(?:', '', $pattern), '(?')
            || @preg_match(self::PATTERN_PREFIX . $pattern . '~u', '') === false
            || @preg_match(self::pattern($pattern), '') === false) {
            throw new InformationException('Invalid or unsupported validation pattern for registrant field :field.', [':field' => $key]);
        }
    }

    private static function normalizeOptions(mixed $options, string $field): array
    {
        if (!is_array($options) || !array_is_list($options) || $options === []) {
            throw new InformationException('Select field :field must have at least one choice.', [':field' => $field]);
        }

        $choices = [];
        foreach ($options as $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : null;
            $label = is_array($option) ? ($option['label'] ?? null) : null;
            if (!is_string($value) || trim($value) === '' || isset($choices[$value]) || !is_string($label) || trim($label) === '') {
                throw new InformationException('Choices for registrant field :field must have unique non-empty values and labels.', [':field' => $field]);
            }

            $requires = $option['requires'] ?? [];
            if (!is_array($requires) || !array_is_list($requires)) {
                throw new InformationException('Required fields for a choice must be a list of field keys.');
            }

            $choice = ['value' => $value, 'label' => trim($label)];
            if ($requires !== []) {
                $choice['requires'] = $requires;
            }
            $choices[$value] = $choice;
        }

        return array_values($choices);
    }
}
