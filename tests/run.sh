#!/bin/bash
# Runs the tests on fresh copies of a WordPress site, in three parallel parts.
# Usage: tests/run.sh [php version] [hpos|posts]
source "$(dirname "$0")/site.sh"
php="${1:-8.3}"
orders="${2:-hpos}"

part() {
  cp -R "$site" "$work/$1"
  if [ "$orders" = posts ]; then
    mkdir -p "$work/$1/wp-content/mu-plugins"
    echo "<?php add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', static function () { return 'no'; } );" \
      > "$work/$1/wp-content/mu-plugins/orders-in-posts.php"
  fi
  run_php "$php" "$work/$1" "$plugin" wp-content/plugins/seatmap-pro-seating/tests/run.php "$2" "$1"
}
part a '^(product|page|cart)' &
part b '^(order|payment)' &
part c '^(refund|release|block)' &
wait
report
