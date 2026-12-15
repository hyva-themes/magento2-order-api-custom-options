<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiCustomOptions\Test\Integration;

use Magento\Bundle\Api\Data\LinkInterface;
use Magento\Bundle\Api\Data\OptionInterface as BundleOptionInterface;
use Magento\Bundle\Api\ProductOptionRepositoryInterface as BundleOptionRepository;
use Magento\Catalog\Api\Data\ProductCustomOptionInterface;
use Magento\Catalog\Api\Data\ProductCustomOptionValuesInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductCustomOptionRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\ConfigurableProduct\Helper\Product\Options\Factory as ConfigurableOptionsFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Authorization\Model\CompositeUserContext;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Model\Indexer\Product\Price\Processor as PriceIndexProcessor;
use Magento\CatalogInventory\Model\Indexer\Stock\Processor as StockIndexProcessor;
use Magento\Checkout\Api\Data\ShippingInformationInterfaceFactory;
use Magento\Checkout\Api\PaymentInformationManagementInterface;
use Magento\Checkout\Api\ShippingInformationManagementInterface;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterface as CustomerAddressInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Registry;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsDeleteInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryIndexer\Indexer\SourceItem\SourceItemIndexer;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\ChangeQuoteControlInterface;
use Magento\Quote\Api\Data\AddressInterfaceFactory;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Quote\Model\ChangeQuoteControl;
use Magento\Quote\Model\QuoteFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\ItemRepository;
use Magento\Sales\Model\OrderRepository;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A live store with the module installed, products of the tests' own with custom options, and two ways to sell
 * them: Magento's checkout, and the order API.
 *
 * The checkout order is the proof customer's cart, made as that customer and placed through checkout's own
 * calls, run as a storefront request of the store view runs: in its frontend environment, with its locale. The
 * products are enabled, in stock at the source the website's stock sells from, and indexed. The posted order
 * starts as the array a REST client posts and goes through Magento's own request deserialization
 * (ServiceInputProcessor) and the order repository's save, with this module's plugin in place. The posted row
 * copies every field the order API takes from the checkout's row and names the options as the checkout's row
 * stored them, so what still differs is what the order API and this module leave different.
 *
 * Between steps the repositories forget what they loaded, as a new request would. One process in the REST area:
 * no HTTP call and no token. The products are deleted after the class; the orders stay, under
 * custom-options-proof@example.com. Configuration a case changes is put back after it.
 */
abstract class CustomOptionsStoreCase extends TestCase
{
    protected const EMAIL = 'custom-options-proof@example.com';

    /**
     * Columns of sales_order_item that differ between a checkout row and a posted row of the same sale, and why.
     * Every other column the order API takes has to be equal.
     */
    protected const EXPECTED_COLUMN_DIFFERENCES = [
        'item_id' => 'another row',
        'order_id' => 'another order',
        'quote_item_id' => 'an order placed through the order API has no cart',
        'created_at' => 'written when the row is saved',
        'updated_at' => 'written when the row is saved',
        'product_options' => 'compared decoded, key by key',
    ];

    /**
     * Keys of the decoded product_options.info_buyRequest the checkout writes and the order API does not, and why.
     */
    protected const EXPECTED_BUY_REQUEST_DIFFERENCES = [
        'uenc' => 'the storefront form\'s return address',
        'product' => 'the storefront form\'s product field',
        'item' => 'the storefront form\'s item field',
        'related_product' => 'the storefront form\'s related products field',
        'selected_configurable_option' => 'the storefront form\'s configurable field',
        'super_attribute' => 'a configurable sold as its child has no configurable attributes in the post',
        'options' => 'a list option is an array at checkout and the string the client posted through the order API;'
            . ' a date or time is the storefront\'s input at checkout and the stored value through the order API',
        'qty' => 'a number at checkout and the ordered quantity Magento rebuilds through the order API',
        'giftcard_amount' => 'Adobe Commerce\'s gift card module writes it at checkout only',
        'giftcard_message' => 'Adobe Commerce\'s gift card module writes it at checkout only',
    ];

    /**
     * The store's object manager, from the bootstrap.
     *
     * @var ObjectManagerInterface
     */
    protected static ObjectManagerInterface $objectManager;

    /** @var string[] skus of the products the class made */
    protected static array $madeSkus = [];

    /**
     * Makes the class's skus unique.
     *
     * @var string
     */
    protected static string $stamp = '';

    /** @var array<int, array{0: string, 1: string, 2: int, 3: ?string}> path, scope, scope id, value before */
    protected array $configBefore = [];

    /** @var string[] what a case found different from what it expected */
    protected array $differences = [];

    /**
     * Takes the store's object manager from the bootstrap.
     *
     * @param ObjectManagerInterface $objectManager
     */
    public static function boot(ObjectManagerInterface $objectManager): void
    {
        self::$objectManager = $objectManager;
    }

    /**
     * Stamps the class's products.
     */
    public static function setUpBeforeClass(): void
    {
        self::$stamp = date('YmdHis') . random_int(100, 999);
    }

    /**
     * Deletes the class's products.
     */
    public static function tearDownAfterClass(): void
    {
        $registry = self::$objectManager->get(Registry::class);
        $wasSecure = $registry->registry('isSecureArea');
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        try {
            $products = self::$objectManager->get(ProductRepositoryInterface::class);
            foreach (array_reverse(self::$madeSkus) as $sku) {
                try {
                    $products->deleteById($sku);
                } catch (\Throwable) {
                    // already gone: a case deleted it
                }
                self::forgetInventoryRows($sku);
            }
        } finally {
            $registry->unregister('isSecureArea');
            if ($wasSecure !== null) {
                $registry->register('isSecureArea', $wasSecure);
            }
            self::$madeSkus = [];
        }
    }

    /**
     * Starts a case.
     */
    protected function setUp(): void
    {
        $this->differences = [];
        $this->configBefore = [];
        $this->setConfig('carriers/flatrate/active', '1');
        $this->setConfig('payment/checkmo/active', '1');
        $this->forgetLoadedOrders();
    }

    /**
     * Ends a case.
     */
    protected function tearDown(): void
    {
        $this->restoreConfig();
        $this->forgetLoadedOrders();
    }

    // ---- the catalog: products of the tests' own

    /**
     * Makes a simple product with custom options.
     *
     * A simple product with custom options. Each option: title, type, price, price_type, max, sku, values
     * (title, price, price_type, sku). Stock is not managed, so the checkout never runs short.
     *
     * @param string $name
     * @param array $options
     * @param string $type
     * @param float $price
     * @return array
     */
    protected function simpleWithOptions(
        string $name,
        array $options,
        string $type = 'simple',
        float $price = 100.0,
    ): array {
        $sku = 'proof-co-' . strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)) . '-' . self::$stamp;
        $id = $this->inAdminStore(function () use ($sku, $name, $options, $type, $price): int {
            $product = self::$objectManager->create(ProductInterface::class);
            $product->setTypeId($type)->setAttributeSetId($this->attributeSetId())->setSku($sku)->setName($name)
                ->setPrice($price)->setStatus(1)->setVisibility(4)->setWebsiteIds([$this->websiteId()]);
            $product->setData('url_key', $sku);
            $product->setCustomAttribute('tax_class_id', 2);
            if ($type === 'simple') {
                $product->setWeight(1);
            }
            $product->setStockData([
                'use_config_manage_stock' => 1,
                'manage_stock' => 1,
                'is_in_stock' => 1,
                'qty' => 100,
            ]);
            if ($options !== []) {
                $product->setOptions($this->optionObjects($sku, $options));
                $product->setCanSaveCustomOptions(true);
            }
            return (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
        });
        self::$madeSkus[] = $sku;
        $this->enable([$id]);
        $this->stockAtTheSalesSource($sku);
        $this->reindex([$id], [$sku], false);
        return ['sku' => $sku, 'id' => $id, 'name' => $name];
    }

    /**
     * A bundle with one selection per component, a fixed or dynamic sku, and custom options added after.
     *
     * @param string $name
     * @param bool $dynamicSku
     * @param array $components
     * @param array $options
     * @return array
     */
    protected function bundleWithOptions(string $name, bool $dynamicSku, array $components, array $options): array
    {
        $sku = 'proof-co-' . strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)) . '-' . self::$stamp;
        $id = $this->inAdminStore(function () use ($sku, $name, $components): int {
            $product = self::$objectManager->create(ProductInterface::class);
            $product->setTypeId('bundle')->setAttributeSetId($this->attributeSetId())->setSku($sku)->setName($name)
                ->setStatus(1)->setVisibility(4)->setWebsiteIds([$this->websiteId()]);
            $product->setData('url_key', $sku);
            $product->setCustomAttribute('tax_class_id', 2);
            $product->setData('price_type', 1);
            $product->setData('sku_type', 1);
            $product->setData('weight_type', 1);
            $product->setData('price_view', 0);
            $product->setData('shipment_type', 0);
            $product->setPrice(70.0);
            $product->setWeight(1);
            $product->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
            $bundleOptions = [];
            foreach (array_values($components) as $position => $component) {
                $link = self::$objectManager->create(LinkInterface::class);
                $link->setSku($component['sku'])->setQty(1.0)->setCanChangeQuantity(0)->setIsDefault(true)
                    ->setPosition($position + 1)->setPrice(0.0)->setPriceType(0);
                $option = self::$objectManager->create(BundleOptionInterface::class);
                $option->setTitle($component['name'])->setType('select')->setRequired(true)
                    ->setPosition($position + 1)->setSku($sku)->setProductLinks([$link]);
                $bundleOptions[] = $option;
            }
            $extension = $product->getExtensionAttributes();
            $extension->setBundleProductOptions($bundleOptions);
            $product->setExtensionAttributes($extension);
            return (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
        });
        self::$madeSkus[] = $sku;
        if ($dynamicSku) {
            self::$objectManager->get(ProductAction::class)->updateAttributes([$id], ['sku_type' => 0], 0);
        }
        foreach ($this->optionObjects($sku, $options) as $option) {
            $this->inAdminStore(
                static fn () => self::$objectManager->get(ProductCustomOptionRepositoryInterface::class)->save($option),
            );
        }
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
        $this->enable([$id]);
        $this->reindex(
            array_merge([$id], array_column($components, 'id')),
            array_column($components, 'sku'),
            true,
        );
        return ['sku' => $sku, 'id' => $id, 'name' => $name];
    }

    /**
     * Makes a configurable whose parent carries custom options.
     *
     * A configurable whose parent carries the custom options, with the given child, on the first global select
     * attribute of the default attribute set that has values. Null when the store has no such attribute.
     *
     * @param string $name
     * @param array $child made by simpleWithOptions, without options
     * @param array $options
     * @return array|null
     */
    protected function configurableWithOptions(string $name, array $child, array $options): ?array
    {
        $chosen = $this->configurableAttribute();
        if ($chosen === null) {
            return null;
        }
        self::$objectManager->get(ProductAction::class)
            ->updateAttributes(
                [$child['id']],
                [$chosen['attribute_code'] => $chosen['option_id'], 'visibility' => 1],
                0,
            );
        $sku = 'proof-co-' . strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)) . '-' . self::$stamp;
        $id = $this->inAdminStore(function () use ($sku, $name, $chosen, $child, $options): int {
            $product = self::$objectManager->create(ProductInterface::class);
            $product->setTypeId('configurable')->setAttributeSetId($this->attributeSetId())->setSku($sku)
                ->setName($name)->setStatus(1)->setVisibility(4)->setWebsiteIds([$this->websiteId()]);
            $product->setData('url_key', $sku);
            $product->setCustomAttribute('tax_class_id', 2);
            $product->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
            $configurable = self::$objectManager->get(ConfigurableOptionsFactory::class)->create([[
                'attribute_id' => (int) $chosen['attribute_id'],
                'code' => $chosen['attribute_code'],
                'label' => (string) $chosen['frontend_label'],
                'position' => 0,
                'values' => [['label' => 'proof', 'attribute_id' => (int) $chosen['attribute_id'],
                    'value_index' => (int) $chosen['option_id']]],
            ]]);
            $extension = $product->getExtensionAttributes();
            $extension->setConfigurableProductOptions($configurable);
            $extension->setConfigurableProductLinks([$child['id']]);
            $product->setExtensionAttributes($extension);
            $product->setOptions($this->optionObjects($sku, $options));
            $product->setCanSaveCustomOptions(true);
            return (int) self::$objectManager->get(ProductRepositoryInterface::class)->save($product)->getId();
        });
        self::$madeSkus[] = $sku;
        $this->enable([$id, $child['id']]);
        $this->reindex([$id, $child['id']], [$child['sku']], true);
        return ['sku' => $sku, 'id' => $id, 'name' => $name,
            'attribute_id' => (int) $chosen['attribute_id'], 'value_index' => (int) $chosen['option_id']];
    }

    /**
     * The product's custom options as the catalog stores them, by title.
     *
     * @param string $sku
     * @return array
     */
    protected function readOptions(string $sku): array
    {
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
        $options = $this->inAdminStore(
            static fn () => self::$objectManager->get(ProductCustomOptionRepositoryInterface::class)->getList($sku),
        );
        $read = [];
        foreach ($options as $option) {
            $values = [];
            foreach ($option->getValues() ?? [] as $value) {
                $values[(string) $value->getTitle()] = (int) $value->getOptionTypeId();
            }
            $read[(string) $option->getTitle()] = [
                'id' => (int) $option->getOptionId(),
                'type' => (string) $option->getType(),
                'values' => $values,
            ];
        }
        return $read;
    }

    /**
     * The bundle's option and selection ids by component sku.
     *
     * @param string $bundleSku
     * @return array by component sku
     */
    protected function bundleSelections(string $bundleSku): array
    {
        $selections = [];
        foreach (self::$objectManager->get(BundleOptionRepository::class)->getList($bundleSku) as $option) {
            foreach ($option->getProductLinks() ?? [] as $link) {
                $selections[(string) $link->getSku()] = [
                    'option_id' => (int) $option->getOptionId(),
                    'selection_id' => (int) $link->getId(),
                ];
            }
        }
        return $selections;
    }

    /**
     * Custom option data objects for a product save.
     *
     * @param string $sku
     * @param array $options
     * @return ProductCustomOptionInterface[]
     */
    protected function optionObjects(string $sku, array $options): array
    {
        $made = [];
        foreach (array_values($options) as $position => $spec) {
            $option = self::$objectManager->create(ProductCustomOptionInterface::class);
            $option->setProductSku($sku)->setTitle($spec['title'])->setType($spec['type'])
                ->setIsRequire(false)->setSortOrder($position + 1);
            if (isset($spec['values'])) {
                $values = [];
                foreach (array_values($spec['values']) as $valuePosition => $valueSpec) {
                    $value = self::$objectManager->create(ProductCustomOptionValuesInterface::class);
                    $value->setTitle($valueSpec['title'])->setPrice((float) $valueSpec['price'])
                        ->setPriceType((string) ($valueSpec['price_type'] ?? 'fixed'))
                        ->setSortOrder($valuePosition + 1)->setSku((string) ($valueSpec['sku'] ?? ''));
                    $values[] = $value;
                }
                $option->setValues($values);
            } else {
                $option->setPrice((float) ($spec['price'] ?? 0.0))
                    ->setPriceType((string) ($spec['price_type'] ?? 'fixed'))
                    ->setMaxCharacters((int) ($spec['max'] ?? 0))->setSku((string) ($spec['sku'] ?? ''));
                if (isset($spec['file_extension'])) {
                    $option->setFileExtension($spec['file_extension']);
                }
            }
            $made[] = $option;
        }
        return $made;
    }

    /**
     * Gives an option and its values a title of their own in the store view.
     *
     * @param int $storeId
     * @param int $optionId
     * @param string $title
     * @param array $valueTitles option_type_id => title
     */
    protected function titleInStore(int $storeId, int $optionId, string $title, array $valueTitles = []): void
    {
        $connection = $this->connection();
        $connection->insertOnDuplicate(
            $this->table('catalog_product_option_title'),
            ['option_id' => $optionId, 'store_id' => $storeId, 'title' => $title],
            ['title'],
        );
        foreach ($valueTitles as $valueId => $valueTitle) {
            $connection->insertOnDuplicate(
                $this->table('catalog_product_option_type_title'),
                ['option_type_id' => $valueId, 'store_id' => $storeId, 'title' => $valueTitle],
                ['title'],
            );
        }
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
    }

    // ---- selling: Magento's checkout

    /**
     * Places an order through Magento's checkout.
     *
     * The proof customer's cart, made as that customer and placed with Magento's own checkout calls, as a
     * storefront request of the store view runs them: in its frontend environment, with its locale.
     *
     * @param array $lines product id and buy request per line
     * @param int|null $storeId
     * @return int the order id
     */
    protected function checkout(array $lines, ?int $storeId = null): int
    {
        $storeId ??= $this->storeId();
        $customerId = $this->customerId();
        $emulation = self::$objectManager->create(Emulation::class);
        $emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $orderId = $this->asCustomer(
                $customerId,
                fn (): int => $this->placeAtCheckout($lines, $storeId, $customerId),
            );
        } finally {
            $emulation->stopEnvironmentEmulation();
        }
        $this->forgetLoadedOrders();
        return $orderId;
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
        $quotes = self::$objectManager->get(CartRepositoryInterface::class);
        try {
            $open = $quotes->getActiveForCustomer($customerId);
            $open->setIsActive(false);
            $quotes->save($open);
        } catch (NoSuchEntityException) {
            // no cart open
        }
        $customer = self::$objectManager->get(CustomerRepositoryInterface::class)->getById($customerId);
        $store = self::$objectManager->get(StoreManagerInterface::class)->getStore($storeId);
        $quote = self::$objectManager->get(QuoteFactory::class)->create();
        $quote->setStore($store);
        $quote->setStoreId($storeId);
        $quote->setIsActive(true);
        $quote->assignCustomer($customer);
        $quote->setCustomerIsGuest(0);
        $quotes->save($quote);
        $cartId = (int) $quote->getId();
        $quote = $quotes->get($cartId);
        $products = self::$objectManager->get(ProductRepositoryInterface::class);
        foreach ($lines as [$productId, $buyRequest]) {
            $products->cleanCache();
            $added = $quote->addProduct(
                $products->getById($productId, false, $storeId, true),
                new DataObject($buyRequest),
            );
            $refusal = is_string($added) ? $added : '';
            self::assertIsObject($added, 'the cart takes product ' . $productId . ': ' . $refusal);
        }
        $quotes->save($quote);
        $addresses = self::$objectManager->get(AddressRepositoryInterface::class);
        $factory = self::$objectManager->get(AddressInterfaceFactory::class);
        $shipping = $factory->create();
        $shipping->importCustomerAddressData($addresses->getById((int) $customer->getDefaultShipping()));
        $billing = $factory->create();
        $billing->importCustomerAddressData($addresses->getById((int) $customer->getDefaultBilling()));
        $information = self::$objectManager->get(ShippingInformationInterfaceFactory::class)->create();
        $information->setShippingAddress($shipping)->setBillingAddress($billing)
            ->setShippingCarrierCode('flatrate')->setShippingMethodCode('flatrate');
        self::$objectManager->get(ShippingInformationManagementInterface::class)
            ->saveAddressInformation($cartId, $information);
        $payment = self::$objectManager->get(PaymentInterfaceFactory::class)->create();
        $payment->setMethod('checkmo');
        return (int) self::$objectManager->get(PaymentInformationManagementInterface::class)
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
        $composite = self::$objectManager->get(UserContextInterface::class);
        if ($composite instanceof CompositeUserContext) {
            $chosen = new \ReflectionProperty(CompositeUserContext::class, 'chosenUserContext');
            $was = $chosen->getValue($composite);
            $chosen->setValue($composite, $context);
            $undo[] = static fn () => $chosen->setValue($composite, $was);
        }
        $control = self::$objectManager->get(ChangeQuoteControlInterface::class);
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

    /**
     * The proof customer of the default store view's website, with one address in the Netherlands.
     *
     * Made on the first run and kept, so the orders of every run stay under one customer.
     *
     * @return int
     */
    protected function customerId(): int
    {
        $view = self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        $customers = self::$objectManager->get(CustomerRepositoryInterface::class);
        try {
            return (int) $customers->get(self::EMAIL, (int) $view->getWebsiteId())->getId();
        } catch (NoSuchEntityException) {
            // made below
        }
        $street = $this->address();
        $address = self::$objectManager->create(CustomerAddressInterface::class);
        $address->setFirstname($street['firstname'])->setLastname($street['lastname'])
            ->setStreet([$street['street']])->setCity($street['city'])->setPostcode($street['postcode'])
            ->setCountryId($street['country_id'])->setTelephone($street['telephone'])
            ->setIsDefaultBilling(true)->setIsDefaultShipping(true);
        $customer = self::$objectManager->create(CustomerInterface::class);
        $customer->setEmail(self::EMAIL)->setFirstname($street['firstname'])->setLastname($street['lastname'])
            ->setWebsiteId((int) $view->getWebsiteId())->setGroupId(1)->setStoreId((int) $view->getId())
            ->setCreatedIn((string) $view->getName())->setAddresses([$address]);
        return (int) $customers->save($customer)->getId();
    }

    // ---- the catalog's state: status and stock

    /**
     * Enables the products, also where Adobe Commerce's price permissions disabled them.
     *
     * Magento_PricePermissions disables a product saved without an admin user who may edit its status, and
     * strips status from later attribute updates, until its shared flag says the status may be edited.
     *
     * @param int[] $productIds
     * @return void
     */
    protected function enable(array $productIds): void
    {
        $observerData = 'Magento\PricePermissions\Observer\ObserverData';
        if ($this->moduleEnabled('Magento_PricePermissions') && class_exists($observerData)) {
            self::$objectManager->get($observerData)->setCanEditProductStatus(true);
        }
        self::$objectManager->get(ProductAction::class)->updateAttributes($productIds, ['status' => 1], 0);
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
    }

    /**
     * Puts 100 of the product on the source the website's stock sells from first, and nowhere else.
     *
     * A product saved with stock data also gets a source item at the default source, which need not belong to
     * the website's stock; and a bundle shipped together refuses parts that sit on more than one source.
     * Without Magento Inventory, the stock item the product was saved with holds the 100.
     *
     * @param string $sku
     * @return void
     */
    protected function stockAtTheSalesSource(string $sku): void
    {
        $sourceCode = $this->salesSource();
        if ($sourceCode === null) {
            return;
        }
        $item = self::$objectManager->create(SourceItemInterface::class);
        // The source item's setters return nothing, so they are not chained.
        $item->setSku($sku);
        $item->setSourceCode($sourceCode);
        $item->setQuantity(100.0);
        $item->setStatus(1);
        self::$objectManager->get(SourceItemsSaveInterface::class)->execute([$item]);
        $connection = $this->connection();
        $others = $connection->fetchCol(
            $connection->select()->from($this->table('inventory_source_item'), ['source_code'])
                ->where('sku = ?', $sku)->where('source_code <> ?', $sourceCode),
        );
        $items = [];
        foreach ($others as $other) {
            $item = self::$objectManager->create(SourceItemInterface::class);
            $item->setSku($sku);
            $item->setSourceCode((string) $other);
            $items[] = $item;
        }
        if ($items !== []) {
            self::$objectManager->get(SourceItemsDeleteInterface::class)->execute($items);
        }
    }

    /**
     * Brings the stock and price indexes up to date for the products, as the checkout reads them.
     *
     * @param int[] $productIds
     * @param string[] $skus the skus that hold stock
     * @param bool $composite whether a bundle or configurable is among the products; Magento Inventory then
     *     rebuilds its whole stock index, as the store proofs do
     * @return void
     */
    protected function reindex(array $productIds, array $skus, bool $composite): void
    {
        self::$objectManager->get(StockIndexProcessor::class)->reindexList($productIds, true);
        self::$objectManager->get(PriceIndexProcessor::class)->reindexList($productIds, true);
        if ($this->salesSource() === null) {
            return;
        }
        $indexer = self::$objectManager->get(SourceItemIndexer::class);
        if ($composite) {
            $indexer->executeFull();
            return;
        }
        $connection = $this->connection();
        $sourceItemIds = $connection->fetchCol(
            $connection->select()->from($this->table('inventory_source_item'), ['source_item_id'])
                ->where('sku IN (?)', $skus),
        );
        if ($sourceItemIds !== []) {
            $indexer->executeList(array_map('intval', $sourceItemIds));
        }
    }

    /**
     * The first source, by priority, of the stock the default website sells from; null without Magento Inventory.
     *
     * @return string|null
     */
    protected function salesSource(): ?string
    {
        if (!$this->moduleEnabled('Magento_InventoryApi')) {
            return null;
        }
        $connection = $this->connection();
        $websiteCode = (string) self::$objectManager->get(StoreManagerInterface::class)
            ->getWebsite($this->websiteId())->getCode();
        $stockId = (int) $connection->fetchOne(
            $connection->select()->from($this->table('inventory_stock_sales_channel'), ['stock_id'])
                ->where('type = ?', 'website')->where('code = ?', $websiteCode),
        );
        $sourceCode = (string) $connection->fetchOne(
            $connection->select()->from($this->table('inventory_source_stock_link'), ['source_code'])
                ->where('stock_id = ?', $stockId)->order('priority')->limit(1),
        );
        self::assertNotSame('', $sourceCode, 'the website\'s stock has a source');
        return $sourceCode;
    }

    /**
     * Removes what a deleted proof sku leaves in Magento Inventory's tables.
     *
     * @param string $sku
     * @return void
     */
    private static function forgetInventoryRows(string $sku): void
    {
        $resource = self::$objectManager->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $tables = ['inventory_reservation', 'inventory_source_item', 'inventory_low_stock_notification_configuration'];
        foreach ($tables as $table) {
            if ($connection->isTableExists($resource->getTableName($table))) {
                $connection->delete($resource->getTableName($table), ['sku = ?' => $sku]);
            }
        }
    }

    // ---- selling: the order API

    /**
     * The row a client posts for the same sale as a checkout row.
     *
     * The row a client posts for the same sale as a checkout row: every field of the checkout's row the order API
     * takes, the product's own sku, and the options as the checkout's row stored them.
     *
     * @param array $checkoutRow
     * @param array $replace fields to post otherwise
     * @return array
     */
    protected function itemLike(array $checkoutRow, array $replace = []): array
    {
        $fields = array_flip(array_values((new \ReflectionClass(OrderItemInterface::class))->getConstants()));
        $leftOut = [
            'item_id', 'order_id', 'parent_item_id', 'quote_item_id', 'quote_parent_item_id', 'created_at',
            'updated_at', 'product_options', 'product_option', 'extension_attributes', 'parent_item',
        ];
        $item = [];
        foreach ($checkoutRow as $column => $value) {
            if ($value === null || !isset($fields[$column]) || in_array($column, $leftOut, true) || is_array($value)) {
                continue;
            }
            $item[$column] = $value;
        }
        $item['sku'] = $this->catalogSku((int) $checkoutRow['product_id']);
        $customOptions = $this->customOptionsOf($checkoutRow);
        if ($customOptions !== []) {
            $item['product_option'] = ['extension_attributes' => ['custom_options' => $customOptions]];
        }
        return array_replace($item, $replace);
    }

    /**
     * A row a client posts for a product, without a checkout row to copy: one at the given price, no tax.
     *
     * @param array $product
     * @param array $customOptions option id => option_value
     * @param float $price
     * @return array
     */
    protected function plainItem(array $product, array $customOptions, float $price = 10.0): array
    {
        $item = [
            'sku' => $product['sku'],
            'name' => $product['name'],
            'product_id' => $product['id'],
            'product_type' => 'simple',
            'store_id' => $this->storeId(),
            'is_virtual' => 0,
            'qty_ordered' => 1,
            'price' => $price,
            'base_price' => $price,
            'original_price' => $price,
            'base_original_price' => $price,
            'price_incl_tax' => $price,
            'base_price_incl_tax' => $price,
            'row_total' => $price,
            'base_row_total' => $price,
            'row_total_incl_tax' => $price,
            'base_row_total_incl_tax' => $price,
            'tax_amount' => 0,
            'base_tax_amount' => 0,
            'tax_percent' => 0,
        ];
        $sent = [];
        foreach ($customOptions as $optionId => $value) {
            $sent[] = ['option_id' => (string) $optionId, 'option_value' => (string) $value];
        }
        if ($sent !== []) {
            $item['product_option'] = ['extension_attributes' => ['custom_options' => $sent]];
        }
        return $item;
    }

    /**
     * Saves an order body as the webapi hands it over.
     *
     * Saves an order body as the webapi hands it to the repository, without wrapping it: an order read over the
     * API and posted back.
     *
     * @param array $body
     */
    protected function postBody(array $body): int
    {
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
        $orderId = (int) self::$objectManager->get(OrderRepositoryInterface::class)->save($this->deserialize($body))
            ->getEntityId();
        $this->forgetLoadedOrders();
        return $orderId;
    }

    /**
     * The options of a checkout row as a client posts them.
     *
     * The options of a checkout row as a client posts them: option id and the value core stored, in the row's
     * order.
     *
     * @param array $checkoutRow
     * @return array
     */
    protected function customOptionsOf(array $checkoutRow): array
    {
        $sent = [];
        foreach ($this->options($checkoutRow)['options'] ?? [] as $entry) {
            $sent[] = ['option_id' => (string) $entry['option_id'], 'option_value' => (string) $entry['option_value']];
        }
        return $sent;
    }

    /**
     * Posts the rows as one order.
     *
     * @param array $items
     * @param int|null $storeId
     * @return int the order id
     */
    protected function post(array $items, ?int $storeId = null): int
    {
        // The checkout left its prepared products in the product repository; a new request starts without them.
        self::$objectManager->get(ProductRepositoryInterface::class)->cleanCache();
        $order = $this->deserialize($this->payload($items, $storeId ?? $this->storeId()));
        $orderId = (int) self::$objectManager->get(OrderRepositoryInterface::class)->save($order)->getEntityId();
        $this->forgetLoadedOrders();
        return $orderId;
    }

    /**
     * The order as the webapi hands it to the repository.
     *
     * @param array $payload
     */
    protected function deserialize(array $payload): OrderInterface
    {
        [$order] = self::$objectManager->get(ServiceInputProcessor::class)
            ->process(OrderRepositoryInterface::class, 'save', ['entity' => $payload]);
        return $order;
    }

    /**
     * The order body a client posts.
     *
     * @param array $items
     * @param int $storeId
     * @return array
     */
    protected function payload(array $items, int $storeId): array
    {
        $subtotal = 0.0;
        $tax = 0.0;
        $quantity = 0.0;
        foreach ($items as $item) {
            if (isset($item['parent_item'])) {
                continue;
            }
            $subtotal += (float) ($item['row_total'] ?? 0);
            $tax += (float) ($item['tax_amount'] ?? 0);
            $quantity += (float) ($item['qty_ordered'] ?? 0);
        }
        $store = self::$objectManager->get(StoreManagerInterface::class)->getStore($storeId);
        $base = (string) $store->getBaseCurrencyCode();
        $display = (string) $store->getDefaultCurrencyCode();
        $address = $this->address();
        $address['street'] = [$address['street']];
        return [
            'store_id' => $storeId,
            'state' => 'new',
            'status' => 'pending',
            'is_virtual' => 0,
            'customer_is_guest' => 1,
            'customer_group_id' => 0,
            'customer_email' => self::EMAIL,
            'customer_firstname' => $address['firstname'],
            'customer_lastname' => $address['lastname'],
            'base_currency_code' => $base,
            'order_currency_code' => $display,
            'global_currency_code' => $base,
            'store_currency_code' => $base,
            'subtotal' => round($subtotal, 4),
            'base_subtotal' => round($subtotal, 4),
            'subtotal_incl_tax' => round($subtotal + $tax, 4),
            'base_subtotal_incl_tax' => round($subtotal + $tax, 4),
            'tax_amount' => round($tax, 4),
            'base_tax_amount' => round($tax, 4),
            'shipping_amount' => 0,
            'base_shipping_amount' => 0,
            'grand_total' => round($subtotal + $tax, 4),
            'base_grand_total' => round($subtotal + $tax, 4),
            'total_qty_ordered' => $quantity,
            'shipping_description' => 'Flat Rate',
            'items' => $items,
            'billing_address' => $address + ['address_type' => 'billing'],
            'payment' => ['method' => 'checkmo'],
            'extension_attributes' => ['shipping_assignments' => [[
                'shipping' => ['address' => $address + ['address_type' => 'shipping'], 'method' => 'flatrate_flatrate'],
            ]]],
        ];
    }

    /**
     * Reads the order as GET /V1/orders/{id} answers it.
     *
     * @param int $orderId
     * @return array
     */
    protected function readOverTheApi(int $orderId): array
    {
        $this->forgetLoadedOrders();
        $order = self::$objectManager->get(OrderRepositoryInterface::class)->get($orderId);
        return self::$objectManager->get(ServiceOutputProcessor::class)
            ->process($order, OrderRepositoryInterface::class, 'get');
    }

    /**
     * The message Magento refuses with; an empty string when the call went through.
     *
     * @param callable $call
     */
    protected function refusal(callable $call): string
    {
        try {
            $call();
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        return '';
    }

    // ---- the yardstick

    /**
     * Compares a posted row with the checkout's row of the same sale.
     *
     * Compares a posted row with the checkout's row of the same sale: every column of sales_order_item, then
     * the decoded product options. What differs and is listed above is printed with its reason; anything else
     * is a difference of the case.
     *
     * @param string $case
     * @param array $checkoutRow
     * @param array $postedRow
     * @param array $alsoExpected more columns this case expects to differ, with the reason
     */
    protected function expectSameRow(string $case, array $checkoutRow, array $postedRow, array $alsoExpected = []): void
    {
        $expected = self::EXPECTED_COLUMN_DIFFERENCES + $alsoExpected;
        $apiFields = array_flip(array_values((new \ReflectionClass(OrderItemInterface::class))->getConstants()));
        foreach ($checkoutRow as $column => $value) {
            $posted = $postedRow[$column] ?? null;
            if ($this->sameColumn($value, $posted)) {
                continue;
            }
            if (isset($expected[$column])) {
                $this->note($case, sprintf('%s differs, expected: %s', $column, $expected[$column]));
                continue;
            }
            if (!isset($apiFields[$column])) {
                $this->note($case, sprintf('%s differs, expected: the order API has no field for it', $column));
                continue;
            }
            $this->differences[] = sprintf(
                '%s: column %s: checkout %s, posted %s',
                $case,
                $column,
                var_export($value, true),
                var_export($posted, true),
            );
        }
        $this->expectSameProductOptions($case, $this->options($checkoutRow), $this->options($postedRow));
    }

    /**
     * Compares decoded product options.
     *
     * @param string $case
     * @param array $checkout
     * @param array $posted
     */
    protected function expectSameProductOptions(string $case, array $checkout, array $posted): void
    {
        $this->expect($case . ': the options list', $checkout['options'] ?? null, $posted['options'] ?? null);
        foreach (array_unique(array_merge(array_keys($checkout), array_keys($posted))) as $key) {
            if (in_array($key, ['options', 'info_buyRequest'], true)) {
                continue;
            }
            $this->expect($case . ': product_options.' . $key, $checkout[$key] ?? null, $posted[$key] ?? null);
        }
        $checkoutRequest = $checkout['info_buyRequest'] ?? [];
        $postedRequest = $posted['info_buyRequest'] ?? [];
        foreach (array_unique(array_merge(array_keys($checkoutRequest), array_keys($postedRequest))) as $key) {
            if (($checkoutRequest[$key] ?? null) == ($postedRequest[$key] ?? null)) {
                continue;
            }
            if (isset(self::EXPECTED_BUY_REQUEST_DIFFERENCES[$key])) {
                $this->note($case, sprintf(
                    'info_buyRequest.%s differs, expected: %s',
                    $key,
                    self::EXPECTED_BUY_REQUEST_DIFFERENCES[$key],
                ));
                continue;
            }
            $this->differences[] = sprintf(
                '%s: info_buyRequest.%s: checkout %s, posted %s',
                $case,
                $key,
                json_encode($checkoutRequest[$key] ?? null),
                json_encode($postedRequest[$key] ?? null),
            );
        }
    }

    /**
     * Whether two column values are the same.
     *
     * @param mixed $checkout
     * @param mixed $posted
     */
    private function sameColumn(mixed $checkout, mixed $posted): bool
    {
        if (is_numeric($checkout) && is_numeric($posted)) {
            return abs((float) $checkout - (float) $posted) < 0.00005;
        }
        return (string) $checkout === (string) $posted;
    }

    /**
     * With CUSTOM_OPTIONS_PROOF_TRACE=1: the expected differences, printed.
     *
     * @param string $case
     * @param string $line
     */
    protected function note(string $case, string $line): void
    {
        if (getenv('CUSTOM_OPTIONS_PROOF_TRACE')) {
            fwrite(STDERR, sprintf("\n  [%s] %s", $case, $line));
        }
    }

    /**
     * Records a difference when the values differ.
     *
     * @param string $what
     * @param mixed $expected
     * @param mixed $actual
     */
    protected function expect(string $what, mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            $this->differences[] = sprintf(
                '%s: expected %s, found %s',
                $what,
                json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );
        }
    }

    // ---- reading the store

    /**
     * The order's rows without a parent.
     *
     * @param int $orderId
     * @return array the order's rows without a parent, in the order they were saved
     */
    protected function topRows(int $orderId): array
    {
        $connection = $this->connection();
        return $connection->fetchAll(
            $connection->select()->from($this->table('sales_order_item'))
                ->where('order_id = ?', $orderId)->where('parent_item_id IS NULL')->order('item_id'),
        );
    }

    /**
     * The rows under a row.
     *
     * @param int $parentItemId
     * @return array the rows under a row
     */
    protected function childRows(int $parentItemId): array
    {
        $connection = $this->connection();
        return $connection->fetchAll(
            $connection->select()->from($this->table('sales_order_item'))
                ->where('parent_item_id = ?', $parentItemId)->order('item_id'),
        );
    }

    /**
     * Every row of the order.
     *
     * @param int $orderId
     * @return array every row of the order
     */
    protected function allRows(int $orderId): array
    {
        $connection = $this->connection();
        return $connection->fetchAll(
            $connection->select()->from($this->table('sales_order_item'))
                ->where('order_id = ?', $orderId)->order('item_id'),
        );
    }

    /**
     * The decoded product options of a row.
     *
     * @param array $row
     * @return array
     */
    protected function options(array $row): array
    {
        return json_decode((string) ($row['product_options'] ?? ''), true) ?: [];
    }

    /**
     * The catalog sku of a product id.
     *
     * @param int $productId
     */
    protected function catalogSku(int $productId): string
    {
        $connection = $this->connection();
        return (string) $connection->fetchOne(
            $connection->select()->from($this->table('catalog_product_entity'), ['sku'])
                ->where('entity_id = ?', $productId),
        );
    }

    /**
     * Whether a module is enabled.
     *
     * @param string $module
     */
    protected function moduleEnabled(string $module): bool
    {
        return self::$objectManager->get(ModuleManager::class)->isEnabled($module);
    }

    /**
     * Empties the order and order item repositories.
     *
     * The order and order item repositories keep what they loaded or saved for the length of the process. A
     * REST client's next call is a new process, so the proof empties them before every step.
     */
    protected function forgetLoadedOrders(): void
    {
        $repositories = [
            OrderRepository::class => OrderRepositoryInterface::class,
            ItemRepository::class => OrderItemRepositoryInterface::class,
        ];
        foreach ($repositories as $class => $interface) {
            $repository = self::$objectManager->get($interface);
            if ($repository instanceof $class) {
                (new \ReflectionProperty($class, 'registry'))->setValue($repository, []);
            }
        }
    }

    // ---- the store

    /**
     * The default store view.
     */
    protected function storeId(): int
    {
        return (int) self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()->getId();
    }

    /**
     * The default website.
     */
    protected function websiteId(): int
    {
        return (int) self::$objectManager->get(StoreManagerInterface::class)->getDefaultStoreView()->getWebsiteId();
    }

    /**
     * The default attribute set of products.
     */
    protected function attributeSetId(): int
    {
        return (int) self::$objectManager->get(EavConfig::class)->getEntityType('catalog_product')
            ->getDefaultAttributeSetId();
    }

    /**
     * Sets a configuration value for the case; tearDown puts the one before back.
     *
     * @param string $path
     * @param string $value
     * @param string $scope
     * @param int $scopeId
     */
    protected function setConfig(string $path, string $value, string $scope = 'default', int $scopeId = 0): void
    {
        $connection = $this->connection();
        $before = $connection->fetchOne(
            $connection->select()->from($this->table('core_config_data'), ['value'])
                ->where('path = ?', $path)->where('scope = ?', $scope)->where('scope_id = ?', $scopeId),
        );
        $this->configBefore[] = [$path, $scope, $scopeId, $before === false ? null : (string) $before];
        self::$objectManager->get(ConfigWriter::class)->save($path, $value, $scope, $scopeId);
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    /**
     * Sets a configuration value of a store view for the case.
     *
     * @param string $path
     * @param string $value
     * @param int $storeId
     */
    protected function setStoreConfig(string $path, string $value, int $storeId): void
    {
        $this->setConfig($path, $value, ScopeInterface::SCOPE_STORES, $storeId);
    }

    /**
     * Puts the configuration back.
     */
    private function restoreConfig(): void
    {
        $writer = self::$objectManager->get(ConfigWriter::class);
        foreach (array_reverse($this->configBefore) as [$path, $scope, $scopeId, $before]) {
            if ($before === null) {
                $writer->delete($path, $scope, $scopeId);
            } else {
                $writer->save($path, $before, $scope, $scopeId);
            }
        }
        $this->configBefore = [];
        self::$objectManager->get(ReinitableConfigInterface::class)->reinit();
    }

    /**
     * The guest's address for both orders.
     *
     * @return array
     */
    private function address(): array
    {
        return [
            'firstname' => 'Options',
            'lastname' => 'Proof',
            'street' => 'Teststraat 1',
            'city' => 'Heerlen',
            'postcode' => '6411AA',
            'country_id' => 'NL',
            'telephone' => '0000000000',
            'email' => self::EMAIL,
        ];
    }

    /**
     * A global select attribute of the default set that has values.
     *
     * @return array|null
     */
    private function configurableAttribute(): ?array
    {
        $connection = $this->connection();
        $typeId = (int) self::$objectManager->get(EavConfig::class)->getEntityType('catalog_product')->getId();
        $attributes = $connection->fetchAll(
            $connection->select()
                ->from(['ea' => $this->table('eav_attribute')], ['attribute_id', 'attribute_code', 'frontend_label'])
                ->join(['ca' => $this->table('catalog_eav_attribute')], 'ca.attribute_id = ea.attribute_id', [])
                ->join(
                    ['eea' => $this->table('eav_entity_attribute')],
                    'eea.attribute_id = ea.attribute_id AND eea.attribute_set_id = ' . $this->attributeSetId(),
                    [],
                )
                ->where('ea.entity_type_id = ?', $typeId)
                ->where('ea.frontend_input = ?', 'select')
                ->where('ea.is_user_defined = 1')
                ->where('ca.is_global = 1')
                ->order(new \Zend_Db_Expr("ea.attribute_code = 'color' DESC"))
                ->order('ea.attribute_id')
                ->limit(20),
        );
        foreach ($attributes as $attribute) {
            $optionId = (int) $connection->fetchOne(
                $connection->select()->from($this->table('eav_attribute_option'), ['option_id'])
                    ->where('attribute_id = ?', $attribute['attribute_id'])
                    ->order(['sort_order', 'option_id'])->limit(1),
            );
            if ($optionId > 0) {
                return $attribute + ['option_id' => $optionId];
            }
        }
        return null;
    }

    /**
     * Runs a call in the admin store.
     *
     * @param callable $call
     */
    protected function inAdminStore(callable $call): mixed
    {
        $stores = self::$objectManager->get(StoreManagerInterface::class);
        $before = (int) $stores->getStore()->getId();
        $stores->setCurrentStore(0);
        try {
            return $call();
        } finally {
            $stores->setCurrentStore($before);
        }
    }

    /**
     * The database connection.
     */
    protected function connection(): AdapterInterface
    {
        return self::$objectManager->get(ResourceConnection::class)->getConnection();
    }

    /**
     * A table name with its prefix.
     *
     * @param string $name
     */
    protected function table(string $name): string
    {
        return self::$objectManager->get(ResourceConnection::class)->getTableName($name);
    }
}
