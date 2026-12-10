<?php

namespace AmeliaBooking\Application\Controller\Mailchimp;

use AmeliaBooking\Application\Commands\Mailchimp\FetchAccessTokenMailchimpCommand;
use AmeliaBooking\Application\Controller\Controller;
use RuntimeException;
use AmeliaVendor\Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Class FetchAccessTokenMailchimpController
 *
 * @package AmeliaBooking\Application\Controller\Mailchimp
 */
class FetchAccessTokenMailchimpController extends Controller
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
     * Instantiates the FetchAccessTokenMailchimpCommand to hand it over to the Command Handler
     *
     * @param Request $request
     * @param         $args
     *
     * @return FetchAccessTokenMailchimpCommand
     * @throws RuntimeException
     */
    protected function instantiateCommand(Request $request, $args): FetchAccessTokenMailchimpCommand
    {
        $command = new FetchAccessTokenMailchimpCommand($args);

        $this->setMiddlewareHandoffFields($command, $request);

        return $command;
    }
}
