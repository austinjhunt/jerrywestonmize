<?php

/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

namespace AmeliaBooking\Application\Commands\Activation;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Common\Exceptions\AccessDeniedException;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Licence\Licence;
use AmeliaBooking\Infrastructure\Licence\LicenceConstants;
use AmeliaBooking\Infrastructure\WP\InstallActions\AutoUpdateHook;
use AmeliaBooking\Infrastructure\WP\UserRoles\SuperAdminRoleService;

/**
 * Class ValidateActivationCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Activation
 */
class ValidateActivationCommandHandler extends CommandHandler
{
    /**
     * @throws AccessDeniedException
     */
    public function handle(): CommandResult
    {
        $result = new CommandResult();

        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        if (!$this->canAccessActivationSettings($settingsService)) {
            throw new AccessDeniedException('You are not allowed to manage activation settings.');
        }

        if (Licence::getLicence() === LicenceConstants::LITE) {
            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Successfully validated activation.');
            $result->setData(['valid' => true]);

            return $result;
        }

        $response = $this->getRemoteInformation();

        if (!is_object($response) || !isset($response->valid)) {
            $result->setResult(CommandResult::RESULT_ERROR);
            $result->setMessage('Unable to validate activation. Please try again.');
            $result->setData(['valid' => null]);

            return $result;
        }

        $isValid = (bool)$response->valid;

        if ($isValid === false) {
            $settingsService->setSetting('activation', 'active', false);
            $settingsService->setSetting('activation', 'purchaseCodeStore', '');
            $settingsService->setSetting('activation', 'envatoTokenEmail', '');
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Successfully validated activation.');
        $result->setData(['valid' => $isValid]);

        return $result;
    }

    /**
     * @param SettingsService $settingsService
     *
     * @return bool
     */
    protected function canAccessActivationSettings(SettingsService $settingsService): bool
    {
        return (new SuperAdminRoleService($settingsService))->canAccessActivationSettings();
    }

    /**
     * @return bool|object
     */
    protected function getRemoteInformation()
    {
        return AutoUpdateHook::checkInfo(
            false,
            'plugin_information',
            (object) ['slug' => AMELIA_PLUGIN_SLUG]
        );
    }
}
