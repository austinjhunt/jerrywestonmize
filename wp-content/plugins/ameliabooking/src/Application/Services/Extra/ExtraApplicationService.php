<?php

namespace AmeliaBooking\Application\Services\Extra;

use AmeliaBooking\Domain\Entity\Bookable\Service\Extra;
use AmeliaBooking\Domain\Entity\Bookable\Service\Service;
use AmeliaBooking\Domain\Repository\Booking\Appointment\CustomerBookingExtraRepositoryInterface;
use AmeliaBooking\Domain\ValueObjects\Number\Integer\Id;
use AmeliaBooking\Infrastructure\Common\Exceptions\QueryExecutionException;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\ExtraRepository;
use AmeliaBooking\Infrastructure\Repository\Bookable\Service\ServiceRepository;
use Slim\Exception\ContainerValueNotFoundException;

/**
 * Class ExtraApplicationService
 *
 * @package AmeliaBooking\Application\Services\Extra
 */
class ExtraApplicationService extends AbstractExtraApplicationService
{
    /**
     * @param Service $service
     *
     * @throws ContainerValueNotFoundException
     * @throws QueryExecutionException
     */
    public function manageExtrasForServiceAdd($service)
    {
        /** @var ServiceRepository $serviceRepository */
        $serviceRepository = $this->container->get('domain.bookable.service.repository');
        /** @var ExtraRepository $extraRepository */
        $extraRepository = $this->container->get('domain.bookable.extra.repository');

        if ($service->getExtras() !== null) {
            $extras = $service->getExtras();
            foreach ($extras->getItems() as $extra) {
                /** @var Extra $extra */
                $extra->setServiceId(new Id($service->getId()->getValue()));

                if (!($extraId = $extraRepository->add($extra))) {
                    $serviceRepository->rollback();
                }

                $extra->setId(new Id($extraId));
            }
        }
    }

    /**
     * @param Service $service
     *
     * @throws ContainerValueNotFoundException
     * @throws QueryExecutionException
     */
    public function manageExtrasForServiceUpdate($service): void
    {
        /** @var ServiceRepository $serviceRepository */
        $serviceRepository = $this->container->get('domain.bookable.service.repository');
        /** @var ExtraRepository $extraRepository */
        $extraRepository = $this->container->get('domain.bookable.extra.repository');
        /** @var CustomerBookingExtraRepositoryInterface $customerBookingExtraRepository */
        $customerBookingExtraRepository = $this->container->get('domain.booking.customerBookingExtra.repository');

        $serviceId = $service->getId()->getValue();
        $existingExtras = $extraRepository->getByFieldValue('serviceId', $serviceId);

        $incomingExtras = $service->getExtras() ? $service->getExtras()->getItems() : [];
        $incomingIds = array_filter(array_map(function ($extra) {
            /** @var Extra $extra */
            return $extra->getId() ? $extra->getId()->getValue() : null;
        }, $incomingExtras));

        $existingIds = array_map(function ($extra) {
            /** @var Extra $extra */
            return $extra->getId()->getValue();
        }, $existingExtras->getItems());

        $idsToDelete = array_diff($existingIds, $incomingIds);

        foreach ($idsToDelete as $id) {
            if (
                !$customerBookingExtraRepository->deleteByEntityId($id, 'extraId')
                || !$extraRepository->delete($id)
            ) {
                $serviceRepository->rollback();
                throw new QueryExecutionException('Unable to delete extra.');
            }
        }

        if ($service->getExtras() !== null) {
            $extras = $service->getExtras();
            foreach ($extras->getItems() as $extra) {
                /** @var Extra $extra */
                $extra->setServiceId(new Id($serviceId));
                if ($extra->getId() === null) {
                    if (!($extraId = $extraRepository->add($extra))) {
                        $serviceRepository->rollback();
                        throw new QueryExecutionException('Unable to add extra.');
                    }

                    $extra->setId(new Id($extraId));
                } else {
                    if (!$extraRepository->update($extra->getId()->getValue(), $extra)) {
                        $serviceRepository->rollback();
                        throw new QueryExecutionException('Unable to update extra.');
                    }
                }
            }
        }
    }
}
