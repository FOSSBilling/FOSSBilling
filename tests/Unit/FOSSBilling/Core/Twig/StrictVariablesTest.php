<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Tests\Support\PermissiveStub;
use Tests\Support\StrictTemplateRenderer;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

test('cron settings renders when module config has not been saved', function (): void {
    $renderer = new StrictTemplateRenderer();
    $admin = new class {
        public function __isset(string $name): bool
        {
            return $name === 'cron_info';
        }

        public function __get(string $name): mixed
        {
            return match ($name) {
                'cron_info' => [
                    'cron_path' => '/var/www/fossbilling/cron.php',
                    'last_cron_exec' => null,
                    'worker' => [
                        'last_run' => null,
                        'queue' => ['ready' => 0, 'claimed' => 0, 'delayed' => 0],
                    ],
                ],
                default => null,
            };
        }

        public function extension_config_get(array $data): array
        {
            return ['ext' => $data['ext']];
        }
    };

    $html = $renderer->renderTemplate(PATH_MODS . '/Cron/templates/admin/mod_cron_settings.html.twig', [
        'admin' => $admin,
    ]);

    expect($html)->toContain('Guest Cron Endpoint')
        ->and($html)->toContain('No worker run recorded', 'Idle')
        ->and($html)->not->toContain('checked="checked"')
        ->and($html)->not->toContain('Guest Cron URL');
});

test('maintenance page renders when hide_company_public strips company contact fields', function (): void {
    $renderer = new StrictTemplateRenderer();

    // Regression test for #4211: Guest::company() removes vat_number/email/tel/account_number/
    // number/address_1/address_2/address_3/bank_name/bic from the company array for anonymous
    // visitors when hide_company_public is enabled. The public layout reads `guest.system_company`
    // into `company`, so the fixture needs to go through `guest`, not a top-level `company` override.
    // Under strict_variables this used to throw "Key ... does not exist" instead of rendering the
    // maintenance notice.
    $html = $renderer->renderTemplate(PATH_MODS . '/System/templates/client/mod_system_maintenance.html.twig', [
        'guest' => new PermissiveStub([
            'system_company' => [
                'www' => 'https://example.test',
                'name' => 'Test Co',
                'signature' => null,
                'logo_url' => null,
                'logo_url_dark' => null,
                'favicon_url' => null,
                'display_bank_info' => null,
                'bank_info_pagebottom' => null,
                'note' => null,
                'privacy_policy' => null,
                'tos' => null,
            ],
        ]),
        'settings' => new PermissiveStub(['login_page_show_logo' => false]),
    ]);

    expect($html)->toContain('System Undergoing Maintenance');
});

test('order new only lists periods the product is actually priced for', function (): void {
    $renderer = new StrictTemplateRenderer();

    // Products can be priced with any custom billing period, not just the ones in
    // Period::getPredefined(). Regression test for #4063: indexing pricing.recurrent
    // by every system period used to throw under strict_variables; the fix is for the
    // template to read the period's own precomputed 'title' instead of doing a second
    // lookup into a fixed system period list that a custom period wouldn't be in.
    $html = $renderer->renderTemplate(PATH_MODS . '/Order/templates/admin/mod_order_new.html.twig', [
        'admin' => new PermissiveStub(['system_template_exists' => false]),
        'client' => ['id' => 1, 'first_name' => 'Jane', 'last_name' => 'Doe'],
        'product' => [
            'id' => 1,
            'title' => 'Annual Hosting',
            'type' => 'hosting',
            'pricing' => [
                'type' => 'recurrent',
                'recurrent' => [
                    '1Y' => ['price' => 10, 'setup' => 0, 'enabled' => true, 'title' => 'Every Year'],
                ],
            ],
        ],
        'guest' => [
            'system_periods' => FOSSBilling\Core\Period::getPredefined(),
        ],
    ]);

    expect($html)
        ->toContain('value="1Y"')
        ->not->toContain('value="4Y"')
        ->not->toContain('value="5Y"');
});

/*
 * Verify that every FOSSBilling template compiles and renders successfully under
 * `strict_variables => true`. This catches undefined variable/attribute/key access,
 * missing macros, missing parent templates, missing blocks, and undefined filters
 * before they reach a production page load.
 *
 * Each rendering error is classified into one of:
 *
 * - `real-bug`: A genuine template bug that would also fail on a real page
 *   load (e.g. referencing a variable that the parent never passes, or a
 *   template that fails to parse). When the `.baseline` marker file exists,
 *   any real-bug finding fails the test.
 * - `test-infra`: A side effect of the render-everything harness itself
 *   (e.g. a permissive stub returned where a typed return is expected, or
 *   a child template referenced by a path the harness doesn't know about).
 *   These are written to the findings JSON for review but never fail the
 *   test.
 *
 * Findings are written to `tests/Strict/findings.json` so a developer can
 * `jq '.[] | select(.category == "real-bug")' tests/Strict/findings.json`
 * to see what still needs fixing. Once the real-bug count is 0, create
 * the `.baseline` marker file to lock the test in CI-gate mode.
 */
test('all templates render under strict_variables', function (): void {
    $renderer = new StrictTemplateRenderer();
    $findings = $renderer->renderAllTemplates();

    $realBugs = array_values(array_filter($findings, fn (array $f): bool => $f['category'] === 'real-bug'));

    $strictDir = dirname(__DIR__, 4) . '/Strict';
    $findingsFile = $strictDir . '/findings.json';
    $isBaseline = file_exists($strictDir . '/.baseline');

    if (!is_dir(dirname($findingsFile))) {
        mkdir(dirname($findingsFile), 0o755, true);
    }
    file_put_contents($findingsFile, json_encode($findings, JSON_PRETTY_PRINT));

    if ($isBaseline) {
        // A .baseline file exists, so we expect zero real-bug findings. Any
        // such finding fails the test. Test-infra findings are informational
        // only and never fail the test.
        expect($realBugs)->toBeEmpty("New strict-variables findings detected:\n" . formatFindings($realBugs));
    } else {
        // No baseline: still assert so failures are never silent.
        expect($realBugs)->toBeEmpty("Strict-variables real-bug findings detected (no baseline present):\n" . formatFindings($realBugs));
    }
});

test('orderbutton checkout renders one-time items without a period under strict_variables', function (): void {
    $renderer = new StrictTemplateRenderer();

    $html = $renderer->renderTemplate(PATH_MODS . '/Orderbutton/templates/client/mod_orderbutton_checkout.html.twig', [
        'app_area' => 'client',
        'client' => new PermissiveStub(['client_is_taxable' => false, 'client_balance_get_total' => 0]),
        'request' => [
            'checkout' => true,
            'show_custom_form_values' => false,
            'promocode' => '',
        ],
        'settings' => [],
        'guest' => [
            'cart_get' => [
                'items' => [
                    [
                        'id' => 1,
                        'title' => 'Test product',
                        'quantity' => 1,
                        'discount_price' => 0,
                        'total' => 10,
                        'setup_price' => 0,
                        'discount_setup' => 0,
                        'form_id' => null,
                    ],
                ],
                'promocode' => '',
                'discount' => 0,
                'subtotal' => 10,
                'total' => 10,
                'subscribable' => false,
                'currency' => [
                    'code' => 'USD',
                    'conversion_rate' => 1,
                ],
            ],
            'cart_get_currency' => [
                'code' => 'USD',
                'conversion_rate' => 1,
            ],
            'invoice_gateways' => [
                [
                    'id' => 1,
                    'title' => 'Unsupported Gateway',
                    'accepted_currencies' => ['EUR'],
                    'allow_single' => true,
                    'allow_recurrent' => false,
                    'logo' => ['logo' => null, 'height' => 0, 'width' => 0],
                ],
                [
                    'id' => 2,
                    'title' => 'Subscription Gateway',
                    'accepted_currencies' => ['USD'],
                    'allow_single' => false,
                    'allow_recurrent' => true,
                    'logo' => ['logo' => null, 'height' => 0, 'width' => 0],
                ],
                [
                    'id' => 3,
                    'title' => 'Secondary Gateway',
                    'accepted_currencies' => ['USD'],
                    'allow_single' => true,
                    'allow_recurrent' => false,
                    'logo' => ['logo' => null, 'height' => 0, 'width' => 0],
                ],
            ],
        ],
    ]);

    expect($html)->toContain('Place Order and Continue to Payment')
        ->and($html)->toContain('Secondary Gateway')
        ->and($html)->toContain('id="order-gateway-3" value="3" autocomplete="off" checked')
        ->and($html)->not->toContain('Subscription Gateway');
});

test('orderbutton client form renders incomplete custom field configuration under strict_variables', function (): void {
    $renderer = new StrictTemplateRenderer();

    $html = $renderer->renderTemplate(PATH_MODS . '/Orderbutton/templates/client/mod_orderbutton_client.html.twig', [
        'client' => null,
        'request' => new PermissiveStub(['checkout' => true]),
        'settings' => new PermissiveStub(['signup_tos' => 'disabled']),
        'guest' => new PermissiveStub([
            'client_custom_fields' => [
                'custom_1' => ['title' => 'Inactive field'],
                'custom_2' => ['title' => 'Active field', 'active' => true],
            ],
        ]),
    ]);

    expect($html)
        ->not->toContain('id="custom_1"')
        ->toContain('id="custom_2"');
});

test('signup renders country options with one default-country lookup', function (): void {
    $guest = new class {
        public int $defaultCountryLookups = 0;

        public function __isset(string $name): bool
        {
            return true;
        }

        public function __get(string $name): mixed
        {
            return match ($name) {
                'client_required' => ['country'],
                'system_countries' => ['GB' => 'United Kingdom', 'US' => 'United States'],
                'system_default_country' => $this->defaultCountry(),
                'system_timezones', 'client_custom_fields' => [],
                default => null,
            };
        }

        private function defaultCountry(): string
        {
            ++$this->defaultCountryLookups;

            return 'GB';
        }
    };
    $request = new class {
        public function __isset(string $name): bool
        {
            return true;
        }

        public function __get(string $name): mixed
        {
            return null;
        }
    };
    $templateLoader = new FilesystemLoader();
    $templateLoader->addPath(PATH_MODS . '/Page/templates/client', 'Page_client');
    $twig = new Environment(new ChainLoader([
        $templateLoader,
        new ArrayLoader([
            'layout_auth.html.twig' => '{% block auth_content %}{% endblock %}',
            'partial_auth_password_help.html.twig' => '',
            'layout_public.html.twig' => '{% block body %}{% endblock %}',
            'macro_functions.html.twig' => '{% macro recaptcha() %}{% endmacro %}',
        ]),
    ]), ['strict_variables' => true]);
    $twig->addFilter(new TwigFilter('trans', static fn (string $value): string => $value));
    $twig->addFilter(new TwigFilter('url', static fn (string $value): string => $value));
    $twig->addFilter(new TwigFilter('api_url', static fn (string $action, ?array $query = null, ?string $role = null): string => '/'));
    $twig->addFunction(new TwigFunction('antispam_honeypot', static fn (): array => ['enabled' => false]));
    $twig->addFunction(new TwigFunction('fb_api_form', static fn (array $config = []): string => ''));

    $html = $twig->render('@Page_client/mod_page_signup.html.twig', [
        'guest' => $guest,
        'request' => $request,
        'settings' => new PermissiveStub(['signup_tos' => 'disabled']),
        'public_logo_url' => false,
        'public_dark_logo_url' => false,
        'CSRFToken' => 'test-token',
    ]);

    expect($html)
        ->toContain('<option value="GB" label="United Kingdom" selected>United Kingdom</option>')
        ->and($guest->defaultCountryLookups)->toBe(1);
});

/*
 * Email templates use a sandboxed environment and a different global shape.
 * Run the same harness in email mode to catch issues specific to email rendering.
 */
test('all email templates render under strict_variables', function (): void {
    $renderer = new StrictTemplateRenderer();
    $findings = $renderer->renderAllTemplates(emailMode: true);

    $realBugs = array_values(array_filter($findings, fn (array $f): bool => $f['category'] === 'real-bug'));

    $findingsFile = dirname(__DIR__, 4) . '/Strict/findings_email.json';
    $isBaseline = file_exists(dirname(__DIR__, 4) . '/Strict/.baseline_email');

    if (!is_dir(dirname($findingsFile))) {
        mkdir(dirname($findingsFile), 0o755, true);
    }
    file_put_contents($findingsFile, json_encode($findings, JSON_PRETTY_PRINT));

    if ($isBaseline) {
        expect($realBugs)->toBeEmpty("New strict-variables findings in email templates:\n" . formatFindings($realBugs));
    }
});

/**
 * @param list<array{file: string, template: string, error: string, category: string}> $findings
 */
function formatFindings(array $findings): string
{
    $lines = [];
    foreach (array_slice($findings, 0, 50) as $finding) {
        $lines[] = sprintf('  - %s: %s', $finding['template'], $finding['error']);
    }
    if (count($findings) > 50) {
        $lines[] = sprintf('  ... and %d more', count($findings) - 50);
    }

    return implode("\n", $lines);
}
