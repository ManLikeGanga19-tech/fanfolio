#!/bin/sh
# Installs Shaka Packager (locked stack) from its release binary, pinned to one version and
# checked against its SHA-256. Used by the media worker images and by CI.
# Usage: install-packager.sh <destination>
set -eu

version="v3.9.3"
dest="${1:?destination path}"

case "$(uname -m)" in
    x86_64 | amd64) file=packager-linux-x64; sum=7a3cf35ad146fd7810b4ededab363c8a3e6121d1b2c8391f53863126186f9ee6 ;;
    aarch64 | arm64) file=packager-linux-arm64; sum=d3a50cecc139b54435be1bbbfba5c0ea822d9e1e7edc3531f7821fba65ceebb0 ;;
    *) echo "No Shaka Packager build for $(uname -m)" >&2; exit 1 ;;
esac

curl -fsSL -o "$dest" "https://github.com/shaka-project/shaka-packager/releases/download/${version}/${file}"
echo "${sum}  ${dest}" | sha256sum -c -
chmod 0755 "$dest"
