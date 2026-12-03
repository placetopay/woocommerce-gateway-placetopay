#!/usr/bin/env bash
#
# Installs the code of the working tree in a local WordPress + WooCommerce store and runs the
# scenarios of VERIFICATION.md against the payment service test environment.
#
#   tests/e2e/verify.sh --wp-path=/path/to/wordpress [--client=placetopay-colombia] [--skip-install]
#       [--only=approved_on_return,rejected_then_retry] [--headed]
#
# --headed shows the browser while it pays, slowed down to follow each step.
#
# The plugin installed in the store is moved to wp-content/e2e-backups/ before it is replaced.

set -euo pipefail

E2E_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$E2E_DIR/../.." && pwd)"
CLIENT="placetopay-colombia"
WP_PATH="${E2E_WP_PATH:-}"
SKIP_INSTALL=0
ONLY=""
HEADED=""

for arg in "$@"; do
    case "$arg" in
        --wp-path=*) WP_PATH="${arg#*=}" ;;
        --client=*) CLIENT="${arg#*=}" ;;
        --only=*) ONLY="${arg#*=}" ;;
        --skip-install) SKIP_INSTALL=1 ;;
        --headed) HEADED="--headed" ;;
        *) echo "Unknown option $arg" >&2; exit 2 ;;
    esac
done

if [[ -z "$WP_PATH" || ! -f "$WP_PATH/wp-load.php" ]]; then
    echo "Pass --wp-path with the WordPress directory of the local store (or E2E_WP_PATH)." >&2
    exit 2
fi

PLUGIN_NAME="woocommerce-gateway-$CLIENT"
PLUGIN_DIR="$WP_PATH/wp-content/plugins/$PLUGIN_NAME"

if [[ "$SKIP_INSTALL" -eq 0 ]]; then
    BUILD_DIR="$(mktemp -d)"
    trap 'rm -rf "$BUILD_DIR"' EXIT

    echo "Building $PLUGIN_NAME from the working tree..."
    # The build script deletes builds/, it runs on a copy so the builds of the repository are kept.
    rsync -a --exclude='builds/' --exclude='temp_builds/' --exclude='vendor/' --exclude='tests/e2e/.state/' \
        "$REPO_DIR/" "$BUILD_DIR/src/"
    (cd "$BUILD_DIR/src" && bash generate-white-label.sh "$CLIENT" > "$BUILD_DIR/build.log" 2>&1) || {
        echo "The build failed, log:" >&2
        tail -30 "$BUILD_DIR/build.log" >&2
        exit 1
    }

    unzip -q "$BUILD_DIR/src/builds/"*.zip -d "$BUILD_DIR/plugin"

    if [[ -d "$PLUGIN_DIR" ]]; then
        BACKUP_DIR="$WP_PATH/wp-content/e2e-backups/$PLUGIN_NAME-$(date +%Y%m%d%H%M%S)"
        mkdir -p "$(dirname "$BACKUP_DIR")"
        mv "$PLUGIN_DIR" "$BACKUP_DIR"
        echo "Installed plugin moved to $BACKUP_DIR"
    fi

    mv "$BUILD_DIR/plugin/$PLUGIN_NAME" "$PLUGIN_DIR"
    echo "Installed $PLUGIN_DIR"
fi

php "$E2E_DIR/runner/run.php" --wp-path="$WP_PATH" --gateway="$CLIENT" ${ONLY:+--only="$ONLY"} $HEADED
