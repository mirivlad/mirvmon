#!/usr/bin/env bash
set -euo pipefail

image="${1:?usage: check_image_security.sh IMAGE [PLATFORMS]}"
platforms="${2:-linux/amd64}"
image_src="${TRIVY_IMAGE_SRC:-docker}"
trivy_bin="${TRIVY_BIN:-trivy}"
kev_url="${KEV_URL:-https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json}"
profile="${IMAGE_PROFILE:-app}"
exceptions="${EXCEPTIONS_FILE:-.trivyignore.yaml}"
trivy_input="${TRIVY_INPUT:-}"
expected_artifact="${EXPECTED_ARTIFACT:-$image}"
expected_image_id="${EXPECTED_IMAGE_ID:-}"
expected_image_ids_file="${EXPECTED_IMAGE_IDS_FILE:-}"
raw_report_dir="${RAW_REPORT_DIR:-}"

python3 tools/check_image_vulns.py --exceptions "$exceptions"

workdir="$(mktemp -d)"
trap 'rm -rf "$workdir"' EXIT
kev_file="$workdir/kev.json"

echo "==> Downloading current CISA KEV catalog"
curl -fsSL --retry 3 --retry-delay 2 --connect-timeout 20 "$kev_url" -o "$kev_file"
python3 tools/check_image_vulns.py --kev "$kev_file"

for platform in $platforms; do
    safe_platform="${platform//\//-}"
    report="$workdir/trivy-${safe_platform}.json"
    platform_expected_image_id="$expected_image_id"
    if [ -n "$expected_image_ids_file" ]; then
        platform_expected_image_id="$(
            python3 -c 'import json,sys; data=json.load(open(sys.argv[1])); print(data["platforms"][sys.argv[2]]["config_digest"])' \
                "$expected_image_ids_file" "$platform"
        )"
    fi

    echo "==> Trivy policy scan without ignore ($platform): $image"
    raw_args=(
        image
        --platform "$platform"
        --scanners vuln
        --ignorefile ""
        --skip-check-update
        --skip-version-check
        --disable-telemetry
        --format json
        --output "$report"
    )
    if [ -n "$trivy_input" ]; then
        raw_args+=(--input "$trivy_input")
    else
        raw_args+=(--image-src "$image_src" "$image")
    fi
    "$trivy_bin" "${raw_args[@]}"
    if [ -n "$raw_report_dir" ]; then
        mkdir -p "$raw_report_dir"
        cp "$report" "$raw_report_dir/trivy-${safe_platform}.json"
    fi

    policy_args=(
        --report "$report"
        --kev "$kev_file"
        --exceptions "$exceptions"
        --profile "$profile"
        --expected-platform "$platform"
        --expected-artifact "$expected_artifact"
    )
    if [ -n "$platform_expected_image_id" ]; then
        policy_args+=(--expected-image-id "$platform_expected_image_id")
    fi
    python3 tools/check_image_vulns.py "${policy_args[@]}"

    echo "==> Trivy accepted-findings scan with targeted exceptions ($platform): $image"
    accepted_args=(
        image
        --platform "$platform"
        --scanners "vuln,secret,misconfig"
        --severity "HIGH,CRITICAL"
        --ignorefile "$exceptions"
        --skip-check-update
        --skip-version-check
        --disable-telemetry
        --exit-code 1
    )
    if [ -n "$trivy_input" ]; then
        accepted_args+=(--input "$trivy_input")
    else
        accepted_args+=(--image-src "$image_src" "$image")
    fi
    "$trivy_bin" "${accepted_args[@]}"
done
