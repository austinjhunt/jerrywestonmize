<?php

namespace AmeliaBooking\Application\Controller\Outlook;

use AmeliaBooking\Application\Commands\Outlook\FetchOutlookMiddlewareAccessTokenCommand;
use AmeliaBooking\Application\Controller\Controller;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

class FetchOutlookMiddlewareAccessTokenController extends Controller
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
     *
     * @param Request $request
     * @param         $args
     *
     * @return FetchOutlookMiddlewareAccessTokenCommand
     */
    protected function instantiateCommand(Request $request, $args): FetchOutlookMiddlewareAccessTokenCommand
    {
        $command = new FetchOutlookMiddlewareAccessTokenCommand($args);

        $this->setMiddlewareHandoffFields($command, $request);

        return $command;
    }
}
