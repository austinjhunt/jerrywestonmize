<?php

namespace AmeliaBooking\Application\Commands\Stripe;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Infrastructure\Services\Middleware\MiddlewareConnectService;
use AmeliaBooking\Infrastructure\Services\Payment\StripeService;
use AmeliaBooking\Infrastructure\WP\WPMenu\PageSlugService;

/**
 * Class FetchAccessTokenStripeCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Stripe
 */
class FetchAccessTokenStripeCommandHandler extends CommandHandler
{
    /**
     * @param FetchAccessTokenStripeCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(FetchAccessTokenStripeCommand $command): CommandResult
    {
        /** @var MiddlewareConnectService $connectService */
        $connectService = $this->container->get('infrastructure.middleware.connect.service');

        if ($command->getField('signature') === null) {
            $connectService->cancelHandoff('stripe', $command->getField('handoff'));

            return $this->getResult(false);
        }

        $handoff = $connectService->receiveToken(
            'stripe',
            $command->getField('access_token'),
            $command->getField('handoff'),
            $command->getField('signature')
        );

        /** @var StripeService $stripeService */
        $stripeService = $this->container->get('infrastructure.payment.stripe.service');

        $token = json_decode($handoff['accessToken'], true);

        return $this->getResult(
            $stripeService->connect(is_array($token) ? $token : null, ($handoff['options']['test_mode'] ?? null) === '1')
        );
    }

    private function getResult(bool $connected): CommandResult
    {
        $result = new CommandResult();

        if (!$connected) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('There has been an error retrieving the access token');
            $result->setUrl(PageSlugService::url('wpamelia-settings', '/payment?stripe=1', ['stripe_error' => '1']));

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully fetched access token');
        $result->setUrl(PageSlugService::url('wpamelia-settings', '/payment?stripe=1'));

        return $result;
    }
}
