<?php

namespace AmeliaBooking\Application\Controller\Stripe;

use AmeliaBooking\Application\Commands\Stripe\GetStripeAuthURLCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class GetStripeAuthURLController
 *
 * @package AmeliaBooking\Application\Controller\Stripe
 */
class GetStripeAuthURLController extends Controller
{
    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return GetStripeAuthURLCommand
     */
    protected function instantiateCommand(Request $request, $args): GetStripeAuthURLCommand
    {
        $command     = new GetStripeAuthURLCommand($args);
        $queryParams = (array)$request->getQueryParams();

        if (array_key_exists('testMode', $queryParams)) {
            $command->setField('testMode', $queryParams['testMode']);
        }

        $this->setCommandFields($command, $request->getParsedBody());

        return $command;
    }
}
