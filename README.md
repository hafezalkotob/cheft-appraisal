# Cheft Appraisal 1.0.0

Installable Laravel package for art appraisal and independent asset registration in Cheft.

Start with **INSTALL.fa.md** for the full Persian installation guide, SMS setup, role permissions, scheduled maintenance and verification commands.

## Included

- Mobile OTP applicant portal without mandatory Cheft registration; verified existing accounts can reuse their identity.
- Multiple cases per applicant and separate declared and expert data.
- AJAX drag-and-drop private images, preserved originals, optional GD thumbnails, primary selection and ordering.
- Explicit expert assignment, server-side case authorization, information requests and draft review.
- OTP approval bound to the expert, browser session, case and stored report digest; expiration, persisted attempt limit and one-time use.
- Immutable signed report versions, public/internal note separation and applicant responses.
- Explicit asset entry with unique asset number, signed report snapshot and printable passport.
- Native Cheft settings tab, role permissions and SMS gateway credential reuse.
- Durable notification outbox, retries, uncertain delivery handling and abandoned draft cleanup.

## Requirements

Cheft `89f86c8` (or a compatible version), Laravel 13, PHP 8.4+, and the existing Cheft account/permission/settings/SMS classes. This is a Cheft module, not a generic Laravel package.

The notification scheduler is required for submission/result SMS. OTP delivery is immediate. No real SMS provider credentials are bundled.

## Data model

Module tables use the `appraisal_` prefix: applicants, cases, media, reports, otps, events, responses, assets and messages. Asset entry never deletes or replaces the appraisal case. Report snapshots and all originals must be included in backups.

## V1 boundaries

Persian forms; one assigned expert per case; approved/rejected final decision; separate authenticity field; manual unique asset numbers; browser printing. Auctions, payments, contracts, multi-stage review and dedicated PDF export are outside V1. Administrative expert identity and signature time are generated automatically. Core account creation is optional and remains a Cheft responsibility.

## Tests

Run the included feature test file from an installed Cheft project, with its testing environment configured to use a disposable database. Tests cover authorization, private images, submission, mobile login, review separation, stale revisions, OTP attempt limits/expiration/replay, asset uniqueness, applicant responses and SMS mapping/failure handling.

See **VALIDATION.md** for the actual verification performed on this release.
