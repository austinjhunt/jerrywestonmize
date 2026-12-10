<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Infrastructure\Services\Payment;

use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Payment\AbstractPaymentService;
use AmeliaBooking\Domain\Services\Payment\PaymentServiceInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaBooking\Infrastructure\Services\Mollie\MollieClient;
use AmeliaBooking\Infrastructure\Services\Mollie\MollieResponse;

/**
 * Class MollieService
 *
 * All Mollie communication goes through MollieClient which uses a single
 * direct HTTP call per operation (no Omnipay dependency).
 * The Mollie settings are resolved once per request and cached in
 * $paymentsSettings so getCategorySettings() is called at most once.
 *
 * @package AmeliaBooking\Infrastructure\Services\Payment
 */
class MollieService extends AbstractPaymentService implements PaymentServiceInterface
{
    /** @var array|null Cached `payments` settings category. */
    private $paymentsSettings = null;

    /**
     * @var MollieMiddlewareService
     */
    private $middlewareService;

    /**
     * @param SettingsService          $settingsService
     * @param CurrencyService          $currencyService
     * @param LoggerInterface          $logger
     * @param MiddlewareConnectService $connectService
     */
    public function __construct(
        SettingsService $settingsService,
        CurrencyService $currencyService,
        LoggerInterface $logger,
        MiddlewareConnectService $connectService
    ) {
        parent::__construct($settingsService, $currencyService, $logger);
        $this->middlewareService = new MollieMiddlewareService($logger, $connectService);
    }

    /**
     * Lazy-load and return the full `payments` settings array.
     *
     * @return array
     */
    private function getPaymentsSettings(): array
    {
        if ($this->paymentsSettings === null) {
            $this->paymentsSettings = $this->settingsService->getCategorySettings('payments');
        }

        return $this->paymentsSettings;
    }

    /**
     * Return the active Mollie API key (test or live) from cached settings.
     *
     * @return string
     */
    private function getApiKey(): string
    {
        $mollie = $this->getPaymentsSettings()['mollie'] ?? [];

        if (!empty($mollie['accessToken']['access_token'])) {
            $accessToken = $this->middlewareService->getAccessToken(
                $mollie['accessToken'],
                function (string $refreshToken): void {
                    $this->saveRefreshToken($refreshToken);
                }
            );

            if ($accessToken === null) {
                throw new \RuntimeException(
                    'Unable to refresh the Mollie Connect access token. Reconnect Mollie in payment settings.'
                );
            }

            return $accessToken;
        }

        if (empty($mollie['testApiKey']) && empty($mollie['liveApiKey'])) {
            throw new \RuntimeException('Mollie API key not configured');
        }

        return !empty($mollie['testMode']) ? $mollie['testApiKey'] : $mollie['liveApiKey'];
    }

    /**
     * Return a configured MollieClient for the current API key or OAuth token.
     *
     * @return MollieClient
     */
    private function getClient(): MollieClient
    {
        $mollie  = $this->getPaymentsSettings()['mollie'] ?? [];
        $isOAuth = !empty($mollie['accessToken']['access_token']);

        return new MollieClient(
            $this->getApiKey(),
            $isOAuth && !PaymentConnectLivemode::isLiveMode($mollie['accessToken']['livemode'] ?? false)
        );
    }

    /**
     * @param bool|null $testMode
     *
     * @return string
     */
    public function getAuthUrl(?bool $testMode = null): string
    {
        if ($testMode === null) {
            $testMode = !empty($this->settingsService->getCategorySettings('payments')['mollie']['testMode']);
        }

        return $this->middlewareService->getStartUrl($testMode);
    }

    /**
     * @param array<string, mixed>|null $token
     * @param bool                      $testMode
     */
    public function connect(?array $token, bool $testMode): bool
    {
        $connection = MollieMiddlewareService::parseConnection($token);

        if ($connection === null) {
            $this->logger->debug('Mollie connect failed', ['gateway' => 'mollie', 'step' => 'parse_connection']);

            return false;
        }

        if ($connection['livemode'] === $testMode) {
            $this->logger->debug(
                'Mollie connect failed',
                [
                    'gateway'           => 'mollie',
                    'step'              => 'livemode_mismatch',
                    'connectionLive'    => $connection['livemode'],
                    'requestedTestMode' => $testMode,
                ]
            );
            $this->middlewareService->disconnect($connection);

            return false;
        }

        $accessToken = $this->middlewareService->getAccessToken(
            $connection,
            function (string $refreshToken) use (&$connection): void {
                $connection['refresh_token'] = $refreshToken;
            }
        );

        if ($accessToken === null) {
            $this->logger->debug('Mollie connect failed', ['gateway' => 'mollie', 'step' => 'token_refresh']);
            $this->middlewareService->disconnect($connection);

            return false;
        }

        $profileId = $this->getProfileId($accessToken, $connection['livemode']);

        if ($profileId !== null && $profileId !== '') {
            $connection['profile_id'] = $profileId;
        }

        $mollieSettings = $this->getMollieSettingsForPersist();

        $mollieSettings['accessToken'] = $connection;
        $mollieSettings['enabled']     = true;
        $mollieSettings['testMode']    = $testMode;
        $mollieSettings['liveApiKey']  = '';
        $mollieSettings['testApiKey']  = '';

        $this->settingsService->setSetting('payments', 'mollie', $mollieSettings);
        $this->paymentsSettings = null;

        return true;
    }

    /**
     * @return int
     */
    public function disconnectAccount(): int
    {
        $mollieSettings = $this->getMollieSettingsForPersist();
        $result         = PaymentConnectMiddlewareService::DISCONNECTED;

        if (!empty($mollieSettings['accessToken']['access_token'])) {
            $result = $this->middlewareService->disconnect($mollieSettings['accessToken']);

            if ($result === PaymentConnectMiddlewareService::FAILED) {
                return $result;
            }
        }

        $mollieSettings['accessToken'] = null;
        $this->settingsService->setSetting('payments', 'mollie', $mollieSettings);
        $this->paymentsSettings = null;

        return $result;
    }

    private const MAX_PROFILE_PAGES = 20;

    private function getProfileId(string $accessToken, bool $live): ?string
    {
        $client   = new MollieClient($accessToken);
        $profiles = [];
        $from     = null;

        for ($page = 0; $page < self::MAX_PROFILE_PAGES; $page++) {
            try {
                $response = $client->getProfiles($from);
            } catch (\RuntimeException $e) {
                $this->logger->error('Mollie profiles could not be read', ['gateway' => 'mollie', 'exception' => $e]);

                return null;
            }

            if (($response['_http_code'] ?? 0) !== 200) {
                $this->logger->error(
                    'Mollie profiles could not be read',
                    ['gateway' => 'mollie', 'status' => $response['_http_code'] ?? null]
                );

                return null;
            }

            $profiles = array_merge($profiles, $response['_embedded']['profiles'] ?? []);

            parse_str((string)parse_url((string)($response['_links']['next']['href'] ?? ''), PHP_URL_QUERY), $next);
            $from = !empty($next['from']) && is_string($next['from']) ? $next['from'] : null;

            if ($from === null) {
                break;
            }
        }

        return self::pickProfileId($profiles, $live, (string)home_url());
    }

    /**
     * @param array<array<string, mixed>> $profiles
     * @param bool                        $live
     * @param string                      $siteUrl
     */
    public static function pickProfileId(array $profiles, bool $live, string $siteUrl): ?string
    {
        $host  = static function ($url): string {
            return preg_replace('/^www\./', '', strtolower((string)parse_url((string)$url, PHP_URL_HOST)));
        };
        $site  = $host($siteUrl);
        $first = null;

        foreach ($profiles as $profile) {
            $status = $profile['status'] ?? '';

            if (!is_string($profile['id'] ?? null) || !($live ? $status === 'verified' : $status !== 'blocked')) {
                continue;
            }

            if ($site !== '' && $host($profile['website'] ?? '') === $site) {
                return $profile['id'];
            }

            $first = $first ?? $profile['id'];
        }

        return $first;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function withProfile(array $payload): array
    {
        $mollie = $this->getPaymentsSettings()['mollie'] ?? [];

        if (empty($mollie['accessToken']['access_token'])) {
            return $payload;
        }

        $profileId = $mollie['accessToken']['profile_id'] ?? null;

        if (empty($profileId)) {
            $profileId = $this->getProfileId(
                $this->getApiKey(),
                PaymentConnectLivemode::isLiveMode($mollie['accessToken']['livemode'] ?? false)
            );

            if ($profileId !== null) {
                $this->saveProfileId($profileId);
            }
        }

        if (empty($profileId)) {
            throw new MollieMissingWebsiteProfileException();
        }

        $payload['profileId'] = $profileId;

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function getMollieSettingsForPersist(): array
    {
        $persisted = $this->settingsService->getPersistedCategorySetting('payments', 'mollie');

        if ($persisted !== null) {
            return $persisted;
        }

        $payments = $this->settingsService->getCategorySettings('payments');
        $mollie   = is_array($payments) ? ($payments['mollie'] ?? null) : null;

        return is_array($mollie) ? $mollie : [];
    }

    private function saveProfileId(string $profileId): void
    {
        $mollieSettings = $this->getMollieSettingsForPersist();

        if (empty($mollieSettings['accessToken']['access_token'])) {
            return;
        }

        $mollieSettings['accessToken']['profile_id'] = $profileId;

        $this->settingsService->setSetting('payments', 'mollie', $mollieSettings);
        $this->paymentsSettings = null;
    }

    private function saveRefreshToken(string $refreshToken): void
    {
        $mollieSettings = $this->getMollieSettingsForPersist();

        if (empty($mollieSettings['accessToken']['access_token'])) {
            return;
        }

        $mollieSettings['accessToken']['refresh_token'] = $refreshToken;

        $this->settingsService->setSetting('payments', 'mollie', $mollieSettings);
        $this->paymentsSettings = null;
    }

    /**
     * Create a new Mollie payment and return a response object.
     *
     * On success, $response->isRedirect() is true and
     * $response->getRedirectUrl() returns the checkout URL.
     *
     * @param array $data      Payment parameters (returnUrl, notifyUrl, amount, ...).
     * @param array $transfers Unused for Mollie; kept for interface compatibility.
     *
     * @return MollieResponse
     * @throws \RuntimeException
     */
    public function execute($data, &$transfers): MollieResponse
    {
        $payload = [
            'amount'      => [
                'value'    => number_format((float)$data['amount'], 2, '.', ''),
                'currency' => $this->getPaymentsSettings()['currency'],
            ],
            'redirectUrl' => $data['returnUrl'],
            'webhookUrl'  => $data['notifyUrl'],
        ];

        if (!empty($data['description'])) {
            $payload['description'] = $data['description'];
        }

        if (!empty($data['metaData'])) {
            $payload['metadata'] = $data['metaData'];
        }

        if (!empty($data['method'])) {
            $payload['method'] = $data['method'];
        }

        try {
            $response = $this->getClient()->createPayment($this->withProfile($payload));
        } catch (\Exception $e) {
            $this->logger->error(
                'Mollie payment creation failed',
                ['gateway' => 'mollie', 'exception' => $e]
            );

            throw $e;
        }

        $mollieResponse = new MollieResponse($response);

        if (!$mollieResponse->isSuccessful()) {
            $this->logger->error(
                'Mollie payment creation failed',
                [
                    'gateway' => 'mollie',
                    'status'  => $mollieResponse->getCode(),
                    'message' => $mollieResponse->getMessage(),
                ]
            );
        }

        return $mollieResponse;
    }

    /**
     * Fetch an existing Mollie payment and wrap it in a MollieResponse.
     *
     * Callers use $response->getStatus() to read the payment status.
     *
     * @param array $data Must contain `id` (Mollie transaction reference).
     *
     * @return MollieResponse
     * @throws \RuntimeException
     */
    public function fetchPayment(array $data): MollieResponse
    {
        return new MollieResponse($this->getClient()->getPayment($data['id']));
    }

    /**
     * Create a Mollie payment (not a payment-link) and return a normalised result array.
     *
     * We intentionally use POST /v2/payments here rather than /v2/payment-links
     * because Mollie test-mode payment-links require Mollie dashboard authentication
     * to view their checkout page, while regular test payments at
     * checkout.mollie.com/pay/test/xxx are publicly accessible.
     * The webhook and redirect behaviour is identical between the two resource types.
     *
     * On success: ['link' => 'https://checkout.mollie.com/pay/...', 'status' => 200]
     * On failure: ['message' => '...', 'status' => <http_code>]
     *
     * @param array $data Payment body (amount, description, redirectUrl, webhookUrl).
     *
     * @return array
     */
    public function getPaymentLink($data): array
    {
        try {
            $response = $this->getClient()->createPayment($this->withProfile([
                'amount'      => $data['amount'],
                'description' => $data['description'] ?? '',
                'redirectUrl' => $data['redirectUrl'],
                'webhookUrl'  => $data['webhookUrl'],
            ]));
        } catch (MollieMissingWebsiteProfileException $e) {
            return [
                'message' => $e->getMessage(),
                'status'  => 500,
            ];
        } catch (\RuntimeException $e) {
            $this->logger->error(
                'Mollie payment link creation failed',
                ['gateway' => 'mollie', 'exception' => $e]
            );

            return [
                'message' => 'Unable to create Mollie payment link. Please try again later.',
                'status'  => 500,
            ];
        }

        // Regular Mollie payments expose the checkout URL at _links.checkout.href
        if (!empty($response['_links']['checkout']['href'])) {
            return [
                'link'   => $response['_links']['checkout']['href'],
                'status' => 200,
            ];
        }

        return [
            'message' => $response['detail'] ?? $response['title'] ?? $response['message'] ?? 'Unknown error',
            'status'  => (int)($response['_http_code'] ?? 500),
        ];
    }

    /**
     * Retrieve the details of a Mollie payment link by ID.
     *
     * @param string $id Payment-link ID (e.g. pl_ZtVHNuxWLs).
     *
     * @return array|null Decoded response or null on empty result.
     */
    public function fetchPaymentLink($id): ?array
    {
        $response = $this->getClient()->getPaymentLink($id);

        return !empty($response) ? $response : null;
    }

    /**
     * Issue a refund for a Mollie payment.
     *
     * Returns ['error' => false] on success or ['error' => '<message>'] on
     * failure, matching the interface expected by RefundPaymentCommandHandler.
     *
     * @param array $data Must contain `id`; optionally `amount`.
     *
     * @return array
     * @throws \RuntimeException
     */
    public function refund($data): array
    {
        $amount = !empty($data['amount'])
            ? $data['amount']
            : $this->getTransactionAmount($data['id'], null);

        if ($amount === null) {
            return ['error' => 'Unable to determine refund amount'];
        }

        $payload = [
            'amount' => [
                'value'    => number_format((float)$amount, 2, '.', ''),
                'currency' => $this->getPaymentsSettings()['currency'],
            ],
        ];

        try {
            $response = $this->getClient()->createRefund($data['id'], $payload);
        } catch (\Exception $e) {
            $this->logger->error(
                'Mollie refund failed',
                ['gateway' => 'mollie', 'exception' => $e]
            );

            throw $e;
        }

        $httpCode = $response['_http_code'] ?? 0;

        $error = ($httpCode >= 200 && $httpCode < 300)
            ? false
            : ($response['detail'] ?? $response['title'] ?? $response['message'] ?? 'Refund failed');

        if ($error !== false) {
            $this->logger->error(
                'Mollie refund failed',
                ['gateway' => 'mollie', 'message' => $error]
            );
        }

        return ['error' => $error];
    }

    /**
     * Return the charged amount value for a Mollie payment.
     *
     * @param string     $id        Mollie payment ID.
     * @param array|null $transfers Unused; kept for interface compatibility.
     *
     * @return string|null Amount string (e.g. "10.00") or null on error.
     * @throws \RuntimeException
     */
    public function getTransactionAmount($id, $transfers): ?string
    {
        $response = $this->getClient()->getPayment($id);

        return !empty($response['amount']['value']) ? $response['amount']['value'] : null;
    }

    /**
     * Validates a Mollie API key by checking its format and making a test API call.
     */
    public function validateKey(string $apiKey, bool $testMode): array
    {
        $expectedPrefix = $testMode ? 'test_' : 'live_';

        if (strpos($apiKey, $expectedPrefix) !== 0) {
            return ['valid' => false, 'message' => 'Invalid Mollie API key.'];
        }

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL            => 'https://api.mollie.com/v2/methods',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $apiKey],
        ]);

        curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

        if ($httpCode === 200) {
            return ['valid' => true, 'message' => 'Mollie API key is valid'];
        }

        return ['valid' => false, 'message' => 'Invalid Mollie API key.'];
    }
}
