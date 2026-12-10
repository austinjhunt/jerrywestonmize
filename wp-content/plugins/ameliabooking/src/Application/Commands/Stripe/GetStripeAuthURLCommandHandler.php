<?php

namespace AmeliaBooking\Application\Commands\Stripe;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\PaymentConnectLivemode;
use AmeliaBooking\Infrastructure\Services\Payment\StripeService;

/**
 * Class GetStripeAuthURLCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Stripe
 */
class GetStripeAuthURLCommandHandler extends CommandHandler
{
    /**
     * @param GetStripeAuthURLCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(GetStripeAuthURLCommand $command): CommandResult
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to write settings.');
        }

        $result = new CommandResult();

        /** @var StripeService $stripeService */
        $stripeService = $this->container->get('infrastructure.payment.stripe.service');

        $authUrl = $stripeService->getAuthUrl(
            PaymentConnectLivemode::parseTestModeFromRequestField($command->getField('testMode'))
        );

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully retrieved stripe authorization URL');
        $result->setData(
            [
                'authUrl' => filter_var($authUrl, FILTER_SANITIZE_URL)
            ]
        );

        return $result;
    }
}
