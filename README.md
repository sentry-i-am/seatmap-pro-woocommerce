# Seatmap Pro Seating for WooCommerce

This WordPress plugin sells numbered seats with [WooCommerce](https://woocommerce.com). Buyers choose seats on a
[Seatmap Pro](https://seatmap.pro) venue map on the product page and pay in the usual checkout. WooCommerce keeps
the prices and taxes, takes the payments, and stores the orders. Seatmap Pro draws the map and keeps each seat from
being sold twice.

**Status:** early version, not in the WordPress.org catalog yet.

[readme.txt](readme.txt) explains the installation, the data that the plugin sends, and what it does not do yet.

## How an order moves through both systems

| In WooCommerce | In Seatmap Pro |
|---|---|
| The buyer adds seats to the cart | The server holds the seats in a booking session. The browser gets neither the session ID nor the secret key. |
| The buyer removes a line | The seat returns to sale. |
| The buyer places the order | The seats are sold before the payment. The session stores the order number as its reference. |
| Another buyer took a seat first | Nothing is sold, and the buyer sees which seat is taken. |
| The order is cancelled, refunded, or still pending payment after 60 minutes | The seats that this order owns return to sale. |
| One line is refunded | The seat of that line returns to sale. |

If Seatmap Pro does not answer when seats have to return to sale, the plugin makes five more attempts and
then leaves a note in the order.

## Tests

The tests run in a real WordPress with WooCommerce. A small Booking API in memory answers the requests, so you need
neither keys nor Docker. They run in [WordPress Playground](https://wordpress.github.io/wordpress-playground/), which
needs Node.js 22 or later. The script in `tests/run.sh` downloads WordPress and WooCommerce into `.site` on the first run:

```bash
npm install --no-save @wp-playground/cli
tests/run.sh
tests/run.sh 7.4 posts
```

`tests/check.sh` runs [Plugin Check](https://wordpress.org/plugins/plugin-check/) on the files that go to the catalog.

The first argument of `tests/run.sh` is the PHP version. With `posts` as the second argument, the tests use the older way of storing
orders, where each order is a WordPress post.

## License

GPL-2.0-or-later.
