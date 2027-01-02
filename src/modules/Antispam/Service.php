<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Box\Mod\Antispam;

use Box\Mod\Client\Event\BeforeAdminClientUpdateEvent;
use Box\Mod\Client\Event\BeforeClientLoginEvent;
use Box\Mod\Client\Event\BeforeClientSignUpEvent;
use Box\Mod\Profile\Event\BeforeClientProfileUpdateEvent;
use Box\Mod\Staff\Event\BeforeAdminLoginEvent;
use Box\Mod\Support\Event\BeforeGuestTicketCreateEvent;
use EmailChecker\Adapter;
use EmailChecker\Utilities;
use FOSSBilling\Core\Container\InjectionAwareInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Contracts\Cache\ItemInterface;

class Service implements InjectionAwareInterface
{
    private const array PROXY_FLAGS = ['is_resproxy', 'is_dcproxy', 'is_mobproxy', 'is_ispproxy', 'is_pubproxy'];

    protected ?\Pimple\Container $di = null;
    private Filesystem $filesystem;

    public function __construct()
    {
        $this->filesystem = new Filesystem();
    }

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
        if (isset($di['filesystem'])) {
            $this->filesystem = $di['filesystem'];
        }
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View antispam settings'),
                'description' => __trans('Allows the staff member to view antispam configuration and blocked IPs.'),
            ],
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage antispam settings'),
                'description' => __trans('Allows the staff member to block and unblock IP addresses.'),
            ],
            'manage_settings' => [],
        ];
    }

    #[AsEventListener]
    public function onBeforeClientSignUp(BeforeClientSignUpEvent $event): void
    {
        // Client\Api\Guest::create() already verifies the CAPTCHA before firing
        // this event. CAPTCHA tokens are single-use, so checking it again here
        // would reject every genuine signup.
        $di = $this->di ?? throw new \LogicException('Antispam service must be initialized before handling events.');
        $this->checkBlockedIp($di);
        $this->checkSpam($di, $event->input);
        $this->checkTempEmail($di, $event->input);
        $this->checkHoneypot($di, $event->input);
    }

    #[AsEventListener]
    public function onBeforeGuestTicketCreate(BeforeGuestTicketCreateEvent $event): void
    {
        if (($event->input['author_role'] ?? null) !== 'guest') {
            return;
        }

        $di = $this->di ?? throw new \LogicException('Antispam service must be initialized before handling events.');

        $this->checkBlockedIp($di);
        $this->checkCaptcha($event->input);
        $this->checkSpam($di, $event->input);
        $this->checkTempEmail($di, $event->input);
    }

    #[AsEventListener]
    public function onBeforeClientProfileUpdate(BeforeClientProfileUpdateEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Antispam service must be initialized before handling events.');
        $this->checkBlockedIp($di);
    }

    #[AsEventListener]
    public function onBeforeAdminClientUpdate(BeforeAdminClientUpdateEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Antispam service must be initialized before handling events.');
        $this->checkBlockedIp($di);
    }

    #[AsEventListener]
    public function onBeforeClientLogin(BeforeClientLoginEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Antispam service must be initialized before handling events.');
        $this->checkBlockedIp($di);
    }

    #[AsEventListener]
    public function onBeforeAdminLogin(BeforeAdminLoginEvent $event): void
    {
        $di = $this->di ?? throw new \LogicException('Antispam service must be initialized before handling events.');
        $this->checkBlockedIp($di);
    }

    private function checkBlockedIp(\Pimple\Container $di): void
    {
        $config = $di['mod_config']('Antispam');
        if (isset($config['block_ips']) && $config['block_ips'] && isset($config['blocked_ips'])) {
            $blocked_ips = explode(PHP_EOL, $config['blocked_ips']);
            $blocked_ips = array_map(trim(...), $blocked_ips);
            if (in_array($di['request']->getClientIp(), $blocked_ips)) {
                throw new \FOSSBilling\Core\Exception\InformationException('Your IP address (:ip) is blocked. Please contact our support to lift your block.', [':ip' => $di['request']->getClientIp()], 403);
            }
        }
    }

    /** @param array<string, mixed> $params */
    private function checkSpam(\Pimple\Container $di, array $params): void
    {
        $data = [
            'ip' => $params['ip'] ?? null,
            'email' => $params['email'] ?? null,
        ];

        $config = $di['mod_config']('Antispam');

        if (isset($config['sfs']) && $config['sfs']) {
            $antispamService = $di['mod_service']('Antispam');
            $antispamService->isInStopForumSpamDatabase($data);
        }

        if (isset($config['abuseipdb_enabled']) && $config['abuseipdb_enabled']) {
            $antispamService = $di['mod_service']('Antispam');
            $antispamService->isInAbuseIPDBDatabase((string) ($data['ip'] ?? ''));
        }

        if (isset($config['vpndetection_enabled']) && $config['vpndetection_enabled']) {
            $antispamService = $di['mod_service']('Antispam');
            $antispamService->isAnonymousIp((string) ($data['ip'] ?? ''));
        }
    }

    public function checkCaptcha(array $params): void
    {
        $di = $this->di;
        $config = $di['mod_config']('Antispam');

        if (isset($config['captcha_enabled']) && $config['captcha_enabled']) {
            $provider = $config['captcha_provider'] ?? 'recaptcha_v2';

            if ($provider === 'recaptcha_v2' || $provider === 'recaptcha_v3') {
                if (!isset($config['captcha_recaptcha_privatekey']) || $config['captcha_recaptcha_privatekey'] == '') {
                    throw new \FOSSBilling\Core\Exception\InformationException("To use reCAPTCHA you must get an API key from <a href='https://www.google.com/recaptcha/admin/create'>here</a>");
                }

                if (!isset($params['g-recaptcha-response']) || $params['g-recaptcha-response'] == '') {
                    throw new \FOSSBilling\Core\Exception\InformationException('You have to complete the CAPTCHA to continue');
                }

                $httpClient = $di['http_client'];
                $response = $httpClient->request('POST', 'https://google.com/recaptcha/api/siteverify', [
                    'body' => [
                        'secret' => $config['captcha_recaptcha_privatekey'],
                        'response' => $params['g-recaptcha-response'],
                        'remoteip' => $di['request']->getClientIp(),
                    ],
                ]);
                $content = $response->toArray();

                if (!isset($content['success']) || $content['success'] !== true) {
                    throw new \FOSSBilling\Core\Exception\InformationException('reCAPTCHA verification failed.');
                }

                if ($provider === 'recaptcha_v3') {
                    $threshold = (float) ($config['captcha_recaptcha_v3_threshold'] ?? 0.5);
                    if (!is_finite($threshold)) {
                        $threshold = 0.5;
                    }
                    $threshold = min(1.0, max(0.0, $threshold));
                    $score = isset($content['score']) ? (float) $content['score'] : 0.0;

                    if ($score < $threshold) {
                        throw new \FOSSBilling\Core\Exception\InformationException('reCAPTCHA verification failed.');
                    }

                    $expectedAction = 'fossbilling_submit';
                    $action = $params['g-recaptcha-action'] ?? $expectedAction;

                    if ($action !== $expectedAction || ($content['action'] ?? null) !== $expectedAction) {
                        throw new \FOSSBilling\Core\Exception\InformationException('reCAPTCHA verification failed.');
                    }
                }
            } elseif ($provider === 'turnstile') {
                if (empty($config['turnstile_secret_key'])) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Cloudflare Turnstile secret key is not configured.');
                }

                $turnstile_response = $params['cf-turnstile-response'] ?? null;
                if (empty($turnstile_response)) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Please complete the CAPTCHA verification.');
                }

                $httpClient = $di['http_client'];
                $response = $httpClient->request('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'body' => [
                        'secret' => $config['turnstile_secret_key'],
                        'response' => $turnstile_response,
                        'remoteip' => $di['request']->getClientIp(),
                    ],
                ]);
                $content = $response->toArray();

                if (!isset($content['success']) || $content['success'] !== true) {
                    throw new \FOSSBilling\Core\Exception\InformationException('CAPTCHA verification failed. Please try again.');
                }
            } elseif ($provider === 'hcaptcha') {
                if (empty($config['hcaptcha_secret_key'])) {
                    throw new \FOSSBilling\Core\Exception\InformationException('hCaptcha secret key is not configured.');
                }

                $hcaptcha_response = $params['h-captcha-response'] ?? null;
                if (empty($hcaptcha_response)) {
                    throw new \FOSSBilling\Core\Exception\InformationException('Please complete the CAPTCHA verification.');
                }

                $httpClient = $di['http_client'];
                $response = $httpClient->request('POST', 'https://hcaptcha.com/siteverify', [
                    'body' => [
                        'secret' => $config['hcaptcha_secret_key'],
                        'response' => $hcaptcha_response,
                        'remoteip' => $di['request']->getClientIp(),
                    ],
                ]);
                $content = $response->toArray();

                if (!isset($content['success']) || $content['success'] !== true) {
                    throw new \FOSSBilling\Core\Exception\InformationException('CAPTCHA verification failed. Please try again.');
                }
            }
        }
    }

    /** @param array<string, mixed> $params */
    private function checkTempEmail(\Pimple\Container $di, array $params): void
    {
        $config = $di['mod_config']('Antispam');

        $check = $config['check_temp_emails'] ?? true;
        if ($check) {
            $email = $params['email'] ?? '';

            $antispamService = $di['mod_service']('Antispam');
            $antispamService->isATempEmail($email, true);
        }
    }

    /** @param array<string, mixed> $params */
    private function checkHoneypot(\Pimple\Container $di, array $params): void
    {
        $config = $di['mod_config']('Antispam');

        $enabled = $config['honeypot_enabled'] ?? true;
        if ($enabled) {
            $honeypotField = $config['honeypot_field'] ?? 'bio';

            if (!empty($params[$honeypotField])) {
                $di['logger']->info('Potential spam registration blocked. Reason: honeypot field was not empty.');

                throw new \FOSSBilling\Core\Exception\InformationException('Registration failed.');
            }
        }
    }

    /**
     * Pass params:
     * ip
     * email
     * username
     */
    public function isInStopForumSpamDatabase(array $data): bool
    {
        $url = 'https://www.stopforumspam.com/api';
        $httpClient = $this->di['http_client'];
        $queryParams = array_merge($data, ['f' => 'json']);
        $response = $httpClient->request(
            'GET',
            $url,
            ['query' => $queryParams]
        );
        $file_contents = $response->getContent(false);

        $json = json_decode($file_contents);
        if (!is_object($json) || isset($json->success) && !$json->success) {
            return false;
        }

        if (isset($json->username->appears) && $json->username->appears) {
            throw new \FOSSBilling\Core\Exception\InformationException('Your username is blacklisted in the Stop Forum Spam database');
        }
        if (isset($json->email->appears) && $json->email->appears) {
            throw new \FOSSBilling\Core\Exception\InformationException('Your e-mail is blacklisted in the Stop Forum Spam database');
        }
        if (isset($json->ip->appears) && $json->ip->appears) {
            throw new \FOSSBilling\Core\Exception\InformationException('Your IP address is blacklisted in the Stop Forum Spam database');
        }

        return true;
    }

    /**
     * Checks an IP address against the AbuseIPDB database.
     *
     * Throws when the reported abuse confidence score meets the configured
     * threshold. Missing configuration, private/reserved IPs, and API
     * failures fail open (return false) so signups are never blocked by
     * an unavailable reputation service.
     */
    public function isInAbuseIPDBDatabase(string $ip): bool
    {
        $config = $this->di['mod_config']('Antispam');

        if (empty($config['abuseipdb_enabled'])) {
            return false;
        }

        $apiKey = trim((string) ($config['abuseipdb_api_key'] ?? ''));
        if ($apiKey === '') {
            return false;
        }

        $ip = trim($ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Skip private and reserved ranges (local dev, CI, internal networks).
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $threshold = $config['abuseipdb_threshold'] ?? 75;
        $threshold = is_numeric($threshold) ? (int) $threshold : 75;
        $threshold = min(100, max(0, $threshold));

        $maxAge = $config['abuseipdb_max_age'] ?? 30;
        $maxAge = is_numeric($maxAge) ? (int) $maxAge : 30;
        $maxAge = min(365, max(1, $maxAge));

        $score = $this->getAbuseIPDBScore($ip, $apiKey, $maxAge);
        if ($score === null) {
            return false;
        }

        if ($score >= $threshold) {
            throw new \FOSSBilling\Core\Exception\InformationException('Your IP address is blacklisted in the AbuseIPDB database');
        }

        return true;
    }

    private function getAbuseIPDBScore(string $ip, string $apiKey, int $maxAge): ?int
    {
        $cacheKey = 'abuseipdb_' . hash('xxh3', $ip . '_' . $maxAge);

        return $this->di['cache']->get($cacheKey, function (ItemInterface $item) use ($ip, $apiKey, $maxAge) {
            $item->expiresAfter(86400); // Scores are cached for 24 hours to stay within the free API quota.

            try {
                $response = $this->di['http_client']->request('GET', 'https://api.abuseipdb.com/api/v2/check', [
                    'headers' => [
                        'Key' => $apiKey,
                        'Accept' => 'application/json',
                    ],
                    'query' => [
                        'ipAddress' => $ip,
                        'maxAgeInDays' => $maxAge,
                    ],
                    // Bound the user-facing wait: without these, a stalled
                    // connection hangs signups until Symfony's 60s idle
                    // timeout instead of failing open quickly.
                    'timeout' => 5,
                    'max_duration' => 10,
                ]);

                if ($response->getStatusCode() !== 200) {
                    $item->expiresAfter(3600);
                    $this->di['logger']->warning('AbuseIPDB check failed for IP :ip with status :status', [':ip' => $ip, ':status' => $response->getStatusCode()]);

                    return null;
                }

                $content = $response->toArray(false);
                $score = $content['data']['abuseConfidenceScore'] ?? null;
                if (!is_numeric($score)) {
                    $item->expiresAfter(3600);

                    return null;
                }

                return min(100, max(0, (int) $score));
            } catch (\Throwable $e) {
                $item->expiresAfter(3600);
                $this->di['logger']->warning('AbuseIPDB check failed for IP :ip: :error', [':ip' => $ip, ':error' => $e->getMessage()]);

                return null;
            }
        });
    }

    /**
     * Checks with VPNDetection whether an IP address hides its user's own.
     *
     * Throws for the kinds selected in the settings. Privacy relays such as
     * iCloud Private Relay are allowed, since people use them without knowing.
     * Missing configuration, private/reserved IPs, API failures and flags the
     * answer leaves out fail open (return false).
     */
    public function isAnonymousIp(string $ip): bool
    {
        $config = $this->di['mod_config']('Antispam');

        if (empty($config['vpndetection_enabled'])) {
            return false;
        }

        $apiKey = trim((string) ($config['vpndetection_api_key'] ?? ''));
        $ip = trim($ip);
        // Private and reserved ranges (local dev, CI, internal networks) are skipped.
        if ($apiKey === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $flags = $this->getVpnDetectionFlags($ip, $apiKey);
        if ($flags === null || in_array('is_relay', $flags, true)) {
            return false;
        }

        $blocked = match ($config['vpndetection_block'] ?? 'vpn') {
            'tor' => ['is_tor'],
            'proxy' => ['is_tor', 'is_vpn', ...self::PROXY_FLAGS],
            default => ['is_tor', 'is_vpn'],
        };

        if (array_intersect($blocked, $flags) !== []) {
            throw new \FOSSBilling\Core\Exception\InformationException('Connections through a VPN, proxy or Tor are not allowed. Please turn yours off and try again.');
        }

        return true;
    }

    /**
     * @return list<string>|null the flags that are true for the IP address, null if the lookup failed
     */
    private function getVpnDetectionFlags(string $ip, string $apiKey): ?array
    {
        return $this->di['cache']->get('vpndetection_' . hash('xxh3', $ip), function (ItemInterface $item) use ($ip, $apiKey) {
            $item->expiresAfter(86400);

            try {
                $response = $this->di['http_client']->request('GET', 'https://api.vpndetection.io/' . $ip, [
                    'headers' => [
                        'X-Api-Key' => $apiKey,
                        'Accept' => 'application/json',
                    ],
                    // Bound the user-facing wait, as for AbuseIPDB above.
                    'timeout' => 5,
                    'max_duration' => 10,
                ]);

                if ($response->getStatusCode() !== 200) {
                    $item->expiresAfter(3600);
                    $this->di['logger']->warning('VPNDetection check failed for IP :ip with status :status', [':ip' => $ip, ':status' => $response->getStatusCode()]);

                    return null;
                }

                $content = $response->toArray(false);

                return array_values(array_filter(
                    ['is_tor', 'is_vpn', 'is_relay', ...self::PROXY_FLAGS],
                    fn (string $flag): bool => ($content[$flag] ?? null) === true,
                ));
            } catch (\Throwable $e) {
                $item->expiresAfter(3600);
                $this->di['logger']->warning('VPNDetection check failed for IP :ip: :error', [':ip' => $ip, ':error' => $e->getMessage()]);

                return null;
            }
        });
    }

    /**
     * Checks if a provided email address is using a disposable email service.
     *
     * @param string $email the email address to check
     * @param bool   $throw (optional) Configures if you want the function to throw an exception. Defaults to true.
     *
     * @return bool true if the email address is disposable, false if it isn't
     */
    public function isATempEmail(string $email, bool $throw = true): bool
    {
        /*
         * The EmailChecker package utilizes PHP's email verification which does not correctly validate international email addresses.
         * We are already using a proper validation package that does validate these as it should, so below is actually a workaround for the limitation.
         * @see https://github.com/MattKetmo/EmailChecker/issues/92
         *
         * Without this workaround, FOSSBilling would be unable to accept international email addresses when disposable email checking is enabled.
         */
        $adapter = new Adapter\ArrayAdapter($this->getTempMailDomainDB());

        try {
            [$local, $domain] = Utilities::parseEmailAddress($email);
        } catch (\Exception) {
            // Just to be on the safe side, assume the email is valid if there was an error.
            return false;
        }
        $invalid = $adapter->isThrowawayDomain($domain);
        if ($invalid && $throw) {
            throw new \FOSSBilling\Core\Exception\InformationException('Disposable email addresses are not allowed');
        }

        return $invalid;
    }

    /**
     * Fetches the most recent list of disposable email addresses, parses them to remove blanks or invalid domains, and then returns it as an array.
     * The database is from here: https://github.com/7c/fakefilter
     * Results are cached for 1 week unless there's an error at which point the list will be retried in a half hour.
     */
    private function getTempMailDomainDB(): array
    {
        return $this->di['cache']->get('tempMailDB', function (ItemInterface $item) {
            $item->expiresAfter(86400); // The list is updated once every 24 hours, so we will cache it for that long

            $httpClient = $this->di['http_client'];
            $response = $httpClient->request('GET', 'https://raw.githubusercontent.com/7c/fakefilter/main/txt/data.txt');
            $dbPath = Path::join(PATH_CACHE, 'tempEmailDB.txt');

            if ($response->getStatusCode() === 200) {
                $this->filesystem->dumpFile($dbPath, $response->getContent());
            } else {
                $item->expiresAfter(3600);

                return [];
            }

            $database = file($dbPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $this->filesystem->remove($dbPath);
            if (!$database) {
                $item->expiresAfter(3600);

                return [];
            }

            return array_filter($database, fn ($domain): bool => !str_starts_with($domain, '#') && filter_var($domain, FILTER_VALIDATE_DOMAIN));
        });
    }
}
