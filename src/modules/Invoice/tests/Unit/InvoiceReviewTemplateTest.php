<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

function invoiceReviewTemplate(string $fragment): Environment
{
    $twig = new Environment(new ArrayLoader(['fragment' => $fragment]), ['strict_variables' => true, 'autoescape' => 'html']);
    $twig->addFilter(new TwigFilter('trans', static fn (string $text, array $parameters = []): string => strtr($text, $parameters)));
    $twig->addFilter(new TwigFilter('format_currency', static fn (float|int|string $amount, string $currency): string => $currency . ' ' . number_format((float) $amount, 2)));
    $twig->addFilter(new TwigFilter('format_date', static fn (mixed $date): string => (string) $date));
    $twig->addFilter(new TwigFilter('api_url', static fn (string $path, ?array $query = null, ?string $role = null): string => '/api/' . $path));
    $twig->addFilter(new TwigFilter('url', static fn (string $path, ?array $query = null, ?string $area = null): string => '/' . $path));
    $twig->addFunction(new TwigFunction('fb_api_form', static fn (array $options): string => ''));
    $twig->addFunction(new TwigFunction('fb_api_link', static fn (array $options): string => isset($options['href']) ? 'href="' . htmlspecialchars($options['href']) . '"' : '', ['is_safe' => ['html']]));

    return $twig;
}

test('created invoice email includes guest and authenticated payment routes', function (): void {
    $source = (new Filesystem())->readFile(PATH_MODS . '/Invoice/templates/email/mod_invoice_created.html.twig');
    $start = strpos($source, '{% block content %}') + strlen('{% block content %}');
    $end = strrpos($source, '{% endblock %}');
    $html = invoiceReviewTemplate(substr($source, $start, $end - $start))->render('fragment', [
        'invoice_url' => 'https://billing.example/invoice',
        'invoice' => ['id' => 1, 'hash' => 'abc123', 'total' => 25, 'balance_due' => 25, 'currency' => 'USD', 'created_at' => '', 'due_at' => ''],
        'c' => ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test'],
        'guest' => ['system_email' => ['signature' => '']],
        'default_currency' => 'USD',
    ]);
    expect($html)->toContain('/invoice/abc123')
        ->and($html)->toContain('/invoice/pdf/abc123')
        ->and($html)->toContain('href=\'https://billing.example/invoice\'');
});

test('invoice credit removal renders exactly one working API href', function (): void {
    $source = (new Filesystem())->readFile(PATH_MODS . '/Invoice/templates/admin/mod_invoice_invoice.html.twig');
    preg_match('/<a[^\n]+Remove credit[^\n]+<\/a>/', $source, $match);
    $html = invoiceReviewTemplate($match[0])->render('fragment', ['invoice' => ['id' => 42]]);
    $dom = new DOMDocument();
    $dom->loadHTML($html);
    expect($dom->getElementsByTagName('a')->item(0)->getAttribute('href'))->toBe('/api/invoice/remove_credit')
        ->and(substr_count($html, 'href='))->toBe(1);
});

test('failed renewal actions offer registrar review only for zero-priced domains', function (string $productType, float $price): void {
    $source = (new Filesystem())->readFile(PATH_MODS . '/Invoice/templates/admin/mod_invoice_failed_items.html.twig');
    $start = strpos($source, '{% if item.renewal_outcome');
    $end = strpos($source, '{% endif %}', $start) + strlen('{% endif %}');
    $html = invoiceReviewTemplate(substr($source, $start, $end - $start))->render('fragment', [
        'item' => ['id' => 1, 'type' => 'order', 'task' => 'renew', 'price' => $price, 'product_type' => $productType],
    ]);
    expect(str_contains($html, 'Retry free renewal'))->toBe($productType === 'domain' && $price === 0.0);
})->with([['domain', 0.0], ['hosting', 0.0], ['domain', 10.0]]);

test('a paid renewal keeps its retry label', function (): void {
    $source = (new Filesystem())->readFile(PATH_MODS . '/Invoice/templates/admin/mod_invoice_failed_items.html.twig');
    $start = strpos($source, '{% if item.renewal_outcome');
    $end = strpos($source, '{% endif %}', $start) + strlen('{% endif %}');
    $html = invoiceReviewTemplate(substr($source, $start, $end - $start))->render('fragment', [
        'item' => ['id' => 1, 'renewal_outcome' => 'pending'],
    ]);
    expect($html)->toContain('>Approve one retry</a>');
});
