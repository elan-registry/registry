# Elan Registry v2.35.0 Release Notes

**Release Date:** December 1, 2026 (draft)
**Type:** Minor Release - Correct Chassis Data and Cited Sources

An owner or researcher sees correct chassis numbers, car photos that load, and the book that each registry rule comes from.

## User-Facing Changes

- An owner whose car was verified before the latest email can confirm it again from the link. ([#2754](https://github.com/elan-registry/registry/issues/2754))
- Old bookmarks to `/login.php` and `/forgotpass.php` now open the login and password reset pages. ([#2773](https://github.com/elan-registry/registry/issues/2773))
- A new Bibliography page in Technical Reference lists the books that the registry cites. ([#2638](https://github.com/elan-registry/registry/issues/2638))
- A new photo that has the same file name as a stored photo no longer takes the stored photo's place. ([#2665](https://github.com/elan-registry/registry/issues/2665))
- The chassis error on the car form no longer shows the text `<strong>ERROR:</strong>`. ([#2665](https://github.com/elan-registry/registry/issues/2665))
- A removed photo in a car's update history now shows a placeholder, not a broken image. ([#1817](https://github.com/elan-registry/registry/issues/1817))

## Admin-Facing Changes

- The system log now records a missing car photo as a `PageNotFound` entry. ([#1966](https://github.com/elan-registry/registry/issues/1966))

## Issues Resolved

- [#2754](https://github.com/elan-registry/registry/issues/2754) — The verify link shows the confirm form for a car verified before the latest email,
  and records the confirmation.
- [#2773](https://github.com/elan-registry/registry/issues/2773) — The legacy `/login.php` and `/forgotpass.php` URLs redirect to the current pages, not a 404.
- [#2638](https://github.com/elan-registry/registry/issues/2638) — A bibliography page lists each cited book once. The chassis validation page and
  the home page footnote link to it.
- [#2665](https://github.com/elan-registry/registry/issues/2665) — A new photo keeps the place the owner gave it, even when its file name matches a stored photo.
- [#1817](https://github.com/elan-registry/registry/issues/1817) — The car history panel shows a placeholder for a removed photo and does not request
  the missing file.
- [#1966](https://github.com/elan-registry/registry/issues/1966) — A missing car photo under `/userimages/` now writes a
  `PageNotFound` log row. Other static-asset 404s still write none.
