# Release validation — 1.0.1

Menu integration update: 22 tests, 133 assertions passed on the same isolated Cheft host. Both layouts compiled successfully. Tests cover permission-based menus, independent active links, account-to-portal access, and namespaces without navigation views. The new menu tests require the core navigation hooks described in UPDATE.fa.md. PowerShell is not available in this environment, so the patch script was reviewed but not executed; the equivalent hooks were applied to the test host. Browser visual inspection remains outstanding.

# Release validation — 1.0.0

Validated using an isolated copy of Cheft source commit `89f86c886e3fb7473c5344a886ad1dc46c650576`.

- PHP 8.4.1, Laravel 13.34.0, PHPUnit 12.5.37, SQLite.
- 18 feature tests, 119 assertions: passed.
- Native PHP syntax checks for package source, migration, routes and tests: passed.
- All 13 module Blade templates compiled and their resulting PHP syntax checked: passed.
- JavaScript syntax check: passed.
- Composer package validation: passed; the explicit version field is intentional for local path installation.
- Package discovery, asset publication, migration, permission registration and repeated installation: passed.
- Laravel view, route and configuration caching: passed.
- Notification maintenance command: passed.

The tests use Cheft's actual user, role, permission, settings and middleware classes. The standalone WordPress bridge dependency was omitted from the temporary test environment; no bridge integration is part of this module.

SMS mapping uses a simulated HTTP response; no real SMS was sent. OTP flow tests simulate the sender while testing the actual challenge hashing, persisted attempts, session binding and report finalization. SQLite tests do not establish MySQL concurrency performance.

Rendered view responses were verified by feature tests. Browser screenshot/drag-and-drop automation could not be completed because Chromium could not run in the execution environment; JavaScript interaction and mobile layout should also be checked during the local pilot installation.

No production database or remote Git repository was modified. The downloadable archive contains only the package, documentation and tests; temporary test fixtures and diagnostic routes are excluded.
