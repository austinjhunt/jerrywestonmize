<?php

namespace AmeliaBooking\Application\Commands\Mailchimp;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Services\Mailchimp\AbstractMailchimpService;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService;

class FetchAccessTokenMailchimpCommandHandler extends CommandHandler
{
    /**
     * @throws InvalidArgumentException
     * @throws QueryExecutionException
     * @throws AccessDeniedException
     */
    public function handle(FetchAccessTokenMailchimpCommand $command): CommandResult
    {
        $result = new CommandResult();

        /** @var MiddlewareConnectService $connectService */
        $connectService = $this->container->get('infrastructure.middleware.connect.service');

        // Without a signature this is the middleware reporting denied consent or a failed exchange.
        if ($command->getField('signature') === null) {
            $connectService->cancelHandoff('mailchimp', $command->getField('handoff'));

            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Failed to fetch access token');
            $result->setUrl($this->getLandingUrl());

            return $result;
        }

        $accessToken = $connectService->receiveToken(
            'mailchimp',
            $command->getField('access_token'),
            $command->getField('handoff'),
            $command->getField('signature')
        )['accessToken'];

        $this->checkMandatoryFields($command);

        /** @var AbstractMailchimpService $mailchimpService */
        $mailchimpService = $this->container->get('infrastructure.mailchimp.service');

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $mailchimpSettings = $settingsService->getCategorySettings('mailchimp');
        $mailchimpSettings['accessToken'] = $accessToken;
        $mailchimpSettings['server'] = $mailchimpService->getMetadataServerName($accessToken);
        $settingsService->setCategorySettings('mailchimp', $mailchimpSettings);

        $lists = $mailchimpService->getLists();

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully fetched access token');
        $result->setData(
            [
                'lists' => $lists
            ]
        );

        $result->setUrl($this->getLandingUrl());

        return $result;
    }

    /**
     * Where the admin lands after the connect flow.
     */
    private function getLandingUrl(): string
    {
        return PageSlugService::url(
            'wpamelia-features-integrations',
            '/integrations/mailchimp'
        );
    }
}
