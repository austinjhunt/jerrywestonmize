<?php

namespace AmeliaBooking\Application\Commands\Mailchimp;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Mailchimp\AbstractMailchimpService;
use Interop\Container\Exception\ContainerException;

/**
 * Class GetMailchimpAuthURLCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Mailchimp
 */
class GetMailchimpAuthURLCommandHandler extends CommandHandler
{
    /**
     * @param GetMailchimpAuthURLCommand $command
     *
     * @return CommandResult
     * @throws ContainerException
     * @throws AccessDeniedException
     */
    public function handle(GetMailchimpAuthURLCommand $command): CommandResult
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to write settings.');
        }

        $result = new CommandResult();

        /** @var AbstractMailchimpService $mailchimpService */
        $mailchimpService = $this->container->get('infrastructure.mailchimp.service');

        $authUrl = $mailchimpService->createAuthUrl();

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved mailchimp authorization URL');
        $result->setData(
            [
            'authUrl' => filter_var($authUrl, FILTER_SANITIZE_URL)
            ]
        );

        return $result;
    }
}
