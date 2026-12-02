# Changelog

## 0.3.2 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## Unreleased

- Claim incoming operations transactionally before invoking collection
  handlers, preventing concurrent duplicate execution and persisting typed
  conflict/rejection outcomes atomically.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.
