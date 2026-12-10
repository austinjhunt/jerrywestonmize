<?php

namespace AmeliaBooking\Application\Controller\Stripe;

use AmeliaBooking\Application\Commands\Stripe\DisconnectFromStripeAccountDirectlyCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class DisconnectFromStripeAccountDirectlyController
 *
 * @package AmeliaBooking\Application\Controller\Stripe
 */
class DisconnectFromStripeAccountDirectlyController extends Controller
{
    /**
     * @var string[]
     */
    public $allowedFields = [
        'data'
    ];

    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return DisconnectFromStripeAccountDirectlyCommand
     */
    protected function instantiateCommand(Request $request, $args): DisconnectFromStripeAccountDirectlyCommand
    {
        $command     = new DisconnectFromStripeAccountDirectlyCommand($args);
        $requestBody = $request->getParsedBody();
        $this->setCommandFields($command, $requestBody);
        $command->setToken($request);

        return $command;
    }
}
