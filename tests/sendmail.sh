#!/usr/bin/env bash
set -euo pipefail
# CI fixture only. Never sends anything over the network.
umask 077
cat > "${PHURL_TEST_MAIL_CAPTURE:?capture path missing}"
