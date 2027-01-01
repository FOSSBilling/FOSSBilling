<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 */

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

test('admin client form gates email fields behind the change_email permission', function (bool $canChangeEmail): void {
    $source = (new Filesystem())->readFile(Path::join(PATH_MODS, 'Client/templates/admin/mod_client_manage.html.twig'));

    $extractBlock = static function (string $label) use ($source): string {
        $labelPosition = strpos($source, $label);
        expect($labelPosition)->not->toBeFalse();

        $start = strrpos(substr($source, 0, $labelPosition), '<div class="col-xl-6">');
        expect($start)->not->toBeFalse();

        $end = strpos($source, '<div class="col-xl-6">', $start + 1);
        expect($end)->not->toBeFalse();

        return substr($source, $start, $end - $start);
    };

    $template = $extractBlock("{{ 'Email Address Approved'|trans }}")
        . $extractBlock("{{ 'Email'|trans }}</label>");

    $twig = new Environment(new ArrayLoader(['fields' => $template]), ['strict_variables' => true, 'autoescape' => 'html']);
    $twig->addFilter(new TwigFilter('trans', static fn (string $text): string => $text));

    $html = $twig->render('fields', [
        'can_change_email' => $canChangeEmail,
        'client' => [
            'email' => 'owner@example.com',
            'email_approved' => 1,
        ],
    ]);

    $document = new DOMDocument();
    @$document->loadHTML($html);
    $xpath = new DOMXPath($document);

    $emailInput = $xpath->query('//input[@type="email"]')->item(0);
    $approvalRadios = $xpath->query('//input[@type="radio"][@name="email_approved"]');

    expect($emailInput)->not->toBeNull();

    if ($canChangeEmail) {
        expect($emailInput->getAttribute('name'))->toBe('email')
            ->and($emailInput->hasAttribute('required'))->toBeTrue()
            ->and($emailInput->hasAttribute('disabled'))->toBeFalse()
            ->and($approvalRadios)->toHaveCount(2)
            ->and($approvalRadios->item(0)->getAttribute('name'))->toBe('email_approved')
            ->and($approvalRadios->item(0)->getAttribute('value'))->toBe('1')
            ->and($approvalRadios->item(0)->hasAttribute('checked'))->toBeTrue();
    } else {
        expect($emailInput->hasAttribute('disabled'))->toBeTrue()
            ->and($emailInput->hasAttribute('name'))->toBeFalse()
            ->and($emailInput->getAttribute('value'))->toBe('owner@example.com')
            ->and($approvalRadios)->toHaveCount(0)
            ->and($document->textContent)->toContain('Yes');
    }
})->with([
    'without permission' => [false],
    'with permission' => [true],
]);
