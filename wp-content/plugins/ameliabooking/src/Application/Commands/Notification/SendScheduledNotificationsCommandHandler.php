<?php

namespace AmeliaBooking\Application\Commands\Notification;

use AmeliaBooking\Application\Commands\CommandHandler;
use AmeliaBooking\Application\Commands\CommandResult;
use AmeliaBooking\Application\Services\Mobile\PushNotificationService;
use AmeliaBooking\Application\Services\Notification\EmailNotificationService;
use AmeliaBooking\Application\Services\Notification\SMSNotificationService;
use AmeliaBooking\Application\Services\Notification\AbstractWhatsAppNotificationService;
use AmeliaBooking\Domain\Entity\Entities;
use AmeliaBooking\Domain\Services\Settings\SettingsService;
use AmeliaBooking\Infrastructure\Repository\Calendar\CalendarSyncLockRepository;

/**
 * Class SendScheduledNotificationsCommandHandler
 *
 * @package AmeliaBooking\Application\Commands\Notification
 */
class SendScheduledNotificationsCommandHandler extends CommandHandler
{
    /**
     * WP-Cron, a server crontab and API clients can all start a run, sometimes within the same second.
     * Rows being sent are saved with sent = 0 and the skip queries only treat NULL or 1 as sent, so two
     * overlapping runs both send the same reminder.
     */
    private const LOCK_KEY = 'scheduled-notifications';

    /**
     * @return CommandResult
     * @throws \AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException
     * @throws \AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException
     * @throws \AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException
     * @throws \Exception
     */
    public function handle(): CommandResult
    {
        $result = new CommandResult();

        // The lock repository is not calendar specific: it wraps the database's advisory locks, which are
        // released when the connection closes, so a run that dies never leaves the next one locked out.
        /** @var CalendarSyncLockRepository $lockRepository */
        $lockRepository = $this->container->get('domain.calendar.sync.lock.repository');

        $lock = $lockRepository->acquire(self::LOCK_KEY, 0);

        // Another run is sending right now and will cover everything that is due. When locking is not
        // available at all, send anyway: a possible duplicate is better than no reminders.
        if ($lock === CalendarSyncLockRepository::RESULT_CONTENDED) {
            $result->setResult(CommandResult::RESULT_SUCCESS);
            $result->setMessage('Scheduled notifications are already being sent');

            return $result;
        }

        try {
            $this->sendScheduledNotifications();
        } finally {
            if ($lock === CalendarSyncLockRepository::RESULT_ACQUIRED) {
                $lockRepository->release(self::LOCK_KEY);
            }
        }

        $result->setResult(CommandResult::RESULT_SUCCESS);
        $result->setMessage('Scheduled email notifications successfully sent');

        return $result;
    }

    /**
     * @return void
     * @throws \AmeliaBooking\Domain\Common\Exceptions\InvalidArgumentException
     * @throws \AmeliaBooking\Infrastructure\Common\Exceptions\NotFoundException
     * @throws \AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException
     * @throws \Exception
     */
    private function sendScheduledNotifications(): void
    {
        /** @var EmailNotificationService $notificationService */
        $notificationService = $this->getContainer()->get('application.emailNotification.service');
        /** @var SMSNotificationService $smsNotificationService */
        $smsNotificationService = $this->getContainer()->get('application.smsNotification.service');
        /** @var AbstractWhatsAppNotificationService $whatsAppNotificationService */
        $whatsAppNotificationService = $this->getContainer()->get('application.whatsAppNotification.service');
        /** @var PushNotificationService $pushNotificationService */
        $pushNotificationService = $this->getContainer()->get('application.mobile.pushNotification.service');
        /** @var SettingsService $settingsService */
        $settingsService = $this->container->get('domain.settings.service');

        $notificationService->setSend(false);

        do_action('amelia_before_send_scheduled_notifications');

        $notificationService->sendNextDayReminderNotifications(Entities::APPOINTMENT);
        $notificationService->sendNextDayReminderNotifications(Entities::EVENT);
        $notificationService->sendScheduledNotifications(Entities::APPOINTMENT);
        $notificationService->sendScheduledNotifications(Entities::EVENT);
        $notificationService->sendBirthdayGreetingNotifications();

        if ($settingsService->getSetting('notifications', 'smsSignedIn') === true) {
            $smsNotificationService->sendNextDayReminderNotifications(Entities::APPOINTMENT);
            $smsNotificationService->sendNextDayReminderNotifications(Entities::EVENT);
            $smsNotificationService->sendScheduledNotifications(Entities::APPOINTMENT);
            $smsNotificationService->sendScheduledNotifications(Entities::EVENT);
            $smsNotificationService->sendBirthdayGreetingNotifications();
        }

        if ($whatsAppNotificationService->checkRequiredFields()) {
            $whatsAppNotificationService->sendNextDayReminderNotifications(Entities::APPOINTMENT);
            $whatsAppNotificationService->sendNextDayReminderNotifications(Entities::EVENT);
            $whatsAppNotificationService->sendScheduledNotifications(Entities::APPOINTMENT);
            $whatsAppNotificationService->sendScheduledNotifications(Entities::EVENT);
            $whatsAppNotificationService->sendBirthdayGreetingNotifications();
        }

        $smsNotificationService->sendPreparedNotifications();
        $notificationService->sendPreparedNotifications();

        $pushNotificationService->sendScheduledReminders();

        do_action('amelia_after_send_scheduled_notifications');
    }
}
