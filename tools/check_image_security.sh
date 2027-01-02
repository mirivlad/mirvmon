#!/usr/bin/env bash
set -euo pipefail

image="${1:?usage: check_image_security.sh IMAGE [PLATFORMS]}"
platforms="${2:-linux/amd64}"
image_src="${TRIVY_IMAGE_SRC:-docker}"
trivy_bin="${TRIVY_BIN:-trivy}"
kev_url="${KEV_URL:-https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json}"

python3 tools/check_image_vulns.py --exceptions .trivyignore.yaml

workdir="$(mktemp -d)"
trap 'rm -rf "$workdir"' EXIT
kev_file="$workdir/kev.json"

echo "==> Downloading current CISA KEV catalog"
curl -fsSL --retry 3 --retry-delay 2 --connect-timeout 20 "$kev_url" -o "$kev_file"
python3 tools/check_image_vulns.py --kev "$kev_file"

for platform in $platforms; do
    safe_platform="${platform//\//-}"
    report="$workdir/trivy-${safe_platform}.json"

    echo "==> Trivy policy scan without ignore ($platform): $image"
    "$trivy_bin" image \
        --image-src "$image_src" \
        --platform "$platform" \
        --scanners vuln \
        --ignorefile "" \
        --skip-check-update \
        --skip-version-check \
        --disable-telemetry \
        --format json \
        --output "$report" \
        "$image"
    python3 tools/check_image_vulns.py \
        --report "$report" \
        --kev "$kev_file" \
        --exceptions .trivyignore.yaml

    echo "==> Trivy accepted-findings scan with targeted exceptions ($platform): $image"
    "$trivy_bin" image \
        --image-src "$image_src" \
        --platform "$platform" \
        --scanners vuln,secret,misconfig \
        --severity HIGH,CRITICAL \
        --ignorefile .trivyignore.yaml \
        --skip-check-update \
        --skip-version-check \
        --disable-telemetry \
        --exit-code 1 \
        "$image"
done
