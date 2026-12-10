<?php

namespace AmeliaBooking\Application\Controller\Google;

use AmeliaBooking\Application\Commands\Google\FetchGoogleMiddlewareAccessTokenCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class FetchGoogleMiddlewareAccessTokenController extends Controller
{
    /**
     * Fields of the middleware's signed POST
     *
     * @var array
     */
    public $allowedFields = [
        'access_token',
        'handoff',
        'signature',
    ];

    /**
     * Instantiates the Fetch Google Calendar Access Token command to hand it over to the Command Handler
     *
     * @param Request $request
     * @param         $args
     *
     * @return FetchGoogleMiddlewareAccessTokenCommand
     */
    protected function instantiateCommand(Request $request, $args): FetchGoogleMiddlewareAccessTokenCommand
    {
        $command = new FetchGoogleMiddlewareAccessTokenCommand($args);

        $this->setMiddlewareHandoffFields($command, $request);

        return $command;
    }
}
