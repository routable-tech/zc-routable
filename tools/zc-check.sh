#!/bin/sh
# The light Zen Cart check: puts the plugin's zip into a real Zen Cart release's zc_plugins/ and checks, without
# installing a store (Zen Cart has no command-line installer), that:
# - every PHP file of the plugin parses on this PHP (php -l);
# - the Zen Cart it builds on is there: the plugin installer's base class, the core functions it calls and the
#   checkout notifier it listens to;
# - the manifest's zcVersions lists this Zen Cart (a warning only: a new Zen Cart shouldn't fail every build).
#
#   tools/zc-check.sh <zip> <Zen Cart tag, like v2.2.1, or latest>
#
# Needs curl, tar, unzip and php. GH_TOKEN is used, when set, to look up the latest release.
set -eu

[ $# -eq 2 ] || { echo "usage: tools/zc-check.sh <zip> <Zen Cart tag | latest>" >&2; exit 2; }
zip_file="$1"
tag="$2"
[ -f "$zip_file" ] || { echo "zc-check: no such zip $zip_file" >&2; exit 2; }

if [ "$tag" = latest ]; then
	# GH_TOKEN, when set (CI), keeps the call off the shared runners' anonymous rate limit.
	tag="$(curl -fsSL ${GH_TOKEN:+-H "Authorization: Bearer $GH_TOKEN"} https://api.github.com/repos/zencart/zencart/releases/latest | sed -n 's/^ *"tag_name": *"\([^"]*\)".*/\1/p')"
	[ -n "$tag" ] || { echo "zc-check: can't find Zen Cart's latest release" >&2; exit 2; }
fi

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
curl -fsSL "https://codeload.github.com/zencart/zencart/tar.gz/refs/tags/$tag" | tar -xz -C "$work"
store="$(find "$work" -mindepth 1 -maxdepth 1 -type d)"
mkdir -p "$store/zc_plugins"
unzip -q "$zip_file" -d "$store/zc_plugins"
plugin="$(find "$store/zc_plugins/Routable" -mindepth 1 -maxdepth 1 -type d)"
echo "Zen Cart $tag, $(php -r 'echo PHP_VERSION;'), plugin ${plugin##*/}"

failed=0
problem() {
	echo "::error::$1"
	failed=1
}

files=0
for file in $(find "$plugin" -name '*.php'); do
	files=$((files + 1))
	php -l "$file" > /dev/null || problem "${file#"$store"/} doesn't parse on PHP $(php -r 'echo PHP_VERSION;')"
done
echo "$files PHP files parsed"

grep -rqs "class ScriptedInstaller" "$store/includes/classes" || problem "Zen Cart $tag has no ScriptedInstaller class for the plugin's installer"
grep -rqs "NOTIFY_HEADER_END_CHECKOUT_PROCESS" "$store/includes/modules/pages/checkout_process" \
	|| problem "Zen Cart $tag's checkout_process no longer sends NOTIFY_HEADER_END_CHECKOUT_PROCESS"
for function in zen_href_link zen_redirect zen_draw_form zen_draw_hidden_field zen_get_all_get_params \
	zen_update_orders_history zen_register_admin_page zen_deregister_admin_pages zen_get_zcversion \
	zen_cfg_textarea zen_cfg_select_option zen_cfg_pull_down_zone_classes zen_cfg_pull_down_order_statuses \
	zen_get_order_status_name zen_get_zone_class_title; do
	grep -rqsE "function $function *\(" "$store/includes" "$store/admin" || problem "Zen Cart $tag has no $function()"
done

version="$(php -r 'include $argv[1]; echo "v" . str_replace(".", "", PROJECT_VERSION_MAJOR . PROJECT_VERSION_MINOR);' "$store/includes/version.php")"
grep -q "'$version'" "$plugin/manifest.php" || echo "::warning::manifest.php's zcVersions doesn't list $version (Zen Cart $tag)"

[ "$failed" -eq 0 ] || exit 1
echo "Zen Cart $tag: all as it should be"
