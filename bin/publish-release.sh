#!/usr/bin/env bash
# Publishes the plugin's version as a GitHub release, which offers it to every
# shop. Run by .github/workflows/release.yml after the tests, never by hand.
# Every release carries woo-cashflow.zip, the file a new shop installs. The app
# links to it as releases/latest/download/woo-cashflow.zip, so keep the name.
# Needs GH_TOKEN, GITHUB_REPOSITORY and GITHUB_SHA.
set -euo pipefail
cd "$(dirname "$0")/.."

version=$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([0-9]+\.[0-9]+\.[0-9]+)[[:space:]]*$/\1/p' woo-cashflow.php)
[ -n "$version" ] || { echo "✖ woo-cashflow.php has no Version: like 6.16.0"; exit 1; }

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
zip="$work/woo-cashflow.zip"
# The folder inside must be woo-cashflow, or WordPress installs a second plugin.
pack() { git archive --worktree-attributes --format=zip --prefix=woo-cashflow/ -o "$zip" "$1"; }

# The list, not the latest: an answer that fails must not look like "not there yet".
releases=$(gh api --paginate "repos/$GITHUB_REPOSITORY/releases" --jq '.[].tag_name')
if grep -qxF "v$version" <<< "$releases"; then
  assets=$(gh api "repos/$GITHUB_REPOSITORY/releases/tags/v$version" --jq '.assets[].name')
  if grep -qxF "$(basename "$zip")" <<< "$assets"; then
    echo "v$version is published already. Nothing to do."
    exit 0
  fi
  # From the released code, not from main, which may have moved on since.
  git fetch --quiet --depth 1 origin "refs/tags/v$version:refs/tags/v$version"
  pack "v$version"
  gh release upload "v$version" "$zip" --repo "$GITHUB_REPOSITORY"
  echo "✔ v$version was published without its zip. It has it now"
  exit 0
fi

# Shops are offered the latest release, so a lower number must never become it.
highest=$(printf '%s\n' "$releases" "v$version" | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -1)
[ "$highest" = "v$version" ] || { echo "✖ v$version is lower than $highest, which is published"; exit 1; }

# Given a file, gh keeps the release a draft until the file is up, so no shop
# owner ever meets a release without it.
pack HEAD
gh release create "v$version" "$zip" --repo "$GITHUB_REPOSITORY" --target "$GITHUB_SHA" --latest \
  --title "$version" --notes-file "docs/releases/$version.md"
echo "✔ v$version is published from $GITHUB_SHA"
