<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use FOSSBilling\Core\Mail;

function mailGetUnderlyingEmail(Mail $mail): Symfony\Component\Mime\Email
{
    $ref = new ReflectionProperty($mail, 'email');

    return $ref->getValue($mail);
}

test('attach adds a file attachment to the underlying email message', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com', 'name' => 'Sender'],
        ['email' => 'receiver@example.com', 'name' => 'Receiver'],
        'Invoice created',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->attach('%PDF-1.4 fake invoice contents', 'Invoice-BB0001.pdf', 'application/pdf');

    $attachments = mailGetUnderlyingEmail($mail)->getAttachments();
    expect($attachments)->toHaveCount(1);

    $attachment = $attachments[0];
    expect($attachment->getFilename())->toBe('Invoice-BB0001.pdf');
    expect($attachment->getMediaType() . '/' . $attachment->getMediaSubtype())->toBe('application/pdf');
    expect($attachment->getBody())->toBe('%PDF-1.4 fake invoice contents');
});

test('attach can be called multiple times to add several attachments', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->attach('content-a', 'a.txt', 'text/plain');
    $mail->attach('content-b', 'b.txt', 'text/plain');

    expect(mailGetUnderlyingEmail($mail)->getAttachments())->toHaveCount(2);
});

test('addBcc accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addBcc('billing@example.com');

    $bcc = mailGetUnderlyingEmail($mail)->getBcc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $bcc))
        ->toBe(['billing@example.com']);
});

test('addBcc accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addBcc(['billing@example.com', 'accounts@example.com']);

    $bcc = mailGetUnderlyingEmail($mail)->getBcc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $bcc))
        ->toBe(['billing@example.com', 'accounts@example.com']);
});

test('addTo accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addTo('second@example.com');

    $to = mailGetUnderlyingEmail($mail)->getTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $to))
        ->toBe(['receiver@example.com', 'second@example.com']);
});

test('addTo accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addTo(['second@example.com', 'third@example.com']);

    $to = mailGetUnderlyingEmail($mail)->getTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $to))
        ->toBe(['receiver@example.com', 'second@example.com', 'third@example.com']);
});

test('addCc accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addCc('manager@example.com');

    $cc = mailGetUnderlyingEmail($mail)->getCc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $cc))
        ->toBe(['manager@example.com']);
});

test('addCc accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addCc(['manager@example.com', 'accounts@example.com']);

    $cc = mailGetUnderlyingEmail($mail)->getCc();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $cc))
        ->toBe(['manager@example.com', 'accounts@example.com']);
});

test('addReplyTo accepts a single address string', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addReplyTo('support@example.com');

    $replyTo = mailGetUnderlyingEmail($mail)->getReplyTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $replyTo))
        ->toBe(['support@example.com']);
});

test('addReplyTo accepts an array of address strings', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'sendmail'
    );

    $mail->addReplyTo(['support@example.com', 'billing@example.com']);

    $replyTo = mailGetUnderlyingEmail($mail)->getReplyTo();
    expect(array_map(static fn (Symfony\Component\Mime\Address $address): string => $address->getAddress(), $replyTo))
        ->toBe(['support@example.com', 'billing@example.com']);
});

test('send with an unknown transport throws InformationException', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'bogus-transport'
    );

    expect(fn () => $mail->send())->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('send with a custom transport and no DSN throws InformationException', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'custom'
    );

    expect(fn () => $mail->send())->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});

test('send failures surface as FOSSBilling Exception, not raw Error', function (): void {
    // An allowed scheme with an incomplete DSN fails inside Transport::fromDsn()
    // with no DNS or socket access, and throws outside TransportExceptionInterface
    // so it specifically exercises the Throwable boundary.
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'custom',
        'sendgrid://default'
    );

    expect(fn () => $mail->send())->toThrow(FOSSBilling\Core\Exception\BaseException::class);
});

test('validateCustomDsn accepts network transport schemes', function (string $dsn): void {
    expect(Mail::validateCustomDsn($dsn))->toBe($dsn);
})->with([
    'null' => ['null://null'],
    'smtp' => ['smtp://user:pass@smtp.example.com:587?verify_peer=0'],
    'smtps' => ['smtps://smtp.example.com:465'],
    'sendgrid' => ['sendgrid://apikey@default'],
    'sendgrid+api' => ['sendgrid+api://apikey@default'],
    'sendgrid+smtp' => ['sendgrid+smtp://apikey@default'],
    'sendgrid+smtps' => ['sendgrid+smtps://apikey@default'],
]);

test('validateCustomDsn trims surrounding whitespace', function (): void {
    expect(Mail::validateCustomDsn('  smtp://user:pass@smtp.example.com:587  '))->toBe('smtp://user:pass@smtp.example.com:587');
});

test('validateCustomDsn rejects local command transports, compounds, and command options', function (string $dsn): void {
    expect(fn () => Mail::validateCustomDsn($dsn))->toThrow(FOSSBilling\Core\Exception\InformationException::class);
})->with([
    'sendmail' => ['sendmail://default'],
    'sendmail+smtp' => ['sendmail+smtp://user@127.0.0.1:10025'],
    'native' => ['native://default'],
    'failover' => ['failover(smtp://a)'],
    'roundrobin' => ['roundrobin(smtp://a,smtp://b)'],
    'uppercase scheme' => ['SMTP://smtp.example.com'],
    'command option' => ['smtp://smtp.example.com?command=/bin/sh'],
    'trailing garbage' => ['smtp://smtp.example.com smtp://other.example.com'],
    'closing parenthesis' => ['smtp://smtp.example.com)'],
    'malformed' => ['not-a-dsn'],
    'missing host' => ['smtp://'],
    'empty' => [''],
    'blank' => ['   '],
]);

test('validateCustomDsn error messages do not disclose the submitted DSN', function (): void {
    $message = null;

    try {
        Mail::validateCustomDsn('sendmail+smtp://user:not-a-real-password@127.0.0.1:10025?command=/bin/true');
    } catch (FOSSBilling\Core\Exception\InformationException $e) {
        $message = $e->getMessage();
    }

    expect($message)->toBeString()
        ->not->toContain('not-a-real-password')
        ->not->toContain('sendmail');
});

test('validateCustomDsn hides the submitted DSN from exception traces', function (): void {
    $previousIgnoreArgs = ini_set('zend.exception_ignore_args', '0');
    $dsn = 'sendmail+smtp://user:not-a-real-password@127.0.0.1:10025?command=/bin/true';
    $trace = null;

    try {
        try {
            Mail::validateCustomDsn($dsn);
        } catch (FOSSBilling\Core\Exception\InformationException $e) {
            $trace = $e->getTrace();
        }
    } finally {
        if ($previousIgnoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $previousIgnoreArgs);
        }
    }

    $stringArgs = [];
    foreach ($trace ?? [] as $frame) {
        foreach ($frame['args'] ?? [] as $arg) {
            if (is_string($arg)) {
                $stringArgs[] = $arg;
            }
        }
    }

    expect($trace)->toBeArray()
        ->and(implode("\n", $stringArgs))->not->toContain('not-a-real-password');
});

test('send rejects a custom sendmail transport DSN before spawning a process', function (): void {
    $mail = new Mail(
        ['email' => 'sender@example.com'],
        ['email' => 'receiver@example.com'],
        'Subject',
        '<p>Body</p>',
        'custom',
        'sendmail+smtp://user@127.0.0.1:10025?command=/bin/sh%20-c%20id'
    );

    expect(fn () => $mail->send())->toThrow(FOSSBilling\Core\Exception\InformationException::class);
});
