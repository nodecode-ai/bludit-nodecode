#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
DIST_DIR="$ROOT_DIR/dist"
OUT_ZIP="$DIST_DIR/nodecode-ai.zip"

mkdir -p "$DIST_DIR"
rm -f "$OUT_ZIP"

(
	cd "$ROOT_DIR"
	python3 - "$OUT_ZIP" <<'PY'
import os, sys, zipfile

out_zip = sys.argv[1]
base = "nodecode-ai"
allowed = []
for root, dirs, files in os.walk(base):
	dirs.sort()
	for fn in sorted(files):
		if fn.startswith(".") or fn.endswith((".swp", "~")):
			continue
		allowed.append(os.path.join(root, fn))

with zipfile.ZipFile(out_zip, "w", compression=zipfile.ZIP_DEFLATED, compresslevel=9) as zf:
	for path in allowed:
		zi = zipfile.ZipInfo(path, date_time=(2026, 12, 8, 12, 0, 0))
		zi.compress_type = zipfile.ZIP_DEFLATED
		zi.external_attr = 0o644 << 16
		with open(path, "rb") as fh:
			zf.writestr(zi, fh.read())

print(f"BUILT {out_zip} ({os.path.getsize(out_zip)} bytes, {len(allowed)} files):")
for p in allowed:
	print(f"  {p}")
PY
)
