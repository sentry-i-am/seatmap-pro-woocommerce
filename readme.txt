=== Seatmap Pro Seating ===
Contributors: seatmap
Tags: seating plan, tickets, events, seat reservation, woocommerce
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 0.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell numbered seats with WooCommerce. Buyers choose seats on a map of your venue.

== Description ==

This plugin connects a WooCommerce product with an event in Seatmap Pro. Buyers open the product page, choose seats on the venue map, and pay in your usual checkout. WooCommerce keeps your prices and taxes, takes the payments, and stores the orders.

You need a [Seatmap Pro](https://seatmap.pro) account to use the plugin. You draw the venue in the Seatmap Pro editor, create an event on it, and give each seat a price group, such as Stalls or Balcony. The plugin shows this map in your shop.

= What the plugin does =

* Shows the seating plan on the product page, with its own Add to cart button.
* Holds the chosen seats for the buyer, so nobody else can buy them during checkout.
* Charges the price that you set in the product for the price group of the seat.
* Writes the section, row, and seat number in the cart, the order, and the order emails.
* Returns seats to sale when an order is cancelled, refunded, or not paid in time.
* Works with the classic checkout, the checkout block, and High-Performance Order Storage.

= What it does not do yet =

* It sells numbered seats only. Standing areas without seat numbers are not supported.
* One product is one event. A series of dates needs a product for each date.
* It does not create tickets with a barcode. The order shows the seat.

== External services ==

The plugin uses Seatmap Pro, a service that stores venue maps and seat availability. It does not work without the service.

**Booking API, booking.seatmap.pro.** Your server contacts it in three cases:

* When you save the settings, the server sends your secret key to check it and to allow your shop to hold seats for buyers.
* When you save a product with an event ID, the server sends the event ID and the secret key to load the price groups.
* When a buyer adds, removes, or orders seats, or an order is cancelled or refunded, the server sends the event ID, the IDs of the seats, and one of your two keys. When an order is placed, the plugin also sends its number, for example WC-1024.

The plugin does not send the names, email addresses, or payment details of buyers.

**Venue map in the browser.** On the page of a product with a seating plan, the buyer's browser loads the map and the script that draws it from booking.seatmap.pro. The browser gets your public key and never your secret key. The script also sends usage statistics to stat.seatmap.pro, such as clicks on seats and the address of the product page. Both servers receive the IP address of the buyer, as with any web request.

Seatmap Pro: [terms of service](https://seatmap.pro/terms-of-service/), [privacy policy](https://seatmap.pro/privacy/).

== Installation ==

Before you start, create a venue and an event in the [Seatmap Pro editor](https://editor.seatmap.pro) and give every seat that you want to sell a price group.

1. Install and activate WooCommerce.
2. In WordPress, go to **Plugins > Add New > Upload Plugin**, choose the ZIP file of this plugin, then install and activate it.
3. In the Seatmap Pro editor, open the menu under your own name, choose **Organization Settings**, and copy the secret API key and the public API key.
4. In WordPress, go to **WooCommerce > Settings > Integrations > Seatmap Pro**, enter both keys, and save.
5. In the editor, open your event and copy its ID, which is the last part of the page address.
6. In WordPress, edit a simple product, open the **Seating plan** tab, enter the event ID, and update the product.
7. The tab now lists the price groups of the event. Set a price for each group and update the product again. Seats in a group without a price are not on sale.

Open the product page and place a test order. The seat turns gray on the map for other buyers.

== Frequently Asked Questions ==

= How long are the seats held? =

Seatmap Pro holds the seats of a cart for 15 minutes by default. If the time runs out while the buyer is in the cart, the plugin holds the same seats again. If another buyer took a seat in the meantime, the plugin removes that seat from the cart and shows a message.

= When is a seat sold? =

When the buyer places the order. The plugin marks the seats as sold before the payment, so that nobody pays for a seat that is already taken. If the order stays unpaid, the plugin cancels it after 60 minutes, and its seats return to sale. You can change this time in the settings. An order that waits for a bank transfer has the status On hold and keeps its seats until you cancel it.

= What happens if a payment arrives after the order was cancelled? =

The plugin books the same seats again. If another buyer has them already, the order has no seats. The plugin then sets the status On hold and adds a note, so that you can offer other seats or a refund.

= How do I refund one seat of an order? =

Each seat is a separate line of the order. Select **Refund**, enter the quantity 1 in the line of the seat, and confirm. The seat returns to sale. If you enter only an amount and no quantity, the buyer keeps the seat.

= Can I use Seatmap Pro on my own server? =

Yes. Add the address of your server to `wp-config.php`:

`define( 'SEATMAP_PRO_API_URL', 'https://seatmap.example.com' );`

= Where do I see errors? =

In **WooCommerce > Status > Logs**, source `seatmap-pro-seating`.

== Changelog ==

= 0.1.3 =
* Before seats go into the cart, the plugin checks a nonce, so another site cannot add seats for your buyers. If your site has a page cache, clear it after the update, because product pages from the cache still send the old request.
* The refund of one seat works with Seatmap Pro 1.77.0 and later, which returns a part of an order with a new call. With an older plugin, the refunded seat stays sold there. The plugin still works with older versions of Seatmap Pro, so if you run Seatmap Pro on your own server, update the plugin first.
* If a refunded seat does not return to sale, the note in the order names the seat and links to the instructions.
* With Seatmap Pro before 1.77.0, the plugin asks only once to return one refunded seat. If it gets no answer, the order gets the note at once. A later repeat could return the seat after another buyer has bought it.

= 0.1.2 =
* The script that draws the map comes from the Seatmap Pro server and no longer from jsDelivr. If you run Seatmap Pro on your own server, the script comes from your server too.

= 0.1.1 =
* The instructions name the page where organization administrators find the API keys.
* The readme names the address that receives usage statistics of the map.
* The setting for seats per order explains the limit of Seatmap Pro.

= 0.1.0 =
* First version.
