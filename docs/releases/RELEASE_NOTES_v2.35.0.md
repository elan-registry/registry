# Elan Registry v2.35.0 Release Notes

**Release Date:** December 1, 2026 (draft)
**Type:** Minor Release - Correct Chassis Data and Cited Sources

An owner or researcher sees correct chassis numbers, car photos that load, and the book that each registry rule comes from.

## User-Facing Changes

- An owner whose car was verified before the latest email can confirm it again from the link. ([#2754](https://github.com/elan-registry/registry/issues/2754))
- Old bookmarks to `/login.php` and `/forgotpass.php` now open the login and password reset pages. ([#2773](https://github.com/elan-registry/registry/issues/2773))
- A new Bibliography page in Technical Reference lists the books that the registry cites. ([#2638](https://github.com/elan-registry/registry/issues/2638))

## Issues Resolved

- [#2754](https://github.com/elan-registry/registry/issues/2754) — The verify link shows the confirm form for a car verified before the latest email, and records the confirmation.
- [#2773](https://github.com/elan-registry/registry/issues/2773) — The legacy `/login.php` and `/forgotpass.php` URLs redirect to the current pages, not a 404.
- [#2638](https://github.com/elan-registry/registry/issues/2638) — A bibliography page lists each cited book once. The chassis validation page and the home page footnote link to it.
- WIP: [#2665](https://github.com/elan-registry/registry/issues/2665) — fix: a new photo with the same file name as a stored photo takes the stored photo's place
- WIP: [#1817](https://github.com/elan-registry/registry/issues/1817) — fix: car-history panel renders carousels from cars_hist snapshots, 404ing on images that were since removed
- WIP: [#1966](https://github.com/elan-registry/registry/issues/1966) — fix: error/500.php's 404 skip-list drops every /userimages/ 404, so broken car images leave no trace in logs
