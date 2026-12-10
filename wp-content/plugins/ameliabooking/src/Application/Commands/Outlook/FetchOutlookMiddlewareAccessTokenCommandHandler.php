<?php

namespace AmeliaBooking\Application\Commands\Outlook;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Factory\Outlook\OutlookCalendarFactory;
use AmeliaBooking\Domain\Services\Logger\LoggerInterface;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Outlook\OutlookCalendarRepository;
use AmeliaBooking\Infrastructure\Repository\User\ProviderRepository;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaBooking\Infrastructure\Services\Outlook\AbstractOutlookCalendarMiddlewareService;
use AmeliaBooking\Infrastructure\Services\Outlook\AbstractOutlookCalendarService;
use AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService;
use Throwable;

class FetchOutlookMiddlewareAccessTokenCommandHandler extends CommandHandler
{
    /**
     * @throws QueryExecutionException
     * @throws InvalidArgumentException
     * @throws AccessDeniedException
     */
    public function handle(FetchOutlookMiddlewareAccessTokenCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var MiddlewareConnectService $connectService */
        $connectService = $this->container->get('infrastructure.middleware.connect.service');

        // Without a signature this is the middleware reporting denied consent or a failed exchange.
        if ($command->getField('signature') === null) {
            $handoff = $connectService->cancelHandoff('outlook', $command->getField('handoff'));

            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Outlook Calendar was not connected');
            $result->setUrl($this->getLandingUrl($handoff['providerId'], $handoff['returnUrl']));

            return $result;
        }

        $handoff = $connectService->receiveToken(
            'outlook',
            $command->getField('access_token'),
            $command->getField('handoff'),
            $command->getField('signature')
        );

        $accessToken = $handoff['accessToken'];

        $providerId = $handoff['providerId'];

        $decodedToken = json_decode($accessToken, true);

        if (!is_array($decodedToken) || empty($decodedToken['access_token'])) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Access token is required');
            $result->setUrl($this->getLandingUrl($providerId, $handoff['returnUrl']));

            return $result;
        }

        if ($providerId) {
            /** @var ProviderRepository $providerRepository */
            $providerRepository = $this->container->get('domain.users.providers.repository');

            /** @var OutlookCalendarRepository $outlookCalendarRepository */
            $outlookCalendarRepository = $this->container->get('domain.outlook.calendar.repository');

            /** @var AbstractOutlookCalendarMiddlewareService $outlookCalendarMiddlewareService */
            $outlookCalendarMiddlewareService = $this->container->get('infrastructure.outlook.calendar.middleware.service');

            $hasExistingCalendar = false;
            try {
                $outlookCalendarRepository->getByProviderId($providerId);
                $hasExistingCalendar = true;
            } catch (\Exception $e) {
                $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_SYNC)->info(
                    'OutlookCalendar: No existing calendar found, this is the first account',
                    [
                        'exception'  => $e,
                        'providerId' => $providerId,
                    ]
                );
            }

            $primaryCalendarId = null;
            if (!$hasExistingCalendar) {
                try {
                    $calendarList = $outlookCalendarMiddlewareService->getCalendarList(['token' => $accessToken]);
                    $primaryCalendarId = $this->getPrimaryCalendarId($calendarList);
                } catch (\Exception $e) {
                    $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_SYNC)->warning(
                        'OutlookCalendar: Unable to fetch primary calendar',
                        [
                            'exception'  => $e,
                            'providerId' => $providerId,
                        ]
                    );
                }
            }

            $outlookCalendar = OutlookCalendarFactory::create([
                'token' => $accessToken,
                'calendarId' => $primaryCalendarId
            ]);

            $outlookCalendarRepository->beginTransaction();

            $additionalSettings = null;
            if (!$hasExistingCalendar) {
                /** @var SettingsService $settingsService */
                $settingsService = $this->container->get('domain.settings.service');
                $globalOutlookSettings = $settingsService->getCategorySettings('outlookCalendar');

                $additionalSettings = [
                    'insertPendingAppointments' => $globalOutlookSettings['insertPendingAppointments'] ?? false,
                    'includeBufferTime'         => $globalOutlookSettings['includeBufferTimeOutlookCalendar'] ?? false,
                    'title'                     => $globalOutlookSettings['title'] ?? null,
                    'description'               => $globalOutlookSettings['description'] ?? null,
                ];
            } else {
                $existingAccount = $providerRepository->getOutlookCalendarAccounts($providerId)[0] ?? null;

                if ($existingAccount) {
                    $additionalSettings = [
                        'insertPendingAppointments' => $existingAccount['insertPendingAppointments'] ?? false,
                        'includeBufferTime'         => $existingAccount['includeBufferTime']         ?? false,
                        'title'                     => $existingAccount['title']                     ?? null,
                        'description'               => $existingAccount['description']               ?? null,
                    ];
                }
            }

            if (!$outlookCalendarRepository->add($outlookCalendar, $providerId, $additionalSettings)) {
                $outlookCalendarRepository->rollback();
                $result->setResult(CommandResult::RESULT_ERROR);
                $result->setMessage('Failed to add Outlook Calendar');
                return $result;
            }

            $outlookCalendarRepository->commit();

            do_action('amelia_after_outlook_calendar_added', $outlookCalendar ? $outlookCalendar->toArray() : null, $providerId);

            if (!$hasExistingCalendar) {
                $providerRepository->updateFieldById($providerId, null, 'outlookCalendarId');
            }

            /** @var AbstractOutlookCalendarService $outlookCalendarService */
            $outlookCalendarService = $this->container->get('infrastructure.outlook.calendar.service');

            try {
                $outlookCalendarService->ensureTwoWaySyncForProvider((int)$providerId);
            } catch (Throwable $e) {
                $this->container->getLoggerService()->channel(LoggerInterface::CHANNEL_SYNC)->error(
                    'OutlookCalendar: ensureTwoWaySync after middleware OAuth failed',
                    [
                        'exception'  => $e,
                        'providerId' => $providerId,
                    ]
                );
            }

            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Successfully fetched access token');
            $result->setUrl($this->getLandingUrl($providerId, $handoff['returnUrl']));

            return $result;
        }

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $outlookSettings = $settingsService->getCategorySettings('outlookCalendar');
        $outlookSettings['accessToken'] = $accessToken;
        /** @var AbstractOutlookCalendarMiddlewareService  $outlookCalendarMiddlewareService */
        $outlookCalendarMiddlewareService = $this->container->get('infrastructure.outlook.calendar.middleware.service');
        $outlookAccountData = $outlookCalendarMiddlewareService->getUserInfo($accessToken);
        $outlookSettings['mailEnabled'] = true;

        $outlookSettings['outlookAccountData'] = [
            'name'    => $outlookAccountData['name'],
            'email'   => $outlookAccountData['email'],
            'picture' => $outlookAccountData['picture']
        ];

        $settingsService->setCategorySettings('outlookCalendar', $outlookSettings);

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully fetched access token');
        $result->setData($outlookAccountData);
        $result->setUrl($this->getLandingUrl(null, null));

        return $result;
    }

    /**
     * Where the admin lands after the connect flow. The return URL was validated and stored on this site
     * when the flow started.
     */
    private function getLandingUrl(?int $providerId, ?string $returnUrl): string
    {
        if ($returnUrl) {
            return $returnUrl;
        }

        if ($providerId) {
            return PageSlugService::url(
                'wpamelia-employees',
                '/manage/' . $providerId . '/integrations/outlook-calendar'
            );
        }

        return PageSlugService::url(
            'wpamelia-features-integrations',
            '/integrations/microsoft/general'
        );
    }

    /**
     * @param array $calendarList
     *
     * @return string|null
     */
    private function getPrimaryCalendarId(array $calendarList): ?string
    {
        foreach ($calendarList as $calendar) {
            if (!empty($calendar['isDefault']) && !empty($calendar['id'])) {
                return $calendar['id'];
            }
        }

        foreach ($calendarList as $calendar) {
            if (!empty($calendar['owner']) && !empty($calendar['id'])) {
                return $calendar['id'];
            }
        }

        return !empty($calendarList[0]['id']) ? $calendarList[0]['id'] : null;
    }
}
