# Working rules — Cashflow project

These are standing instructions from the user. Follow them without exception.

## Communication
- **Never estimate anything.** No time/effort/size/day estimates, no "roughly N",
  no speculative numbers or ranges. If something is unknown, verify it or say it is
  unknown — do not guess.
- **Never present a SQL command without a plain-words explanation first.** Before (or
  alongside) any SQL, explain in simple language exactly what it does and the intention
  behind it. This applies to reads and writes.
- **Diagnostic/fix responses use this exact format, in plain words:**
  ```
  Diagnose:
  Evidence:
  The Fix:
  ```

## Workflow
- Work happens on the branch the session was given, in each repo (cashflow-backend,
  cashflow-frontend, woo-cashflow). If none was given, ask the user. Do not push to other
  branches without explicit permission.
- On the user's signal **"MRS"**: merge the work branch into `main` and resync.
- Do every Supabase / production-data task **only with the user's explicit permission**,
  one action at a time. Never mutate prod data without showing a dry-run first.

## Repos
GitHub owner: Jajja-tech.
- cashflow-backend: Node/Express API and SQL migrations (pending files in `/migrations`
  are applied when the server starts).
- cashflow-frontend: React/Vite frontend (old name: cashflow-pk).
- woo-cashflow: WordPress/WooCommerce PHP plugin (this repo).
- cashflow-memory: project memory. Start with its `CLAUDE.md`.

## This repo
- Tests: `./tests/run.sh` (needs PHP).
- Shipping a version: `docs/releasing.md`. Stores are offered published GitHub releases.
