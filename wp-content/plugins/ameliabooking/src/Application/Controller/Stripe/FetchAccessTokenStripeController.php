<?php

namespace AmeliaBooking\Application\Controller\Stripe;

use AmeliaBooking\Application\Commands\Stripe\FetchAccessTokenStripeCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

/**
 * Class FetchAccessTokenStripeController
 *
 * @package AmeliaBooking\Application\Controller\Stripe
 */
class FetchAccessTokenStripeController extends Controller
{
    /**
     * @var string[]
     */
    public $allowedFields = [
        'access_token',
        'handoff',
        'signature',
    ];

    /**
     * @param Request              $request
     * @param array<string, mixed> $args
     *
     * @return FetchAccessTokenStripeCommand
     * @throws RuntimeException
     */
    protected function instantiateCommand(Request $request, $args): FetchAccessTokenStripeCommand
    {
        $command = new FetchAccessTokenStripeCommand($args);

        $this->setMiddlewareHandoffFields($command, $request);

        return $command;
    }
}
