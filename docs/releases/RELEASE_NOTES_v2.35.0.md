# Elan Registry v2.35.0 Release Notes

**Release Date:** December 1, 2026 (draft)
**Type:** Minor Release - Correct Chassis Data and Cited Sources

An owner or researcher sees correct chassis numbers, car photos that load, and the book that each registry rule comes from.

## User-Facing Changes

- An owner whose car was verified before the latest email can confirm it again from the link. ([#2754](https://github.com/elan-registry/registry/issues/2754))

## Issues Resolved

- [#2754](https://github.com/elan-registry/registry/issues/2754) — The verify link shows the confirm form for a car verified before the current email, and records the confirmation.
- WIP: [#2637](https://github.com/elan-registry/registry/issues/2637) — fix: 8 stored chassis numbers fail validation only because of a format slip
- WIP: [#2638](https://github.com/elan-registry/registry/issues/2638) — feat: add a bibliography page to Technical Reference and cite books from reference pages
- WIP: [#2665](https://github.com/elan-registry/registry/issues/2665) — fix: a new photo with the same file name as a stored photo takes the stored photo's place
- WIP: [#1817](https://github.com/elan-registry/registry/issues/1817) — fix: car-history panel renders carousels from cars_hist snapshots, 404ing on images that were since removed
- WIP: [#1966](https://github.com/elan-registry/registry/issues/1966) — fix: error/500.php's 404 skip-list drops every /userimages/ 404, so broken car images leave no trace in logs
- WIP: [#2773](https://github.com/elan-registry/registry/issues/2773) — fix: redirect legacy /forgotpass.php and /login.php, which return 404
