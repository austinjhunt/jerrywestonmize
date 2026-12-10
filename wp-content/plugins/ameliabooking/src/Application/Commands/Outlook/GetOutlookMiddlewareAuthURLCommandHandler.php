<?php

namespace AmeliaBooking\Application\Commands\Outlook;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Common\Exceptions\AuthorizationException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Outlook\AbstractOutlookCalendarMiddlewareService;

class GetOutlookMiddlewareAuthURLCommandHandler extends CommandHandler
{
    /**
     * @throws AccessDeniedException
     * @throws AuthorizationException
     */
    public function handle(GetOutlookMiddlewareAuthURLCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var AbstractOutlookCalendarMiddlewareService $outlookCalendarMiddlewareService */
        $outlookCalendarMiddlewareService = $this->container->get('infrastructure.outlook.calendar.middleware.service');

        $providerId = (int)$command->getField('id');
        $returnUrl = $command->getField('redirectUri');

        // The connect link carries the only proof the token callback accepts, so only someone allowed to
        // connect this calendar may get one.
        if ($providerId) {
            $command->authorizeProviderWritePermission($providerId);
        } elseif (!$command->getPermissionService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to connect Outlook Calendar.');
        }

        $authUrl = $outlookCalendarMiddlewareService->getAuthUrl(
            $providerId ?: null,
            is_string($returnUrl) ? $returnUrl : null
        );
        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved outlook authorization URL');
        $result->setData(
            [
                'authUrl' => filter_var($authUrl, FILTER_SANITIZE_URL)
            ]
        );

        return $result;
    }
}
