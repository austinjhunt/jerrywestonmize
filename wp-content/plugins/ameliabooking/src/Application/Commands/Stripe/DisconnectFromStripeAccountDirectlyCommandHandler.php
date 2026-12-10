<?php

namespace AmeliaBooking\Application\Commands\Stripe;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Infrastructure\Services\Payment\PaymentConnectMiddlewareService;
use AmeliaBooking\Infrastructure\Services\Payment\StripeService;

/**
 * Class DisconnectFromStripeAccountDirectlyCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Stripe
 */
class DisconnectFromStripeAccountDirectlyCommandHandler extends CommandHandler
{
    /**
     * @param DisconnectFromStripeAccountDirectlyCommand $command
     *
     * @return CommandResult
     * @throws AccessDeniedException
     */
    public function handle(DisconnectFromStripeAccountDirectlyCommand $command): CommandResult
    {
        if (!$this->getContainer()->getPermissionsService()->currentUserCanWrite(Entities::SETTINGS)) {
            throw new AccessDeniedException('You are not allowed to write settings.');
        }

        /** @var StripeService $stripeService */
        $stripeService = $this->container->get('infrastructure.payment.stripe.service');

        $result = new CommandResult();

        $disconnected = $stripeService->disconnectAccount();

        if ($disconnected === PaymentConnectMiddlewareService::FAILED) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Unable to disconnect from Stripe account.');
            $result->setData(['success' => false]);

            return $result;
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully logged out of Stripe account');
        $result->setData(
            [
                'success'  => true,
                'notBound' => $disconnected === PaymentConnectMiddlewareService::NOT_BOUND,
            ]
        );

        return $result;
    }
}
