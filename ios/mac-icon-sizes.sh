#!/bin/bash
# Adds the Mac app's icon sizes (16 to 512 points, 1x and 2x) to an icon set that has only the
# iPhone's 1024-pixel image, made from that image. Run once for your own icon set:
#   ios/mac-icon-sizes.sh ios/Sources/Assets.xcassets/PrivateAppIcon.appiconset
set -euo pipefail
SET="${1:?Name the icon set folder, for example ios/Sources/Assets.xcassets/PrivateAppIcon.appiconset}"
[ -f "$SET/Contents.json" ] || { echo "$SET has no Contents.json: name an .appiconset folder." >&2; exit 1; }
SOURCE="$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1]+"/Contents.json")); print(next(i["filename"] for i in d["images"] if i.get("filename") and i.get("size")=="1024x1024"))' "$SET")" \
  || { echo "$SET has no 1024-pixel image to make the Mac sizes from." >&2; exit 1; }
for px in 16 32 64 128 256 512; do sips -z "$px" "$px" "$SET/$SOURCE" --out "$SET/mac-$px.png" >/dev/null; done
python3 - "$SET" "$SOURCE" <<'PY'
import json, sys
path, source = sys.argv[1] + "/Contents.json", sys.argv[2]
d = json.load(open(path))
d["images"] = [i for i in d["images"] if i.get("idiom") != "mac"]
for size, scale, px in [(16,1,16),(16,2,32),(32,1,32),(32,2,64),(128,1,128),(128,2,256),(256,1,256),(256,2,512),(512,1,512),(512,2,1024)]:
    d["images"].append({"filename": source if px == 1024 else "mac-%d.png" % px, "idiom": "mac", "scale": "%dx" % scale, "size": "%dx%d" % (size, size)})
open(path, "w").write(json.dumps(d, indent=2) + "\n")
PY
echo "Added the Mac sizes to $SET."
