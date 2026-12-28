---
paths:
  - "users/**"
  - "usersc/templates/**"
  - "usersc/plugins/**"
  - "usersc/includes/**"
  - "usersc/user_settings.php"
  - "usersc/views/**"
---

# Upstream UserSpice files

These directories contain upstream UserSpice files. Do not change those
files, except for the project-owned files listed below.
(`.claude/hooks/guard-upstream-paths.sh` also blocks edits to them.)

| Directory | Status | Project-owned files and rules |
| --- | --- | --- |
| `/users/` | Upstream framework | `users/cron/` contains project logging and hook calls in `cron.php`. Cron job rules are in `pages-permissions-cron.md`. The `$GLOBALS['config']` array in `users/init.php` reads database and session values from `.env`. These values include `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME`, `SESSION_NAME`, `TOKEN_NAME`, and `REMEMBER_COOKIE_NAME`. This is project configuration. Keep all other files in `/users/` unchanged. Extend the framework through `usersc/classes/`. |
| `usersc/templates/` | Upstream templates | Project files include `customizer/file_nav_custom.php`, the `elanregistry*` and `dashboard.php` child themes, and `customizer.css`. UserSpice requires `customizer/navigation.php`, so Git tracks it. Do not edit it by hand. On a UserSpice upgrade, replace it with the upstream version (see the list below). Add navigation content to `file_nav_custom.php`. |
| `usersc/plugins/` | Upstream plugins | The project files are in `hooker/hooks/`. The project AI prompts are in `usersc/ai/`, which is not upstream. Git tracks no `sendinblue/` file. The project uses sendinblue 1.8.0 or later as upstream ships it, which includes the tags option ([UserSpice bug 2411](https://bugs.userspice.com/issue/2411/)) and the `configure.php` CSRF fix ([UserSpice bug 2412](https://bugs.userspice.com/issue/2412/)). The dev-only mock-Brevo host is set in project code (`BrevoDevOverride::applyToSdk()`), not in the plugin. |
| `usersc/user_settings.php` | Project copy of `users/user_settings.php` (UserSpice 6.2.1) | The base is the upstream copy. Project code goes only between `// ELAN: start <name>` and `// ELAN: end <name>` markers. Do not reformat upstream lines. Do not change `users/user_settings.php`. |

- To add behavior, create a custom class in `usersc/classes/` under the
  `ElanRegistry\` namespace. Do not change files in `/users/`.
- To add footer content, add JavaScript to `usersc/includes/footer.php`.
  UserSpice includes this file after it renders the footer.
- To add header or navigation content, edit
  `usersc/templates/customizer/file_nav_custom.php`.
- The project overrides these upstream pages with `usersc/` copies:
  `login.php`, `join.php`, and `account.php`.
  UserSpice serves the `usersc/` copy, so an upstream fix to the
  `users/` page does not reach the site. On each UserSpice upgrade, diff
  each of these upstream pages between the old and the new version. Then
  port each change into the `usersc/` copy by hand.
  These files in `usersc/views/` also override the file with the same name in
  `users/views/`, so diff them in the same way: `_join.php`,
  `_forgot_password.php`, `_forgot_password_sent.php`,
  `_email_template_forgot_password.php`, `_email_template_verify.php`, and
  `_email_template_verify_new.php`.
- Upgrade `usersc/user_settings.php` in two steps. First, copy the new
  upstream `users/user_settings.php` over it. Second, apply the
  `// ELAN: start <name>` to `// ELAN: end <name>` blocks again. Do not
  port upstream changes by hand. Some blocks replace upstream lines, so
  delete these lines from the new copy: the `users/includes/template/prep.php`
  require (`header`), the Gravatar `<aside>` and the `<main>` tag (`no
  profile picture`), the `SET_GRAVITAR` notice (`no profile picture notice`),
  the username row (`no username field`), the two show-password buttons
  before their inputs, and the `$user->update()` call that writes the new
  password (`keep email link`).
- Diff these other `usersc/` copies of upstream files on each upgrade too:
  `usersc/includes/system_messages_header.php`,
  `usersc/includes/system_messages_footer.php`,
  `usersc/includes/user_manager_columns.php`,
  `usersc/templates/customizer/navigation.php`, and
  `usersc/oauth_server/login_forms/default_login.php`. For the last two,
  take the upstream version.
- Update the core on a host before you deploy code that you ported to the new
  core. The ported code can depend on the new core.
- The admin updater overwrites files that Git tracks. On 6.2.1, it
  overwrote `users/cron/cron.php` and `users/cron/sample.php`. After each
  update, run `git status` and `git diff`, and restore these files. On a
  host, the deploy checkout restores them. Verify them against the deployed
  tag.
- Do not add `users/cron/refresh_cloudflare_ips.php` as a job in Cron
  Manager. `cron.php` does not define `US_CRON_RUNNER`, so the gate in that
  file can stop all later cron jobs.
- Do not use the SpiceShaker "Reload" button on the Customizer template. The
  store copy (3.1.1) was older than the installed copy (3.1.2). A reload
  removes the `child_theme` path guard in `customize.php`.
- `users/init.php` also has one project line outside the config array:
  `ini_set('session.use_strict_mode', '1')`. Upstream sets it in
  `init.example.php`, not in an existing `init.php`. Keep it after each
  upgrade.
- An upgrade that rebuilds the `users` table drops the
  `users_delete_capture_addresses` trigger. After each upgrade, run
  `SHOW TRIGGERS LIKE 'users'`. If the trigger is missing, recreate it from
  migration `20261023000000` (see `docs/development/DATABASE.md`).
- A finding in a gitignored upstream file cannot be fixed in this repo (the
  fix does not deploy, and the next UserSpice update overwrites it). Report
  it upstream.
