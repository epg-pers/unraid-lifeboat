# Contributing

## Workflow

1. Branch from `main`. One concern per branch.
2. Open a pull request. CI must pass.
3. Every pull request gets an independent review against the checklist below before it merges.
4. Squash-merge. The commit subject says what changed and why, in the imperative.

## Standards

- **PHP:** `declare(strict_types=1)`, PSR-12, PHPStan level 6 with no baseline. Classes are `final`.
  Anything that touches the system (processes, Docker, libvirt, notifications) sits behind an
  interface in `lib/System/` so it can be faked.
- **JavaScript:** no build step, no framework. Text reaches the page through `textContent` only.
  Pure logic goes in `assets/util.js` so it can be unit tested.
- **Tests come with the change.** A bug fix starts with a test that fails.
- **No new runtime dependencies** without a written reason: the plugin runs as root on a NAS.
- **Documents change with the code.** Every change, however small, includes a look through
  `README.md` and `docs/` for anything it makes untrue or leaves out: the feature list, the limits,
  install steps, `DESIGN.md`, `RESTORE.md`, `TESTING.md`, `SECURITY.md`, `THIRD-PARTY.md`. If the
  interface changed, redraw the pictures with `dev/screenshots/render.sh`. The update goes in the
  same pull request, not a later one.
- **Nothing merges on a red or unfinished check.** `main` requires every CI job to pass, for
  administrators too. After each push, look at the result before doing anything else; a failure
  is the next thing to fix, not something to come back to.
- **Comments say why,** not what. No commented-out code.
- **User-facing text** is plain English, says what happened and what to do next, and never blames.

## Review checklist

- [ ] Does it do what the description says, and nothing else?
- [ ] Can a failure leave a container stopped, data half-restored, or a lock held?
- [ ] Is every value from the browser validated on the server before it reaches a path or a command?
- [ ] Are commands run without a shell, with arguments as a list?
- [ ] Could a secret end up in a response, a log line or the job state?
- [ ] Is there a test that would fail if the change were reverted?
- [ ] Are error messages something a person can act on?
- [ ] Is anything claimed in the docs that the code does not do?
- [ ] Does the README or any document need updating because of this change, and was it done here?

## Releasing

1. Set `plugin/src/usr/local/emhttp/plugins/lifeboat/VERSION` (date based: `YYYY.MM.DD`, with a
   letter suffix for a second release on one day).
2. Add the release to `CHANGELOG.md` and to the `<CHANGES>` block in `plugin/lifeboat.plg.in`.
3. Tag the commit with the version. CI builds the package and the `.plg`.
