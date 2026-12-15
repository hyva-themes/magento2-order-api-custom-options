<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Integration;

use Magento\Authorization\Model\CompositeUserContext;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Api\Data\ShippingInformationInterfaceFactory;
use Magento\Checkout\Api\PaymentInformationManagementInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Area;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Quote\Api\CartItemRepositoryInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use Magento\Quote\Api\ChangeQuoteControlInterface;
use Magento\Quote\Api\Data\AddressInterfaceFactory;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Quote\Model\ChangeQuoteControl;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The checkout of a storefront request: the proof customer's cart, made as that customer, with the buy requests
 * the product page's form posts, placed through Magento's own checkout calls.
 *
 * Used by storefront-checkout.php, which runs in the frontend area so the storefront's own classes read the
 * form. Needs no PHPUnit.
 */
class StorefrontCheckout
{
    public const RESULT = 'STOREFRONT_CHECKOUT ';

    /**
     * Takes the object manager of the frontend area.
     *
     * @param ObjectManagerInterface $objectManager
     */
    public function __construct(
        private readonly ObjectManagerInterface $objectManager,
    ) {
    }

    /**
     * Places an order whose lines are added through the cart item repository, as POST /V1/carts/mine/items does.
     *
     * The headless storefront's checkout: the way a photo reaches a cart through Magento's Web API (file_info),
     * then Magento's own place order. Run in the process's own area; the REST area is the Web API's.
     *
     * @param int $storeId
     * @param int $customerId
     * @param array $cartItems each as the webapi takes a cart item: sku, qty, product_option
     * @return int the order id
     */
    public function placeThroughCartApi(int $storeId, int $customerId, array $cartItems): int
    {
        $lines = array_map(static fn (array $item): array => [0, ['cart_item' => $item]], $cartItems);
        $store = $this->objectManager->get(StoreManagerInterface::class);
        $before = (int) $store->getStore()->getId();
        $store->setCurrentStore($storeId);
        try {
            return $this->asCustomer(
                $customerId,
                fn (): int => $this->placeAtCheckout($lines, $storeId, $customerId),
            );
        } finally {
            $store->setCurrentStore($before);
        }
    }

    /**
     * Places the order in the store view's frontend environment, as the customer.
     *
     * @param int $storeId
     * @param int $customerId
     * @param array $lines product id and buy request per line
     * @return int the order id
     */
    public function place(int $storeId, int $customerId, array $lines): int
    {
        $emulation = $this->objectManager->create(Emulation::class);
        $emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return $this->asCustomer(
                $customerId,
                fn (): int => $this->placeAtCheckout($lines, $storeId, $customerId),
            );
        } finally {
            $emulation->stopEnvironmentEmulation();
        }
    }

    /**
     * Places the customer's cart: the lines, the default addresses, flat rate and Check / Money order.
     *
     * @param array $lines
     * @param int $storeId
     * @param int $customerId
     * @return int
     */
    private function placeAtCheckout(array $lines, int $storeId, int $customerId): int
    {
        $quotes = $this->objectManager->get(CartRepositoryInterface::class);
        try {
            $open = $quotes->getActiveForCustomer($customerId);
            $open->setIsActive(false);
            $quotes->save($open);
        } catch (NoSuchEntityException) {
            // no cart open
        }
        $customer = $this->objectManager->get(CustomerRepositoryInterface::class)->getById($customerId);
        $store = $this->objectManager->get(StoreManagerInterface::class)->getStore($storeId);
        $quote = $this->objectManager->get(QuoteFactory::class)->create();
        $quote->setStore($store);
        $quote->setStoreId($storeId);
        $quote->setIsActive(true);
        $quote->assignCustomer($customer);
        $quote->setCustomerIsGuest(0);
        $quotes->save($quote);
        $cartId = (int) $quote->getId();
        $quote = $quotes->get($cartId);
        $products = $this->objectManager->get(ProductRepositoryInterface::class);
        foreach ($lines as [$productId, $buyRequest]) {
            $products->cleanCache();
            if (isset($buyRequest['cart_item'])) {
                // The headless storefront's way: POST /V1/carts/mine/items, as the webapi hands the item over.
                $item = $this->objectManager->get(ServiceInputProcessor::class)->convertValue(
                    ['quote_id' => (string) $quote->getId()] + $buyRequest['cart_item'],
                    CartItemInterface::class,
                );
                $this->objectManager->get(CartItemRepositoryInterface::class)->save($item);
                $quote = $quotes->get((int) $quote->getId());
                continue;
            }
            $added = $quote->addProduct(
                $products->getById($productId, false, $storeId, true),
                new DataObject($buyRequest),
            );
            if (is_string($added)) {
                throw new LocalizedException(__('the cart refused product %1: %2', $productId, $added));
            }
        }
        $quotes->save($quote);
        $addresses = $this->objectManager->get(AddressRepositoryInterface::class);
        $factory = $this->objectManager->get(AddressInterfaceFactory::class);
        $shipping = $factory->create();
        $shipping->importCustomerAddressData($addresses->getById((int) $customer->getDefaultShipping()));
        $billing = $factory->create();
        $billing->importCustomerAddressData($addresses->getById((int) $customer->getDefaultBilling()));
        $information = $this->objectManager->get(ShippingInformationInterfaceFactory::class)->create();
        $information->setShippingAddress($shipping)->setBillingAddress($billing)
            ->setShippingCarrierCode('flatrate')->setShippingMethodCode('flatrate');
        $this->objectManager->get(ShippingInformationManagementInterface::class)
            ->saveAddressInformation($cartId, $information);
        $payment = $this->objectManager->get(PaymentInterfaceFactory::class)->create();
        $payment->setMethod('checkmo');
        return (int) $this->objectManager->get(PaymentInformationManagementInterface::class)
            ->savePaymentInformationAndPlaceOrder($cartId, $payment, $billing);
    }

    /**
     * Runs a call as the customer, as a storefront request of a signed-in customer has it.
     *
     * The shared user context answers for the customer, and so does the cart's change control when it holds
     * a context of its own. Both are put back after the call.
     *
     * @param int $customerId
     * @param callable $call
     * @return mixed
     */
    private function asCustomer(int $customerId, callable $call): mixed
    {
        $context = new class ($customerId) implements UserContextInterface {
            /**
             * Holds the customer id.
             *
             * @param int $id
             */
            public function __construct(private readonly int $id)
            {
            }

            /**
             * The customer id.
             *
             * @return int
             */
            public function getUserId()
            {
                return $this->id;
            }

            /**
             * A customer.
             *
             * @return int
             */
            public function getUserType()
            {
                return self::USER_TYPE_CUSTOMER;
            }
        };
        $undo = [];
        $composite = $this->objectManager->get(UserContextInterface::class);
        if ($composite instanceof CompositeUserContext) {
            $chosen = new \ReflectionProperty(CompositeUserContext::class, 'chosenUserContext');
            $was = $chosen->getValue($composite);
            $chosen->setValue($composite, $context);
            $undo[] = static fn () => $chosen->setValue($composite, $was);
        }
        $control = $this->objectManager->get(ChangeQuoteControlInterface::class);
        if ($control instanceof ChangeQuoteControl) {
            $held = new \ReflectionProperty(ChangeQuoteControl::class, 'userContext');
            $wasHeld = $held->getValue($control);
            if ($wasHeld !== $composite || !$composite instanceof CompositeUserContext) {
                $held->setValue($control, $context);
                $undo[] = static fn () => $held->setValue($control, $wasHeld);
            }
        }
        try {
            return $call();
        } finally {
            foreach (array_reverse($undo) as $step) {
                $step();
            }
        }
    }
}
