# Custom options through Magento's order API

Magento's order API can't store a product's custom options the way the checkout does. This module fixes that.

With `Hyva_OrderApiCustomOptions` installed, an order you create through `POST /V1/orders` stores the custom options of each line the same way an order from the checkout does. The admin, the customer's account, emails, invoices, shipments and credit memos then show the options. The row's sku carries the options' sku parts, as on a checkout order.

It's for anyone who creates orders over the API: a point of sale, an ERP, a marketplace connector, an order import.

## What goes wrong without it

When a customer buys a product with custom options in the checkout, Magento writes two things on the order row:

- an **options list** (`product_options.options`): for each option its title, the chosen value as it is shown, and what was stored. Every screen of Magento reads the options from this list.
- the **sku with the options' parts**. A cushion `cushion` with gold foil embossing (value sku `GOLD`) and a gift box (`BOX`) is stored as `cushion-GOLD-BOX`.

The order API takes the same choices in Magento's own field, `product_option.extension_attributes.custom_options`. It keeps them in the row's buy request, and nowhere else. It writes no options list and leaves the sku as you posted it. So Magento's screens show the product name and the plain sku, and nothing of what the customer chose. Only a REST read of the order gives the choices back.

## What the module does

Just before Magento saves the order, the module looks for new rows that carry `custom_options`. For each one, it asks Magento's own custom option code to do what the checkout does with the same choices:

1. It loads the row's product in the order's store view.
2. It hands the choices to the product type's own cart preparation, as Magento's admin reorder does.
3. It takes the options list (`getOrderOptions`) and the sku (`getOptionSku`) that Magento's code makes, and writes those two on the row.

Nothing in the list or the sku is built by the module. The titles, the shown values and the sku parts come from the catalog as it is when the order arrives, exactly as a checkout order's do at checkout.

Two things the module does not do:

- **It doesn't touch your figures.** It never adds an option's price, and never recalculates a total or a tax. What you post is what is stored.
- **It doesn't refuse an order.** See [When a line can't be completed](#when-a-line-cant-be-completed).

## Installation

### Everything in one step

[`hyva-themes/magento2-api-gaps`](https://github.com/hyva-themes/magento2-api-gaps) installs this module together with the packages for bundles, configurables and the stock of an order. It works on any store, with or without Magento Inventory (MSI):

```bash
composer require hyva-themes/magento2-api-gaps
bin/magento setup:upgrade
```

### This package alone

```bash
composer require hyva-themes/magento2-order-api-custom-options
bin/magento setup:upgrade
```

The module needs Magento 2.4.7 and higher, on PHP 8.2 to 8.5. It adds no tables and has no configuration. It needs no other Hyvä module.

## Post a line with custom options

Use Magento's own format. Send the product's own sku and, in `custom_options`, one entry per option with its `option_id` and its `option_value` as a string:

```json
{"entity": {"items": [
  {"sku": "cushion", "name": "Cushion", "product_id": 40, "product_type": "simple", "qty_ordered": 1, "price": 125,
   "product_option": {"extension_attributes": {"custom_options": [
     {"option_id": "5", "option_value": "LBH"},
     {"option_id": "6", "option_value": "12"},
     {"option_id": "7", "option_value": "33,31"},
     {"option_id": "8", "option_value": "2026-12-24 00:00:00"}
   ]}}}
]}}
```

What `option_value` holds, per option type:

| Option type | `option_value` |
|---|---|
| Field, Area | the text |
| Drop-down, Radio Buttons | the value id |
| Checkbox, Multiple Select | the value ids, separated by commas, in the order of the product's values |
| Date | `2026-12-24 00:00:00` |
| Date & Time | `2026-12-24 14:30:00`, in 24-hour time |
| Time | `2026-12-15 14:30:00`: the day of the sale and the time, as the checkout stores it |
| File | `file`, with the photo in `extension_attributes.file_info`; see [Photos](#photos) |

A date or time is sent the way Magento stores it after the checkout: `Y-m-d H:i:s`. The store's time format (12-hour or 24-hour) only changes the storefront's input, not the stored value.

Send the value ids of a Checkbox or Multiple Select in the order of the product's values, the way the storefront form posts them. The order decides the sku and the stored value: `33,31` and `31,33` give two different rows.

### What the row holds afterwards

For the post above, with Embossing value 12 "Gold foil" (sku `GOLD`), Extras values 33 "Ribbon" (`RIB`) and 31 "Gift box" (`BOX`), and the Delivery day option with sku `DAY`, the row holds:

```json
{"sku": "cushion-GOLD-RIB-BOX-DAY",
 "product_options": {
   "info_buyRequest": {"qty": 1, "options": {"5": "LBH", "6": "12", "7": ["33", "31"],
     "8": {"month": "12", "day": "24", "year": "2026", "date_internal": "2026-12-24 00:00:00"}}},
   "options": [
     {"label": "Monogram", "value": "LBH", "print_value": "LBH", "option_id": "5",
      "option_type": "field", "option_value": "LBH", "custom_view": false},
     {"label": "Embossing", "value": "Gold foil", "print_value": "Gold foil", "option_id": "6",
      "option_type": "drop_down", "option_value": "12", "custom_view": false},
     {"label": "Extras", "value": "Ribbon, Gift box", "print_value": "Ribbon, Gift box", "option_id": "7",
      "option_type": "checkbox", "option_value": "33,31", "custom_view": false},
     {"label": "Delivery day", "value": "Dec 24, 2026", "print_value": "Dec 24, 2026", "option_id": "8",
      "option_type": "date", "option_value": "2026-12-24 00:00:00", "custom_view": false}
   ]}}
```

The options list is in the order of the product's options, as at checkout. The buy request keeps the options in the checkout's shape too: a Checkbox or Multiple Select as a list of value ids, and a date or time as the fields the product page's drop-downs post, with the stored value as `date_internal`. The titles are the store view's own. A date is shown in the store view's locale: "24 dec 2026" in a Dutch store view.

### Photos

A File option can take a photo. Send it in Magento's own field for a file on a custom option:

```json
{"option_id": "9", "option_value": "file",
 "extension_attributes": {"file_info": {
   "base64_encoded_data": "iVBORw0KGgo...", "type": "image/png", "name": "artwork.png"}}}
```

- Only images: JPEG, PNG or GIF, with `type` saying what the bytes are. Magento refuses the whole order, before this module runs, for anything else, and for an image whose `type` is wrong. Check this before you post.
- Check the option's own rules before you post too: its allowed extensions and its largest width and height. A photo that breaks them doesn't refuse the order, but the row is left as posted (see below).
- One photo per row.

Magento stores the photo under `pub/media/custom_options/quote`. The module then does what the checkout does with an uploaded file:

1. Magento's own file option checks the photo against the option's rules, as it does when an order is reordered.
2. Magento's own file option writes the options list entry: the file's facts as the stored value (type, title, quote and order path, size, width, height and the secret key), the link and the size as the shown value, and the option's sku part.
3. When the order's save commits, Magento's own copy puts the file in `pub/media/custom_options/order`, as the checkout does when the cart becomes an order. A save that fails copies nothing. The copy in the quote folder stays, as it does when Magento stores the photo without this module.

The checkout's link to the file names the cart's item option (`sales/download/downloadCustomOption/id/<id>/key/<key>`). An order placed through the API has no cart, so that link would lead nowhere. The photo's link names the stored file instead: `sales/download/downloadCustomOption/key/<key>/order_file/<path>`. It is the same route, opened from the admin's order view and the customer's account. The module's plugin on Magento's download answers it: it serves a file of `custom_options/order` whose content gives the secret key, the same proof Magento asks for its own links. A link with an id goes to Magento as before.

On Magento 2.4.8, Magento's file processor gives a photo the quote folder as its order path too. The module gives it the order folder, as Magento 2.4.9 and the storefront do.

### Configurable products

On a checkout order, a configurable product is two rows: the configurable row with the custom options, and the chosen child under it. The configurable row's sku is the child's sku with the options' parts: Magento's configurable type hands the chosen child's sku to the same custom option code as the base. A shirt `shirt` with the child `shirt-blue` and gold foil embossing (`GOLD`) is stored as `shirt-blue-GOLD`.

There are two ways to post it.

**As two rows**, with [`hyva-themes/magento2-order-api-configurables`](https://github.com/hyva-themes/magento2-order-api-configurables) installed. Send the custom options on the configurable row, next to its `configurable_item_options`; the child carries none. That module links the child under the configurable row and writes the child's sku on it as `simple_sku`. This module then completes the configurable row as the checkout does: the configurable's options list, and the child's sku (`simple_sku`) with the options' parts. The child row is left alone.

Without that module, Magento doesn't link the two rows, and the configurable row has no `simple_sku`. A configurable row with `custom_options` then gets the options list with the configurable's own sku as the base, as any other row.

**As the child alone**, one simple row with the child's id and sku, with the configurable's custom options on it. The module then formats them through the configurable: the row gets the options list of the configurable's checkout row, and the child's sku with the options' parts. This works when the child belongs to exactly one configurable, and that configurable holds every option the row names. Otherwise the row is left as posted.

Such a row shows the configurable's option on the order, but a reorder can't bring it back. A reorder loads the row's product again, and that is the simple product, which doesn't have the configurable's option. The option and its price are not carried into the new cart. With `hyva-themes/magento2-order-api-configurables` installed, post the sale as two rows instead: it is then stored as two rows, as the checkout stores it.

### Bundles

A bundle row with `custom_options` gets its options list and the options' sku parts like any other row. With [`hyva-themes/magento2-order-api-bundles`](https://github.com/hyva-themes/magento2-order-api-bundles) installed, the bundle is linked first and keeps everything that module writes.

A bundle with a fixed sku then has the checkout's sku. On a bundle with a dynamic sku, the checkout also appends the chosen selections' skus after the options' parts. This module doesn't, so such a row's sku stops after the options' parts.

### Downloadable products

A downloadable product's custom options are stored like any other row's. The download itself is outside this package. Magento's order API doesn't write the download data the checkout writes on the row (`links`, `is_downloadable` and `real_product_type`), so Magento creates no purchased download for an order placed through the API, with or without this package.

## When a line can't be completed

The module never refuses an order over its custom options. It works out the whole result for a row first, and changes the row only when that result is good. Otherwise the row stays exactly as the order API stores it without the module: the choices in the buy request, no options list, the product's own sku.

| Case | What the row gets |
|---|---|
| An option id the product doesn't hold | Left out of the list and the sku; the rest is written. It stays in the buy request. |
| A Drop-down, Radio, Checkbox or Multiple Select value the product no longer holds | The option is left out of the list and the sku; the rest is written. It stays in the buy request. |
| No option of the row left after that | The row as posted. |
| A date or time Magento can't read | The row as posted. |
| A photo the option doesn't take: an extension it doesn't allow, or wider or higher than its limit | The row as posted, the photo stored once, and a warning in the log. |
| A File option posted without `file` and `file_info`, or two File options on one row | The row as posted; Magento stores what it gets. |
| A product the catalog no longer holds | The row as posted. |
| The child of a configurable, when it has several configurables, or its configurable doesn't hold every option | The row as posted. |
| Anything else Magento's option code throws | The row as posted, and a warning in the log with the sku. |

A sku longer than the 255 characters Magento's order rows hold is stored as the checkout stores it: the first 255 characters.

The module doesn't catch or retry anything of the save itself. A database error of the order save reaches the client as before.

## What the module leaves alone

- **A row that is already stored**, whether loaded from the database or posted back with its item id.
- **A row that already has an options list**, such as a checkout order's rows. Saving the same order again never writes the list twice or appends the sku parts twice.
- **A row under a parent row**, such as a configurable's child posted with its parent. Magento keeps custom options on the parent.
- **A row without `custom_options`.**

### Post a stored order back

If you read an order and post it back with its item ids, every row keeps the options list and the sku it was stored with.

Magento itself gets this wrong before 2.4.9. A row posted back through the API lost its stored product options, the options list included ([magento/magento2#38251](https://github.com/magento/magento2/issues/38251)).

- **On Magento 2.4.9 and higher**, Magento fixes this itself and the module leaves it alone.
- **On Magento 2.4.7 and 2.4.8**, the module does what 2.4.9 does: before the rows are saved through the REST or SOAP API, every row with an item id gets its stored options back. The buy request Magento rebuilds from the post is merged into them. Where `hyva-themes/magento2-order-api-bundles` is enabled, that module already does this, and this module doesn't do it a second time.

Magento merges the buy request it rebuilds from the post into the stored one. A read order carries a Checkbox, Multiple Select or date option as the stored string, so after a post back those options are strings in the buy request again. This happens to an order placed at checkout in the same way.

## Where the module differs from the checkout

The module lets Magento's own code make the list and the sku. Where it does something the checkout doesn't, this is why:

- **Required options aren't checked.** The checkout refuses a cart that lacks a required option. An order that reaches the API is already paid, so the module formats what it gets, as Magento's admin reorder does.
- **Values the catalog no longer holds are left out**, where the checkout would refuse them. A sale made before an option was removed still arrives.
- **The store view's environment.** The checkout formats a line in the storefront of its store view. An API call runs in the store of the call, which may be another one. The module formats each row as a storefront request of the order's store view does, with its locale and its configuration, so a date reads as it does on the checkout's row.
- **A fresh product per row.** The module loads the product for each row on its own, never the copy Magento's product repository keeps for the request. Magento's option code leaves the chosen options on the product it prepares, and two rows of the same product share nothing.
- **The buy request's shape.** Magento's order API keeps every posted value as a string. The module gives the buy request the checkout's shape: a list option through core's own `Select::prepareOptionValueForRequest`, and a date or time as the storefront's drop-downs post it (month, day and year in the store view's field order, then hour, minute and, in a 12-hour store, the day part), with `date_internal` as core's date option adds it. It does this through the posted options core builds the buy request from, so only when the whole row is completed. A row left as posted keeps the posted strings.
- **A configurable sold as its child** is formatted through its configurable, see [Configurable products](#configurable-products).
- **A dynamic bundle's selection skus** aren't appended, see [Bundles](#bundles).
- **A photo's link** names the stored file instead of the cart's item option, see [Photos](#photos).

### What still differs from a checkout row

The integration tests compare a row posted through the API with the checkout's row of the same sale, column by column and key by key. These differences remain, with or without this module:

| Where | What | Why |
|---|---|---|
| column | `item_id`, `order_id` | another row of another order |
| column | `quote_item_id` | an order placed through the order API has no cart |
| column | `created_at`, `updated_at` | written when the row is saved |
| column | any column the order API has no field for | the client can't send it |
| `product_options` | `giftcard_lifetime`, `giftcard_is_redeemable`, `giftcard_email_template`, `giftcard_type` | Adobe Commerce only. `Magento_GiftCard` writes them on every row the checkout converts from a cart, in its plugin `append_gift_card_data_to_order` (`Magento\GiftCard\Model\Plugin\QuoteItem::afterConvert` on `Magento\Quote\Model\Quote\Item\ToOrderItem`). An order placed through the API has no cart to convert. |
| `info_buyRequest` | `uenc`, `product`, `item`, `related_product`, `selected_configurable_option` | fields of the storefront's product form |
| `info_buyRequest` | `super_attribute` | a configurable sold as its child carries no configurable attributes |
| `product_options.options`, `info_buyRequest` | a photo's `quote_path`, `order_path` and `fullpath` | each stored copy of a photo gets a name of its own |
| `product_options.options` | a photo's link (`url` in the stored value, the link in the shown value) | the checkout's names its cart item option; the posted row's names its stored file |
| `info_buyRequest` | `options` of a Date or Date & Time, where the store view enters dates in a calendar (`catalog/custom_options/use_calendar`) | the calendar posts the date as the browser's date picker writes it, which the stored value doesn't say; the posted value is kept. A Time has no date to pick, so it gets the checkout's drop-down fields with or without the calendar. |
| `info_buyRequest` | `qty` | a number at checkout, the ordered quantity Magento rebuilds through the API |

Two columns depend on what the client posts. The checkout stores the product's cost in `base_cost`, and `NULL` when the product has none, and `NULL` in `qty_backordered` unless the line was backordered. A client that leaves them out gets the column's default, 0. Post them as the checkout would: `"base_cost"` with the product's cost or `null`, `"qty_backordered": null`.

## For module developers: where it runs

The completion is a `beforeSave` plugin on `Magento\Sales\Api\OrderRepositoryInterface`, at sortOrder 14. That position is chosen so it runs:

- after a module that answers a repeated request with the order it already placed, using an around plugin at 10 or lower;
- after `hyva-themes/magento2-order-api-configurables` links a configurable's child at 11 and writes `simple_sku` on the configurable row, the base of that row's sku;
- after `hyva-themes/magento2-order-api-bundles` links a bundle's rows at 12. That module finds a bundle row by its sku, so the sku is changed after it;
- after sortOrder 13, which another module of ours uses.

The Hyvä POS module relies on this position: it checks it in its own tests and reports the installed version of this module to the register.

An `around` plugin on `Magento\Sales\Controller\Download\DownloadCustomOption::execute`, in the `frontend` area, answers a photo's link (see [Photos](#photos)).

For an order posted back (see [Post a stored order back](#post-a-stored-order-back)), a `before` plugin on `Magento\Sales\Model\ResourceModel\Order\Relation::processRelation` restores the stored product options, in the `webapi_rest` and `webapi_soap` areas only. It does nothing where Magento's own plugin for this exists (2.4.9 and higher), or where `Hyva_OrderApiBundles` is enabled and has the same plugin.

## Tests

### Unit tests

They run on their own with PHPUnit 10, against a Magento install's autoloader. Set `MAGENTO_VENDOR_PATH` to that install's `vendor/autoload.php` (the file, not the directory), or keep a Magento install next to the package.

```bash
MAGENTO_VENDOR_PATH=/path/to/magento/vendor/autoload.php php phpunit-10.phar
```

The PHPUnit 10 phar isn't in the repository. Get it from `https://phar.phpunit.de/phpunit-10.phar`. Don't use the PHPUnit 12 in Magento 2.4.9's `vendor/`: `phpunit.xml.dist` is written for PHPUnit 10.

### Integration tests

They run against a live development store with the module installed, so inside the store's container. `MAGENTO_ROOT` says where the store is (default `/var/www/html`).

```bash
php phpunit-10.phar -c phpunit.integration.xml.dist
```

With DDEV, from the store root: `ddev exec "cd <path to this package> && php phpunit-10.phar -c phpunit.integration.xml.dist"`. With `CUSTOM_OPTIONS_PROOF_TRACE=1`, every expected difference between a checkout row and a posted row is printed with its reason.

What they do:

- They make products of their own with custom options, sell each once through Magento's checkout and once through the order API, and compare the two rows column by column and in their product options. The checkout order is placed by `tests/integration/storefront-checkout.php`, started as a process of its own in the frontend area, so the product page's form is read by the storefront's own classes. In the REST area Magento reads dates and times with its Web API class, which takes another form.
- They post orders through Magento's own request handling and the order repository, read them back the way `GET /V1/orders/{id}` does, post them back, and invoice them.
- The photo cases place the checkout order through Magento's Web API cart (POST /V1/carts/mine/items with `file_info`), the way a headless storefront uploads a file. A command line process can't make the storefront's multipart upload.
- They place the checkout orders as the customer `custom-options-proof@example.com`, made on the first run and kept. With Magento Inventory, each product gets its stock on the first source of the website's stock and nowhere else, and the stock index is rebuilt for it (in full after a bundle or configurable is made).
- They switch on flat rate shipping and Check / Money order, and change the time format and a store view's locale for single cases. All of it is put back after each case.
- They delete their products after the run. The orders stay in the store, under `custom-options-proof@example.com`.

Run them on Magento 2.4.8 and 2.4.9, with `Hyva_OrderApiBundles` and `Hyva_OrderApiConfigurables` enabled and disabled. The bundle cases post a linked bundle where it is enabled, and the bundle row alone where it isn't. The case of a configurable posted as two rows runs where `Hyva_OrderApiConfigurables` is enabled, and is skipped where it isn't.

## License

Dual-licensed under OSL 3.0 and AFL 3.0; see `COPYING.txt`.
