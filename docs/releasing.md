# Shipping a plugin version

Stores are offered a version when it is **published as a GitHub release**.
Merging to `main` does not ship anything by itself (see "Stores still on 6.11.0"
for the one exception).

## Steps

1. On `main`, set the new version in both places in `woo-cashflow.php`: the
   `Version:` header and `CASHFLOW_VERSION`. `tests/versionContract.test.php`
   fails if they differ.
2. Run `./tests/run.sh`.
3. Tag that commit on `main` with `v` and the same version, and push the tag:

   ```
   git checkout main && git pull
   git tag v6.12.0
   git push origin v6.12.0
   ```

4. Publish the release from that tag:

   ```
   gh release create v6.12.0 --verify-tag --latest --title "6.12.0" --notes "What changed"
   ```

   Or on GitHub: Releases, Draft a new release, choose the tag, Publish. The
   notes are what a store sees under "View details".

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

A **first install by hand** does not go through the updater. GitHub's own
"Source code (zip)" unpacks as `woo-cashflow-6.12.0`, so build the zip instead:

```
git archive --format=zip --prefix=woo-cashflow/ -o woo-cashflow.zip v6.12.0
```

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
