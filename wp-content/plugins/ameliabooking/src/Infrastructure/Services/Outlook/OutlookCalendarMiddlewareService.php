<?php

namespace AmeliaBooking\Infrastructure\Services\Outlook;

use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Repository\User\ProviderRepository;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaVendor\GuzzleHttp\Exception\GuzzleException;
use Exception;
use Microsoft\Kiota\Abstractions\ApiException as GraphException;
use Microsoft\Graph\Generated\Models\Calendar;
use Microsoft\Graph\Generated\Models\User;

class OutlookCalendarMiddlewareService extends AbstractOutlookCalendarMiddlewareService
{
    private const OUTLOOK_USER_INFO_URL = 'https://graph.microsoft.com/oidc/userinfo';
    private $graph;
    private $outlookCalendarSettings;
    private $service;
    private $outlookUserInfoUrl;
    /** @var LoggerInterface */
    private $logger;
    /** @var ProviderRepository */
    private $providerRepository;
    /** @var MiddlewareConnectService */
    private $connectService;

    /**
     * OutlookCalendarMiddlewareService constructor.
     *
     * @param SettingsService          $settingsService
     * @param LoggerInterface          $logger
     * @param ProviderRepository       $providerRepository
     * @param MiddlewareConnectService $connectService
     */
    public function __construct(
        SettingsService $settingsService,
        LoggerInterface $logger,
        ProviderRepository $providerRepository,
        MiddlewareConnectService $connectService
    ) {
        $this->service = $settingsService;
        $this->outlookCalendarSettings = $settingsService->getCategorySettings('outlookCalendar');
        $this->graph = new OutlookGraphClient();
        $this->outlookUserInfoUrl = self::OUTLOOK_USER_INFO_URL;
        $this->logger = $logger->channel(LoggerInterface::CHANNEL_SYNC);
        $this->providerRepository = $providerRepository;
        $this->connectService = $connectService;
    }

    public function getAuthUrl(?int $providerId, ?string $returnUrl): ?string
    {
        return $this->connectService->getStartUrl('outlook', AMELIA_MIDDLEWARE_URL, $providerId, $returnUrl);
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    public function getCalendarList(array $providerOutlookCalendar): array
    {
        $calendars = [];
        $this->authorizeProvider($providerOutlookCalendar);

        try {
            $outlookCalendars = $this->graph
                ->createCollectionRequest('GET', '/me/calendars')
                ->setReturnType(Calendar::class)
                ->setPageSize(100)
                ->getPage();

            /** @var Calendar $outlookCalendar */
            foreach ($outlookCalendars as $outlookCalendar) {
                if ($outlookCalendar->getCanEdit() !== false) {
                    $calendars[] = [
                        'id'        => $outlookCalendar->getId(),
                        'name'      => $outlookCalendar->getName(),
                        'owner'     => $outlookCalendar->getOwner() ? $outlookCalendar->getOwner()->getName() : null,
                        'isDefault' => $outlookCalendar->getIsDefaultCalendar() === true,
                    ];
                }
            }
        } catch (GraphException $e) {
            $this->logger->error(
                'OutlookCalendar: Failed to fetch calendar list',
                ['exception' => $e]
            );
            throw new Exception('Failed to fetch Outlook calendars: ' . $e->getMessage());
        }

        return $calendars;
    }

    /**
     * @param array|null $provider
     * @throws Exception
     */
    public function authorizeProvider(array $provider = null): void
    {
        $graph = $this->getGraph($provider);

        if (!$graph) {
            throw new Exception('No access token found for Outlook Calendar.');
        }

        $this->graph = $graph;
    }

    /**
     * @param array $token
     *
     * @return bool
     */
    private function isAccessTokenExpired(array $token): bool
    {
        if (!isset($token['created'])) {
            return true;
        }

        return ($token['created'] + ($token['expires_in'] - 30)) < time();
    }

    /**
     * Get configured Graph client with the appropriate token (provider-specific or global)
     *
     * @param array|null $providerOutlookCalendar
     * @return OutlookGraphClient|null
     * @throws Exception
     */
    public function getGraph(array $providerOutlookCalendar = null): ?OutlookGraphClient
    {
        $accessTokenJson = $this->outlookCalendarSettings['accessToken'] ?? null;

        if ($providerOutlookCalendar && isset($providerOutlookCalendar['token'])) {
            $accessTokenJson = $providerOutlookCalendar['token'];
        }

        $accessTokenJson = $this->normalizeAccessToken($accessTokenJson);

        if (!$accessTokenJson) {
            $this->logger->warning(
                'OutlookCalendar: No access token available'
            );
            return null;
        }

        $accessToken = json_decode($accessTokenJson, true);
        if (!is_array($accessToken) || empty($accessToken['access_token'])) {
            $this->logger->error(
                'OutlookCalendar: Invalid access token format'
            );
            return null;
        }

        $graph = new OutlookGraphClient();

        $isProviderToken = $providerOutlookCalendar && isset($providerOutlookCalendar['token']);

        if ($this->isAccessTokenExpired($accessToken)) {
            $refreshToken = $accessToken['refresh_token'] ?? null;
            $newAccessToken = $refreshToken ? $this->getRefreshAccessToken($refreshToken) : null;

            if (!$newAccessToken) {
                $this->logger->error(
                    'OutlookCalendar: Failed to refresh access token',
                    [
                        'accountId'   => $providerOutlookCalendar['id'] ?? null,
                        'tokenSource' => $isProviderToken ? 'provider' : 'globalSettings',
                        'tokenIssued' => isset($accessToken['created'])
                            ? gmdate('Y-m-d H:i:s', (int)$accessToken['created']) . ' UTC'
                            : null,
                    ]
                );
                return null;
            }

            // The refreshed token must be stored, otherwise the connect-time refresh token keeps being
            // reused and Microsoft rejects it once its own 90 day window elapses (AMR-2563).
            if ($isProviderToken) {
                $this->persistProviderAccessToken($providerOutlookCalendar, $newAccessToken);
            } else {
                $this->outlookCalendarSettings['accessToken'] = json_encode($newAccessToken);
                $this->service->setCategorySettings('outlookCalendar', $this->outlookCalendarSettings);
            }

            $graph->setAccessToken($newAccessToken['access_token']);
        } else {
            $graph->setAccessToken($accessToken['access_token']);
        }

        return $graph;
    }

    /**
     * Store a refreshed token back on the employee's Outlook Calendar account row
     *
     * @param array $providerOutlookCalendar
     * @param array $newAccessToken
     *
     * @return void
     */
    private function persistProviderAccessToken(array $providerOutlookCalendar, array $newAccessToken): void
    {
        $accountId = !empty($providerOutlookCalendar['id']) ? (int)$providerOutlookCalendar['id'] : null;

        if (!$accountId) {
            $this->logger->warning(
                'OutlookCalendar: Refreshed access token not stored - no account id in provider calendar data'
            );
            return;
        }

        try {
            $this->providerRepository->updateOutlookCalendarAccountToken(
                $accountId,
                json_encode($newAccessToken)
            );
        } catch (\Exception $e) {
            // The refreshed token is usable for this request even when it cannot be stored,
            // so a failed write must not break the sync that triggered it.
            $this->logger->error(
                'OutlookCalendar: Failed to store refreshed access token',
                [
                    'exception' => $e,
                    'accountId' => $accountId,
                ]
            );
        }
    }

    /**
     * Refresh access token and return the new token array
     *
     * @param string $refreshToken
     * @return array|null
     */
    private function getRefreshAccessToken(string $refreshToken): ?array
    {
        $endpoint = AMELIA_MIDDLEWARE_URL . 'outlook/authorization/refresh';

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(
            [
                'Content-Type: application/json',
                'Content-Length: ' . strlen(json_encode(['refresh_token' => $refreshToken])),
            ],
            $this->connectService->getSiteHeaders(AMELIA_MIDDLEWARE_URL)
        ));
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['refresh_token' => $refreshToken]));

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($httpCode === 401) {
            $this->connectService->forgetSite(AMELIA_MIDDLEWARE_URL);
        }

        if ($response) {
            $responseData = json_decode($response, true);
            $result = $responseData['result'] ?? null;
            if (isset($result['access_token'])) {
                // Microsoft rotates the refresh token on every refresh, but does not always return
                // a new one - keep the current one so the stored token stays refreshable.
                if (empty($result['refresh_token'])) {
                    $result['refresh_token'] = $refreshToken;
                }

                $result['created'] = time();
                return $result;
            }

            // A refresh token is bound to the app registration that issued it, so one minted by the
            // customer's own clientID/secret is rejected here. Callers only see null, which reads the
            // same as an unreachable middleware - the body is what tells the two apart.
            $this->logger->error(
                'OutlookCalendar: middleware refresh returned no access token',
                [
                    'httpCode'   => $httpCode,
                    'resultKeys' => is_array($result) ? array_keys($result) : null,
                    'body'       => substr($response, 0, 300),
                ]
            );

            return null;
        }

        // Without this the reason for the failure (expired refresh token, revoked consent, ...) is lost.
        $this->logger->error(
            'OutlookCalendar: Token refresh request did not return an access token',
            [
                'httpCode' => curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'curlError' => curl_error($ch) ?: null,
                'response' => is_string($response) ? mb_substr($response, 0, 1000) : null,
            ]
        );

        return null;
    }

    /**
     * Public wrapper for refreshing access token
     *
     * @param string $refreshToken
     * @return array|null
     */
    public function refreshAccessToken(string $refreshToken): ?array
    {
        return $this->getRefreshAccessToken($refreshToken);
    }

    /**
     * @param string $accessToken
     * @return array
     */
    public function getUserInfo(string $accessToken): array
    {
        // $accessToken may be a JSON envelope {"access_token":"...", ...} or a plain bearer string.
        $decoded = json_decode($this->normalizeAccessToken($accessToken), true);
        $bearer  = (is_array($decoded) && isset($decoded['access_token']))
            ? $decoded['access_token']
            : $accessToken;

        $oidcResponse = wp_remote_get($this->outlookUserInfoUrl, [
            'headers' => [
                'Authorization' => 'Bearer ' . $bearer,
                'Accept'        => 'application/json',
            ],
            'timeout' => 15,
        ]);

        $oidcData = [];
        if (!is_wp_error($oidcResponse)) {
            $oidcData = json_decode(wp_remote_retrieve_body($oidcResponse), true) ?? [];
        }

        $name    = $oidcData['name'] ?? null;
        $email   = $oidcData['email'] ?? $oidcData['preferred_username'] ?? null;
        $picture = $oidcData['picture'] ?? null;

        if (!$name || !$email) {
            $graph = new OutlookGraphClient();
            $graph->setAccessToken($bearer);

            // Attempt 1: /me — lightweight, requires User.Read scope.
            try {
                $me = $graph->createRequest('GET', '/me')
                    ->setReturnType(User::class)
                    ->execute();

                if (!$name && $me->getDisplayName()) {
                    $name = $me->getDisplayName();
                }
                if (!$email && ($me->getMail() ?? $me->getUserPrincipalName())) {
                    $email = $me->getMail() ?? $me->getUserPrincipalName();
                }
            } catch (\Exception $e) {
                $this->logger->warning(
                    'OutlookCalendar: /me failed (token may lack User.Read), trying /me/calendars',
                    ['exception' => $e]
                );
            }

            // Attempt 2: /me/calendars — works with Calendars.ReadWrite scope alone.
            if (!$name || !$email) {
                try {
                    $calendars = $graph->createCollectionRequest('GET', '/me/calendars')
                        ->setReturnType(Calendar::class)
                        ->setPageSize(10)
                        ->getPage();

                    foreach ($calendars as $calendar) {
                        $owner = $calendar->getOwner();
                        if ($owner) {
                            if (!$name && $owner->getName()) {
                                $name = $owner->getName();
                            }
                            if (!$email && $owner->getAddress()) {
                                $email = $owner->getAddress();
                            }
                            if ($name && $email) {
                                break;
                            }
                        }
                    }
                } catch (\Exception $e) {
                    $this->logger->error(
                        'OutlookCalendar: Failed to get user info from /me/calendars',
                        ['exception' => $e]
                    );
                }
            }
        }

        return [
            'email'   => $email,
            'name'    => $name,
            'picture' => $picture,
        ];
    }

    /**
     * @param string|null $accessToken
     *
     * @return string|null
     */
    private function normalizeAccessToken(?string $accessToken): ?string
    {
        if (!$accessToken) {
            return $accessToken;
        }

        $decoded = json_decode($accessToken, true);

        if (!is_array($decoded)) {
            $decoded = json_decode(stripslashes($accessToken), true);
        }

        $encoded = is_array($decoded) ? json_encode($decoded) : false;

        return $encoded ?: $accessToken;
    }

    /** @noinspection MoreThanThreeArgumentsInspection */
    /**
     * @param string $from
     * @param string $fromName
     * @param string $replyTo
     * @param string $to
     * @param string $subject
     * @param string $body
     * @param array $bccEmails
     * @param array $attachments
     *
     * @return void
     *
     * @throws GraphException
     * @throws Exception
     */
    public function sendEmail(
        string $from,
        string $fromName,
        string $replyTo,
        string $to,
        string $subject,
        string $body,
        array $bccEmails = [],
        array $attachments = []
    ) {
        $this->authorizeProvider();

        $attachmentList = [];

        foreach ($attachments as $attachment) {
            $attachmentList[] = [
                '@odata.type'  => '#microsoft.graph.fileAttachment',
                'name'         => $attachment['fileName'],
                'contentType'  => mime_content_type($attachment['filePath']),
                'contentBytes' => base64_encode(file_get_contents($attachment['filePath'])),
                'isInline'     => false,
            ];
        }

        $bccList = [];

        foreach ($bccEmails as $bcc) {
            $bccList[] = [
                'emailAddress' => [
                    'address' => trim($bcc),
                ]
            ];
        }

        $message = [
            'from'          => [
                'emailAddress' => [
                    'name' => mb_convert_encoding($fromName, 'UTF-8'),
                ]
            ],
            'subject'       => mb_convert_encoding($subject, 'UTF-8'),
            'body'          => [
                'contentType' => 'HTML',
                'content'     => mb_convert_encoding($body, 'UTF-8'),
            ],
            'toRecipients'  => [
                [
                    'emailAddress' => [
                        'address' => trim($to),
                    ],
                ]
            ],
            'replyTo'       => trim($replyTo) ? [
                [
                    'emailAddress' => [
                        'address' => trim($replyTo),
                    ],
                ]
            ] : [],
            'bccRecipients' => $bccList,
            'attachments'   => $attachmentList,
        ];

        try {
            $this->graph
                ->createRequest('POST', '/me/sendMail')
                ->attachBody(
                    [
                        'message'         => $message,
                        'saveToSentItems' => true
                    ]
                )
                ->execute();
        } catch (\Exception $e) {
            $this->logger->error(
                'OutlookCalendar: Failed to send email',
                ['exception' => $e]
            );
            throw new Exception('Failed to send email via Outlook: ' . $e->getMessage());
        }
    }

    /**
     * Get calendar lists for multiple Outlook accounts
     *
     * @param array $accounts
     *
     * @return array
     */
    public function getCalendarListsForAccounts(array $accounts): array
    {
        foreach ($accounts as &$account) {
            $account['calendarList'] = [];

            if (empty($account['token'])) {
                continue;
            }

            try {
                // The id is required so an expired token can be refreshed and stored for this account.
                $account['calendarList'] = $this->getCalendarList(
                    [
                        'id'    => $account['id'] ?? null,
                        'token' => $account['token'],
                    ]
                );
            } catch (\Exception $e) {
                // One unusable account must not blank the calendar lists of the remaining ones,
                // nor fail the request that asked for them (AMR-2563).
                $this->logger->error(
                    'OutlookCalendar: Failed to fetch calendar list for account',
                    [
                        'exception' => $e,
                        'accountId' => $account['id'] ?? null,
                    ]
                );
            }
        }

        return $accounts;
    }
}
