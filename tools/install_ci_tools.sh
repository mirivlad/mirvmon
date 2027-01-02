#!/usr/bin/env bash
set -euo pipefail

trivy_version="${TRIVY_VERSION:-0.77.0}"
crane_version="${CRANE_VERSION:-0.22.1}"
install_dir="${INSTALL_DIR:-/usr/local/bin}"
install_trivy="${INSTALL_TRIVY:-1}"
install_crane="${INSTALL_CRANE:-1}"

tmpdir="$(mktemp -d)"
trap 'rm -rf "$tmpdir"' EXIT

if [ ! -d "$install_dir" ]; then
    mkdir -p "$install_dir" 2>/dev/null || sudo mkdir -p "$install_dir"
fi

install_binary() {
    source_path="$1"
    name="$2"
    if [ -w "$install_dir" ]; then
        install -m 0755 "$source_path" "$install_dir/$name"
    else
        sudo install -m 0755 "$source_path" "$install_dir/$name"
    fi
}

if [ "$install_trivy" = "1" ]; then
    case "$(uname -m)" in
        x86_64|amd64) trivy_arch="64bit" ;;
        aarch64|arm64) trivy_arch="ARM64" ;;
        *) echo "Unsupported Trivy architecture: $(uname -m)" >&2; exit 1 ;;
    esac
    archive="trivy_${trivy_version}_Linux-${trivy_arch}.tar.gz"
    base_url="https://github.com/aquasecurity/trivy/releases/download/v${trivy_version}"
    curl -fsSL --retry 3 --retry-delay 2 -o "$tmpdir/$archive" "${base_url}/${archive}"
    curl -fsSL --retry 3 --retry-delay 2 -o "$tmpdir/trivy.sha256" "${base_url}/trivy_${trivy_version}_checksums.txt"
    (cd "$tmpdir" && grep " ${archive}\$" trivy.sha256 | sha256sum -c -)
    tar -xzf "$tmpdir/$archive" -C "$tmpdir" trivy
    install_binary "$tmpdir/trivy" trivy
    "$install_dir/trivy" --version
fi

if [ "$install_crane" = "1" ]; then
    case "$(uname -m)" in
        x86_64|amd64) crane_arch="Linux_x86_64" ;;
        aarch64|arm64) crane_arch="Linux_arm64" ;;
        *) echo "Unsupported crane architecture: $(uname -m)" >&2; exit 1 ;;
    esac
    archive="go-containerregistry_${crane_arch}.tar.gz"
    base_url="https://github.com/google/go-containerregistry/releases/download/v${crane_version}"
    curl -fsSL --retry 3 --retry-delay 2 -o "$tmpdir/$archive" "${base_url}/${archive}"
    curl -fsSL --retry 3 --retry-delay 2 -o "$tmpdir/crane.sha256" "${base_url}/checksums.txt"
    (cd "$tmpdir" && grep " ${archive}\$" crane.sha256 | sha256sum -c -)
    tar -xzf "$tmpdir/$archive" -C "$tmpdir" crane
    install_binary "$tmpdir/crane" crane
    "$install_dir/crane" version
fi
