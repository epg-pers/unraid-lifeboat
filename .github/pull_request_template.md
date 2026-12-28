## What this changes

## How it was tested

## Review checklist

- [ ] Does what the description says, and nothing else
- [ ] A failure cannot leave a container stopped, data half-restored, or a lock held
- [ ] Every value from the browser is validated on the server before it reaches a path or a command
- [ ] No secret can reach a response, a log line or the job state
- [ ] There is a test that would fail if this change were reverted
- [ ] README and every document under `docs/` were checked against this change and updated where they no longer match (features, limits, install steps, security notes, screenshots), and the changelog has an entry
