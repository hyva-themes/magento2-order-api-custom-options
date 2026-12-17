# Changelog

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/).

---

## 0.1.0 (2026-12-17)

### Added
* `POST /V1/orders` and `PUT /V1/orders/create` store a line's custom options as the checkout does. A new row posted with `product_option.extension_attributes.custom_options` gets the options list (`product_options.options`) and the sku with the options' parts that Magento's own option code makes of the choices, in the order's store view.
* Every option type the checkout formats: Field, Area, Drop-down, Radio Buttons, Checkbox, Multiple Select, Date, Date & Time and Time. A date or time is posted as Magento stores it, `Y-m-d H:i:s`, and shown in the store view's locale.
* The value ids of a list option are taken without spaces and once each, in the posted order, for the options list, the sku and the buy request alike. A Drop-down or Radio Buttons option that names more than one value is left out of the list and the sku, as a value the product doesn't hold is.
* A date or time must read back exactly as posted, `Y-m-d H:i:s`. A value PHP would correct into another day or time, such as `2026-02-31 00:00:00` or `2026-12-24 24:00:00`, leaves the row as posted, with a warning in the log.
* A configurable product posted as its child, one simple row, is formatted through its configurable when the child has exactly one and it holds every option the row names. The row gets the configurable's options list and the child's sku with the options' parts.
* A configurable posted as two rows, with its child linked under the configurable row by `hyva-themes/magento2-order-api-configurables`, gets the checkout's sku on the configurable row: the child's sku (`simple_sku`) with the options' parts, as Magento's configurable type builds it. The child row is left alone.
* A photo for a File option, posted in Magento's own `file_info` field with `option_value` "file", is checked against the option's rules by Magento's file option, written in the options list as the checkout writes an uploaded file, and copied to `custom_options/order` once the order's save commits. Its link in the admin and the customer's account goes to Magento's own download, which the module lets serve the stored file of an order without a cart. A photo the option doesn't take leaves the row as posted, stored once.
* An image posted in `file_info` for an option that is not a File option of the product, or for an option the product doesn't hold, is not stored: the option keeps the value it was posted with, and the log has a warning with the option ids.
* A posted photo is stored under a random name, as the storefront's upload stores a file, so each order's file in `custom_options/order` has a path of its own and a later photo of the same name never replaces it. The file's extension is that of the image's type, never the posted name's. The name it was posted with stays its title.
* A photo's posted name is checked as the checkout's upload checks a file name. One with a protected extension, such as `.php`, is not stored at all, and the row is left as posted. One whose extension the File option doesn't list in its own extensions is stored once and leaves the row as posted. Both are logged as a warning.
* A Field or Area text goes through Magento's text option as at checkout: the spaces around it are taken off and its newlines written as `\n` in the options list, a text of spaces alone is left out, and a text longer than the option's maximum characters leaves the row as posted, with a warning in the log, where the checkout refuses the line. The buy request keeps the text as posted, as at checkout.
* A photo that Magento's copy didn't put in `custom_options/order` is logged as an error with the order's number and both paths, so the file can be copied by hand. Magento's copy itself reports nothing.
* A store view whose environment fails to start for one row is put back before the next row, so the next row is formatted in its own store view.
* A photo's link is checked step by step: a file of `custom_options/order` whose name has two dots inside it, such as `artwork..final.png`, is served, and a path with a `..`, `.` or empty step is refused.
* The buy request keeps the options in the checkout's shape: a Checkbox or Multiple Select as a list of value ids, a date or time as the fields the storefront's drop-downs post with `date_internal`.
* A Time option gets the checkout's buy request, its drop-down fields with `date_internal`, also where the store view enters dates in a calendar. The calendar replaces only the date drop-downs, so a Date or Date & Time option keeps the posted value there.
* A bundle row gets its options list and the options' sku parts. Everything `hyva-themes/magento2-order-api-bundles` writes on the row stays.
* An order is never refused over its custom options. A row the module can't complete stays as the order API stores it. An option or value the catalog no longer holds is left out of the list and the sku, and the rest is written. A sku over 255 characters is stored as the checkout stores it, the first 255.
* A row that is stored, has a parent row, or already has its options list is left alone, so saving an order again never writes the list or the sku parts twice.

### Fixed
* On Magento 2.4.7 and 2.4.8, an order read with `GET /V1/orders/{id}` and posted back with its item ids lost its items' product options, the options list included ([magento/magento2#38251](https://github.com/magento/magento2/issues/38251)). Every item with an item id now keeps the options it was stored with, as Magento 2.4.9 does in core. Where `hyva-themes/magento2-order-api-bundles` is enabled, that module does this already and this one leaves it.
* An order posted back reads the stored options only of its own rows. An item id of another order's row, posted on an order, gets nothing of that row, so the save's answer never shows another order's options.
* An order read through the Web API gave a Date, Date & Time or Time option whose buy request keeps the storefront's fields as a list in `option_value`, where the contract declares a string, and the order API refused that order when it was posted back. Such an option is now read as its stored value (`date_internal`), on a checkout order and on a posted one. The buy request keeps its fields.
