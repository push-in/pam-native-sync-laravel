# Changelog

## Unreleased

- **Security:** a collection handler's unexpected exception no longer reaches
  the client. Outcomes used to carry the raw message, which for a database
  error includes the SQL with its bindings, regardless of `APP_DEBUG`. Such
  exceptions are now passed to the application's exception handler and the
  outcome says only "The operation was rejected.". A migration replaces the
  messages already stored for rejected operations, which were replayed on every
  retry.
- Add `SyncRejectedException` for rejections whose message is meant for the
  client. `SyncConflictException` messages still reach the client, cut to
  1,024 bytes of valid UTF-8.
- Add the `pam-native-sync:prune` command, which applies `retention_days`
  (documented but never enforced before): it deletes older operation outcomes
  and changes superseded by a newer change of the same record, keeping every
  record's latest change. Schedule it daily.
- Add `max_payload_bytes` (default 64 KiB of JSON per operation payload).
- Add an index on `pam_sync_changes` (subject, collection, record, sequence)
  used by the prune command.

## 0.3.2 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.1.2 - 2026-08-03

- Claim incoming operations transactionally before invoking collection
  handlers, preventing concurrent duplicate execution and persisting typed
  conflict/rejection outcomes atomically.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.
