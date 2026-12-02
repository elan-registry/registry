# Elan Registry v2.35.0 Release Notes

**Release Date:** December 2, 2026
**Type:** Minor Release - Correct Chassis Data and Cited Sources

An owner or researcher sees correct chassis numbers, car photos that load, and the book that each registry rule comes from.

## User-Facing Changes

- An owner whose car was verified before the latest email can confirm it again from the link. ([#2754](https://github.com/elan-registry/registry/issues/2754))
- Old login and password reset bookmarks now open the current pages. ([#2773](https://github.com/elan-registry/registry/issues/2773))
- A new Bibliography page in Technical Reference lists the books that the registry cites. ([#2638](https://github.com/elan-registry/registry/issues/2638))
- A new photo with the same file name as a stored photo keeps the order that the owner chose. ([#2665](https://github.com/elan-registry/registry/issues/2665))
- A removed photo in a car's update history now shows a placeholder, not a broken image. ([#1817](https://github.com/elan-registry/registry/issues/1817))

## Admin-Facing Changes

- The system log now records each request for a missing car photo. ([#1966](https://github.com/elan-registry/registry/issues/1966))

## Issues Resolved

- [#2754](https://github.com/elan-registry/registry/issues/2754) — The verify link shows the confirm form for a car verified before the latest email.
- [#2773](https://github.com/elan-registry/registry/issues/2773) — The legacy `/login.php` and `/forgotpass.php` URLs redirect to the current pages, not a 404.
- [#2638](https://github.com/elan-registry/registry/issues/2638) — A bibliography page lists each cited book once, and two other pages link to it.
- [#2665](https://github.com/elan-registry/registry/issues/2665) — A new photo keeps the place the owner gave it, even when its file name matches a stored photo.
- [#1817](https://github.com/elan-registry/registry/issues/1817) — The car history panel shows a placeholder for a removed photo and does not request the file.
- [#2637](https://github.com/elan-registry/registry/issues/2637) — The maintainer corrects 8 stored chassis numbers that have a format slip, by hand.
- [#1966](https://github.com/elan-registry/registry/issues/1966) — A missing car photo under `/userimages/` now writes a `PageNotFound` log row.
