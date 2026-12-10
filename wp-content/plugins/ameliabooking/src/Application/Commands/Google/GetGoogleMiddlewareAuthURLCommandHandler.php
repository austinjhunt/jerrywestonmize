<?php

namespace AmeliaBooking\Application\Commands\Google;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Common\Exceptions\AuthorizationException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Google\AbstractGoogleCalendarMiddlewareService;

class GetGoogleMiddlewareAuthURLCommandHandler extends CommandHandler
{
    /**
     * @throws AccessDeniedException
     * @throws AuthorizationException
     */
    public function handle(GetGoogleMiddlewareAuthURLCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var AbstractGoogleCalendarMiddlewareService $googleCalendarMiddlewareService */
        $googleCalendarMiddlewareService = $this->container->get('infrastructure.google.calendar.middleware.service');

        $providerId = (int)$command->getField('id');
        $returnUrl = $command->getField('redirectUri');

        // The connect link carries the only proof the token callback accepts, so only someone allowed to
        // connect this calendar may get one.
        if ($providerId) {
            $command->authorizeProviderWritePermission($providerId);
        } elseif (!$command->getPermissionService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to connect Google Calendar.');
        }

        $authUrl = $googleCalendarMiddlewareService->getAuthUrl(
            $providerId ?: null,
            is_string($returnUrl) ? $returnUrl : null
        );
        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved google authorization URL');
        $result->setData(
            [
                'authUrl' => filter_var($authUrl, FILTER_SANITIZE_URL)
            ]
        );

        return $result;
    }
}
