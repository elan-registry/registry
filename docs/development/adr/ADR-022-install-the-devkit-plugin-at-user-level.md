# ADR-022: Install the devkit Plugin at User Level

## Status

Accepted. Supersedes
[ADR-021](ADR-021-trust-the-devkit-plugin-on-a-protected-tag.md).

## Date

2026-12-16

## Context

ADR-021 pinned the `flow` plugin to a devkit release tag in
`.claude/settings.json`. New plugin code then came only through a reviewed
Registry PR.

Facts that changed or that ADR-021 did not know:

- Claude Code keeps one `devkit` marketplace entry for each machine. When a
  session starts, it points that entry at the `ref` of the project. A Registry
  session can therefore change the plugin version of each other repo on the
  machine, and the reverse.
- Since v1.7.0, devkit installs the plugin one time for each machine, at user
  level, on the `stable` branch. The other devkit repos have no project entry.
- `/flow:release-milestone` in devkit moves `stable` to a release commit. The
  script never forces the push.
- GitHub does not protect `stable` (checked 2026-12-16). The ruleset that
  ADR-021 uses covers only `refs/tags/v*`.

## Decision

1. Registry has no devkit marketplace entry, no `ref`, and no
   `enabledPlugins` entry for `flow` or `asd-ste100`. Each maintainer
   installs the plugins at user level. The steps are in `docs/install.md` of
   the devkit repo. (Changed 2026-12-26. devkit becomes private, so a
   contributor cannot install the plugins and does not need them.)
2. The Claude CI callers stay pinned to the full commit SHA of a release of
   [`unibrain1/ci`](https://github.com/unibrain1/ci), with the tag in a comment. They
   run with the repository secrets. (Changed 2026-12-26. Before, the shared
   workflows were in devkit.)
3. Dependabot opens the bump PR for the CI callers in its own group, with no
   cooldown. A person merges it only at a milestone boundary. Before the merge,
   a maintainer reads the `unibrain1/ci` diff between the two tags.
4. The private-path guard stays in Registry
   (`.claude/hooks/guard-private-paths.sh`). A session without the plugin must
   still block a forced `git add` of `docs/plans/` or `_noupload/`.

## Consequences

- A devkit release reaches the plugin on each machine with no Registry PR and
  no Registry review. This is the protection that ADR-021 gave and that this
  decision gives up.
- The trust moves to the devkit release process and to write access on
  devkit. The owner of devkit is also the Registry owner, so this adds no new
  person to the trust boundary.
- A person with write access to devkit can move `stable` outside a release. A
  devkit ruleset for `stable` can block a force push and a deletion.
- The plugin and the CI callers can be on different devkit versions for a
  time.
- A clone does not offer the plugin. A maintainer who wants the `/flow:`
  commands installs it. A contributor who does not use Claude Code has no
  change.

## Alternatives Considered

- **Keep the tag pin (ADR-021).** It keeps the review of plugin code. But a
  Registry session changes the version for the whole machine, and each devkit
  release needs a Registry PR for the plugin. Rejected.
- **Pin Registry to `stable` in the project settings.** The machine keeps one
  version. But the entry is a second copy of the user-level entry, and
  `/flow:setup` reports it as a conflict. Rejected.

## References

- devkit design (`docs/design.html` in the private devkit repo),
  section 7 "Versions and updates" and section 8 "The main-match rule".
- devkit issues 207 (the user-level install) and 222 (the CI caller pin).
