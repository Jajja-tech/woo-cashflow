# Shipping a plugin version

Stores are offered a version when it is **published as a GitHub release**.
GitHub does that itself: a new version number on `main` is tested and published
to every shop (`.github/workflows/release.yml`, `bin/publish-release.sh`). So a
version goes to `main` only after its owner said yes to that version.

## Steps

1. On a branch, set the new version in both places in `woo-cashflow.php`: the
   `Version:` header and `CASHFLOW_VERSION`. `tests/versionContract.test.php`
   fails if they differ.
2. Write `docs/releases/<version>.md`. It is what a store sees under "View
   details". `tests/publishRelease.test.php` fails without it.
3. Run `./tests/run.sh`.
4. After the yes to this version: push that exact commit to `main`. If the
   server must go first, push only when the server is live.
5. Check on GitHub that the "release" run is green and the release is there.

A push to `main` without a new version number publishes nothing. If the published
release has no `woo-cashflow.zip`, that push adds it, built from the released
code. A version lower than a published one is refused.

Stores check about twice a day. A store owner can press "Check for updates" on
the Plugins page to check at once.

## What the updater does with it

- It asks GitHub for the **latest** release. Drafts and pre-releases are never
  offered.
- The version it compares is the `Version:` header **inside the tagged code**.
  If the tag says 6.12.0 and the header says 6.11.0, no store is offered
  anything.
- If there is no release, or GitHub does not answer, nothing is offered. It
  never falls back to a tag or a branch. `tests/updateSource.test.php` checks
  this against the real library.
- "Check for updates" shows an error while the repository has no release.

## The folder name

The plugin must live in `wp-content/plugins/woo-cashflow`. An update keeps the
folder the plugin is already in, whatever the zip calls it.

A **first install** does not go through the updater. Every release carries
`woo-cashflow.zip`, built by `bin/publish-release.sh` with the right folder
name. The app's connect wizard links to the newest one:
`https://github.com/Jajja-tech/woo-cashflow/releases/latest/download/woo-cashflow.zip`.
So the name of that file must not change. GitHub's own "Source code (zip)" is
not for shops: it unpacks as `woo-cashflow-6.12.0`.

## Taking a release back

Deleting a release makes the one before it the latest again. Stores that
already updated stay where they are: an update only ever goes up. To move them,
ship a higher version.

## Stores still on 6.11.0 or older

Their updater looks for the latest release, then the highest version tag, then
`main`, and takes the first that answers. So:

- While the repository has no release and no tag, merging a higher version to
  `main` offers it to them at once, as before.
- A pushed tag alone is enough for them, before any release is published.
- Once a release exists they are offered that release. Only if GitHub fails to
  answer the release question can they still be offered a tag or `main`.

This ends for each store when it updates to the first version that has this
change.
