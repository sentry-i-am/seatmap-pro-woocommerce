# Shared part of run.sh and check.sh: paths, a temporary folder, and a WordPress site to copy.
# SITE is the folder of the prepared site, .site by default. WP is the WordPress version for a new site.
plugin="$(cd "$(dirname "$0")/.." && pwd)"
site="${SITE:-$plugin/.site}"
folder=/wordpress/wp-content/plugins/seatmap-pro-seating
work="$(mktemp -d "${TMPDIR:-/tmp}/smpro-test.XXXXXX")"
trap 'rm -rf "$work"' EXIT

if [ ! -f "$site/wp-load.php" ]; then
  mkdir -p "$site"
  npx --no-install wp-playground-cli run-blueprint --wp="${WP:-latest}" --blueprint="$plugin/tests/blueprint.json" \
    --mount-before-install="$site:/wordpress" --mount="$plugin:$folder" || exit 1
fi

# run_php <php version> <site copy> <plugin folder> <script> <argument> <log name>
run_php() {
  npx --no-install wp-playground-cli php --php="$1" --verbosity=quiet \
    --wordpress-install-mode=install-from-existing-files --mount-before-install="$2:/wordpress" \
    --mount="$3:$folder" -- "/wordpress/$4" "$5" > "$work/$6.log" 2>&1
  echo $? > "$work/$6.code"
}

report() {
  cat "$work"/*.log
  [ "$(cat "$work"/*.code | sort -u)" = 0 ]
}
