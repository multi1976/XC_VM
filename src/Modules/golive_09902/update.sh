#!/bin/bash
# Update an installed golive module from a checkout, without restarting XC_VM.
#
#   bash update.sh [SOURCE_DIR]     (default /root/golive-src/src/Modules/golive_09902)
#
# The engine binary is replaced by rename, so channels running it keep the old
# version until they restart and every new start gets the new one ("Text file
# busy" cannot happen). It goes in first, then the PHP driver: a new driver
# never launches an old binary. No `console.php status`: the module is already
# installed, and status may restart the xc_vm service.
set -euo pipefail

SRC=${1:-/root/golive-src/src/Modules/golive_09902}
DST=${GOLIVE_DST:-/home/xc_vm/Modules/golive_09902}

[ -x "$SRC/bin/xcvm-golive" ] || { echo "no engine at $SRC/bin/xcvm-golive" >&2; exit 1; }
[ -d "$DST" ] || { echo "golive is not installed at $DST" >&2; exit 1; }

NEW=$("$SRC/bin/xcvm-golive" --version)
OLD=$("$DST/bin/xcvm-golive" --version 2>/dev/null || echo none)

install -o xc_vm -g xc_vm -m 0755 "$SRC/bin/xcvm-golive" "$DST/bin/xcvm-golive.new"
mv -f "$DST/bin/xcvm-golive.new" "$DST/bin/xcvm-golive"

for f in GoliveDriver.php GoliveModule.php module.json README.md update.sh; do
	install -o xc_vm -g xc_vm -m 0644 "$SRC/$f" "$DST/$f.new"
	mv -f "$DST/$f.new" "$DST/$f"
done
rm -rf "$DST/engine.new"
cp -r "$SRC/engine" "$DST/engine.new" && chown -R xc_vm:xc_vm "$DST/engine.new"
rm -rf "$DST/engine" && mv "$DST/engine.new" "$DST/engine"

echo "golive engine $OLD -> $NEW"
echo "Running golive channels keep $OLD until they restart; restart them from the panel to use $NEW."
