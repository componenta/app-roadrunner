#!/usr/bin/env bash
set -euo pipefail
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
url=https://github.com/roadrunner-server/roadrunner/releases/download/v3.3.2/roadrunner-3.3.2-linux-amd64.tar.gz
curl --fail --silent --show-error --location --retry 3 "$url" -o "$work/rr.tar.gz"
echo "228dfd9fc1adc2a61d1841d78562c87aca1624f7fe7003744eb7b7a55f59086e  $work/rr.tar.gz" | sha256sum --check
tar -xzf "$work/rr.tar.gz" -C "$work"
rr=$(find "$work" -type f -name rr -print -quit)
test -n "$rr"
chmod +x "$rr"
python3 tests/Integration/smoke.py "$rr"
