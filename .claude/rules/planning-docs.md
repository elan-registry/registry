---
paths:
  - "docs/plans/**"
---

# Planning documents (`docs/plans/`)

- Git ignores `docs/plans/` because the repository is public and these are
  private working notes. Never commit files from it. After you apply a plan
  to GitHub milestones or issues, delete it with `rm`, not `git rm`.
- **`docs/plans/README.md` is the authoritative layout, if your checkout has
  it.** It also lists the files that hold sensitive data, for example spike
  captures with member email addresses. Git ignores it, so a fresh clone does
  not have it.
- Only `README.md` and `HANDOFF.md` persist across sessions. All other files
  are scratch space for the current session or an in-progress plan.
- Layout summary for a fresh clone: `issues/issue-<NNN>-<slug>.md`,
  `features/<name>/`, `spikes/<issue>-<slug>/`, `analysis/`, `summaries/`,
  `releases/`. Only `README.md` and `HANDOFF.md`
  belong at the top level. Use `analysis/` when no other subdirectory fits.
- `summaries/` holds one folder per series: `<series>/prompt.md` (front
  matter `title`, `category`, `refresh_days`, then the regenerate prompt)
  and `<series>/<YYYY-MM-DD>.html` pages. Write a `/summary` page into its
  series folder, never at the top of `summaries/` or the repo root. Then run
  `python3 scripts/build-summary-index.py`, which rebuilds `index.html` and
  keeps the newest 3 pages per series. `summaries/health/` holds the
  `scripts/project-health.py` snapshots for the index's Project health
  section. It is not a series.
