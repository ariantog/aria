<?php

namespace App\Services\Shopee;

/**
 * Builds logistics ship_order JSON from get_shipping_parameter response (pickup / dropoff branch).
 */
class ShopeeShipOrderPayloadBuilder
{
    public function __construct(
        private ShopeeShipOrderPickupAddressResolver $pickupAddressResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters  Decoded get_shipping_parameter body
     * @return array<string, mixed>|null
     */
    public function fromShippingParameter(
        string $orderSn,
        ?string $packageNumber,
        array $parameters,
        ?int $shopId = null,
        ?ShopeeShipOrderPickupHints $pickupHints = null,
    ): ?array {
        $response = $parameters['response'] ?? [];
        if (! is_array($response)) {
            return null;
        }

        $infoNeeded = $response['info_needed'] ?? [];
        if (! is_array($infoNeeded)) {
            return null;
        }

        $body = ['order_sn' => $orderSn];
        if ($packageNumber !== null && $packageNumber !== '') {
            $body['package_number'] = $packageNumber;
        }

        $pickupFields = $infoNeeded['pickup'] ?? null;
        if (is_array($pickupFields) && $pickupFields !== []) {
            $pickup = $response['pickup'] ?? [];
            if (! is_array($pickup)) {
                return null;
            }
            $addressList = $pickup['address_list'] ?? [];
            if (! is_array($addressList) || $addressList === []) {
                return null;
            }

            $address = $shopId !== null && $shopId > 0
                ? $this->pickupAddressResolver->selectPickupAddress($shopId, $addressList, $pickupHints)
                : ($addressList[0] ?? null);

            if (! is_array($address)) {
                return null;
            }

            $addressId = $address['address_id'] ?? null;
            $pickupTimeId = null;
            $timeSlots = $address['time_slot_list'] ?? [];
            if (is_array($timeSlots) && $timeSlots !== [] && is_array($timeSlots[0])) {
                $pickupTimeId = $timeSlots[0]['pickup_time_id'] ?? null;
            }
            if ($addressId === null || $pickupTimeId === null) {
                return null;
            }

            $body['pickup'] = [
                'address_id' => (int) $addressId,
                'pickup_time_id' => (string) $pickupTimeId,
            ];

            return $body;
        }

        if (array_key_exists('dropoff', $infoNeeded)) {
            $dropoff = new \stdClass;
            $dropoffFields = $infoNeeded['dropoff'];
            if (is_array($dropoffFields) && in_array('branch_id', $dropoffFields, true)) {
                $branches = $response['dropoff']['branch_list'] ?? [];
                if (is_array($branches) && $branches !== [] && is_array($branches[0])) {
                    $branchId = $branches[0]['branch_id'] ?? null;
                    if ($branchId !== null) {
                        $dropoff = ['branch_id' => (int) $branchId];
                    }
                }
            }

            $body['dropoff'] = $dropoff;

            return $body;
        }

        return null;
    }
}