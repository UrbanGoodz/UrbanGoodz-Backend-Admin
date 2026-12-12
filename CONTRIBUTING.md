# Contributing

## Backend deploys come only from `main-prod`

`main-prod` is the trunk. Every release is built from it, and every fix lands on it
(directly or via PR). `claude/post-r4-fixes` is retired for deploy purposes: it predates
the Gate-Legacy-Rental-API feature (middleware, config flag, `bootstrap/app.php`
registration, one migration, two test files) that is live in production, and a release
built from it would silently remove that feature. `main-prod` was rebuilt from
`prod/snapshot-20261209` (the real production state) with the later fixes cherry-picked
on top, specifically to carry both forward.

See `docs/qa/SAFE_DEPLOY_PLAN.md` for the deploy procedure.
