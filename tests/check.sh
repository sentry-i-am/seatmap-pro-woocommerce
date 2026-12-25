#!/bin/bash
# Runs Plugin Check on the files that go to the WordPress.org catalog, in three parallel parts.
source "$(dirname "$0")/site.sh"
rsync -a --exclude-from="$plugin/.distignore" "$plugin/" "$work/release/"

part() {
  cp -R "$site" "$work/$1"
  cp "$plugin/tests/plugin-check.php" "$work/$1/plugin-check.php"
  run_php 8.3 "$work/$1" "$work/release" plugin-check.php "$1of3" "$1"
}
part 0 &
part 1 &
part 2 &
wait
report
