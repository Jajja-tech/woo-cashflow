#!/usr/bin/env bash
# Publishes the plugin's version as a GitHub release, which offers it to every
# shop. Run by .github/workflows/release.yml after the tests, never by hand.
# Needs GH_TOKEN, GITHUB_REPOSITORY and GITHUB_SHA.
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([0-9]+\.[0-9]+\.[0-9]+)[[:space:]]*$/\1/p' woo-cashflow.php)
[ -n "$version" ] || { echo "✖ woo-cashflow.php has no Version: like 6.16.0"; exit 1; }

# The list, not the latest: an answer that fails must not look like "not there yet".
releases=$(gh api --paginate "repos/$GITHUB_REPOSITORY/releases" --jq '.[].tag_name')
if grep -qxF "v$version" <<< "$releases"; then
  echo "v$version is published already. Nothing to do."
  exit 0
fi

# Shops are offered the latest release, so a lower number must never become it.
highest=$(printf '%s\n' "$releases" "v$version" | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -1)
[ "$highest" = "v$version" ] || { echo "✖ v$version is lower than $highest, which is published"; exit 1; }

gh release create "v$version" --repo "$GITHUB_REPOSITORY" --target "$GITHUB_SHA" --latest \
  --title "$version" --notes-file "docs/releases/$version.md"
echo "✔ v$version is published from $GITHUB_SHA"
