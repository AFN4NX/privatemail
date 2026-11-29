# PrivateMail remediation release candidate

## A. Changes and evidence

This update was built from the uploaded archive and reviewed against all 27 findings. Its source tree excludes actual configuration files, SQLite databases, session records, backups, keys, test mail and host binaries. The priority fixes address release disclosure and accidental overwrites, TLS policy, mailbox-generation changes, unacknowledged flag writes, lost forward UID windows and external expunges.

Forward sync now checkpoints a bounded sequence window using actual UIDs. A committed checkpoint and the SQLite writes it covers share a transaction. A partial network read or a changing mailbox cannot commit a partial window. Older mail uses an independent backward cursor. A rolling review repairs previously indexed ranges, including gaps left by the previous implementation. This can require several refresh intervals. Account probes take their lock before logging in and share their retry time. The app uses short-lived PHP requests and polling throughout.

## B. Remaining issues and operational work

* C1, H1, H8. A clean release cannot revoke credentials or copies of the original archive. Rotate the provider password, update the stored connection, change the PrivateMail password and revoke old sessions. Existing local config files retain their original values, including any plaintext fallback. After confirming the new login works, remove the old fallback. After converting a legacy mailbox to managed storage and verifying recovery, retire the old plaintext config. No external account was accessed.
* H2, H3, H6, H7. Repair is incremental. A mailbox changing during every fetch window, or a repeatedly failing message body, can delay that window. Backoff preserves the last committed cache. Connection and operation timeouts cannot interrupt a single extension call at the aggregate scheduling deadline. Multi-process fairness, fault injection mid-command and long-running load still need host testing.
* M2. The current browser sends a small cursor and inserts older rows incrementally. The legacy delivered-ID endpoint remains available for existing clients. The loaded DOM still grows with history. A changed mailbox revision can reset an expanded history view to its first page. 
* M4, M10, M15. Delivery metadata can be ambiguous. The recipient filter still stores one inferred original recipient. The message model still records one sender; inline forwards and named attachments are deliberately excluded from outer-body selection. An explicit per-account Trash name supports localized providers. Automatic discovery falls back to known folder names. A connection loss during a move needs source and destination inspection before retry.
* M13, M14, L1. PHP 8.2.32 was exercised. Use a supported host build with security updates and the required extensions. Actual host versions, PHP 8.4 extension compatibility, reverse proxy, front-end TLS and package advisories for your server remain unverified. Backup processing still decodes bounded files in memory. Public legacy helpers are retained for compatibility. The device/session forms still share some duplicated markup.

## C. Deployment and security verification

**Existing installation.** Back up your live database consistently, including WAL state, configuration and private storage. Extract this ZIP into the existing source root. Archive entries do not overwrite config/app.php, config/imap.php, config/domains.php, SQLite, sessions or accounts.key. First request performs the versioned schema upgrade. For rollback, restore the matching pre-update database and source together. Confirm login, mailbox selection and that the indexed message count converges.

**New installation.** Point the domain at the application root. When `PRIVATEMAIL_PRIVATE_DIR` is omitted, the complete installation is self-contained in that domain folder, so sessions, storage, database, config and the setup token stay beside the application. For example, Laragon uses `D:\laragon\www\privatemail\storage\setup-token.php`, while cPanel may use `/home/username/public_html/privatemail/storage/setup-token.php`. The shipped deny rules must remain enabled, and Nginx or another web server needs equivalent rules for `storage`, `config`, `database`, `app` and `tests`. A deployment may override the location with an absolute `PRIVATEMAIL_PRIVATE_DIR` outside all served roots for stronger isolation. PHP must be able to create the directories. Setup asks for the first owner password. To relocate existing data, stop writers and migrate the complete database/config/storage tree consistently; check any explicit DB_PATH points to its migrated location.

**HTTPS.** Normal public requests require HTTPS. Secure cookies and the setup page use the same scheme decision. Behind an HTTPS-terminating proxy, set PRIVATEMAIL_HTTPS=1 in trusted server configuration only after ensuring that the upstream application is accessible exclusively through that HTTPS edge. A direct local PHP development server permits loopback HTTP. On legacy deployments enforce denies on app, config, database, storage and tests in the web server. Apache needs enabled overrides or equivalent virtual-host rules. Nginx needs equivalent location rules. Do not expose tests as public executable endpoints. Verify with inert marker files. Authentication, account passwords, server keys, backup passwords and mail data should never be added to release artifacts.

**Transport and writes.** Mail connections require an approved IMAP specification and explicit TLS with certificate checking. No certificate bypass was used in tests. The test TLS trust store is generated temporarily. Explicit read/unread writes verify flags through a separately opened connection. GET reader requests no longer mark mail read as a side effect. HTML rendering and existing CSRF checks were retained.

## D. Executed verification

| Check | Result |
|---|---|
| PHP syntax on every shipped PHP file; Node syntax on all shipped browser/worker JS | Passed |
| Fresh SQLite schema and wizard; three unsafe mailbox specifications; atomic duplicate rollback; alias lookup; encrypted round trip; stale preview token | Eight checks passed with PHP 8.2.32 and PDO SQLite |
| Isolated TLS Dovecot IMAP with PHP's native extension | Empty inbox, initial mail, 70-arrival burst, repeat sync, confirmed read, external expunge, bulk read, named attachment and Base64 zero, full footer recipient, backward repair, stale local ID after generation rebuild passed |
| Availability | A closed local port and an immediate second status poll passed stale-status and shared-backoff checks |
| Headless Chromium against the PHP web entry points | Login, empty inbox, no-domain builder, settings, single random draft advancement, and exact bulk preview/success addresses passed |
| Encrypted backup with 50,000 synthetic aliases and a 128 MiB PHP memory limit | Export, encrypt and decode passed. Peak PHP allocation was 74,727,424 bytes. This workload did not exercise Replace at that size. |
| Release integrity | ZIP CRC, forbidden entries, original-file protection, asset references and fixture exclusion passed. An isolated upgrade of a copy of the supplied populated database preserved message IDs, UIDs and subjects, alias rows, account rows and domain rows |

Run `php tests/regression.php` for the local database and application checks. On Linux with PHP IMAP, Python 3, OpenSSL and Dovecot 2.3 installed, run `sh tests/run-imap.sh` for the isolated IMAP checks. The fixture uses a temporary Maildir and preauthenticated Dovecot behind a local, verified TLS listener. It tests protocol operations, not provider password authentication. Real expired credentials, CA mismatch at the production endpoint, large-scale mobile rendering, concurrent configuration changes and interrupted Trash moves have not been signed off.

## E. Modified-file record

Each file below is relative to the ZIP root. PHP and JS files received syntax checks. The last column identifies additional execution or the limit of verification.

| File | Finding and reason for change | Side effect and verification |
|---|---|---|
| app/Runtime.php | C1/H8. Central private-path and transport selection | Fresh installations may need directory provisioning. Exercised through setup, CLI and browser. |
| config/app.example.php | C1/H1. Bootable template without a shipped owner password | New installs enter ownership setup. Fresh wizard check passed. |
| bootstrap.php | H8/M11/L1. Enforce transport before sessions, resolve safe config, gate schema work by version, unify cookie lifetime | First request migrates; subsequent requests take the fast path. Browser login and fresh schema passed. |
| setup.php | H8/M13. Check actual private directories, shared HTTPS policy and ctype | Host must enable declared extensions. Static and runtime bootstrap checks. |
| app/SetupService.php | C1/H8. Keep claim token and locks under resolved private storage | Existing default paths preserved. Fresh setup state checked. |
| app/SettingsService.php | M9/M10. Validate transport, accept Trash setting and resolve legacy config | Unsafe manual specs are rejected. Three negative cases passed. |
| app/MailboxEditorView.php | M10. Per-account optional Trash folder | Managed accounts can set a provider-specific name. Settings page rendered in Chromium. |
| app/MailboxRegistry.php | H7/H8. Resolve private keys/locks/config and reset backoff after account edit | Saved connections can be probed immediately. Fixtures exercised registry and encryption. |
| app/MailService.php | H2–H6, M1, M3–M5, M9–M10, M15. Separate forward/backward cursors, reconcile UID windows, verify mutations, bound MIME selection and avoid retained bodies | Additional flag-verification connection and bounded repair work. Native IMAP fixture covered core paths; interrupted moves unverified. |
| app/MultiMailbox.php | H7/M7. Shared probe lock, cooldown, backoff, account rotation and explicit stale status | Secondary tabs use cached state. Outage tests use a closed port. |
| app/Database.php | H3/H5/M2/M8/M11/M12/M14. Versioned migration, revisions, locked row lookup, history cohorts, atomic insert and paged alias queries | Schema adds triggers, indexes, revision table and per-row summary version. Fresh schema, batch rollback, backup and IMAP tests. |
| app/Security.php | M5. Substitute invalid UTF-8 and return valid JSON if encoding fails | API text can show a replacement character. Invalid-byte case executed. |
| index.php | M6/M7/H5. Read-only initial list, explicit reader selection, consistent count/revision | Desktop JS still opens the first visible reader; mobile list does not automatically mark it. Browser empty-inbox check. |
| api/inbox.php | H3/M7. Return revision, cache count and active-row existence | Additive response fields. PHP syntax and page integration reviewed. |
| api/message.php | H4/H5/M6. Recheck selected row under lock and return its read status | GET no longer mutates server flags. Mutation covered by IMAP tests. |
| api/message_actions.php | H4/H5/M10. Revalidate row, open writable once, report configured Trash correctly | Flag success requires server confirmation. Native flag test passed. |
| api/source.php | H5. Recheck local message after acquiring account lock | A stale source request fails instead of following a reused UID. Generation fixture passed at service/DB level. |
| api/older.php | M1/M2. Add bounded cursor contract and retain legacy paths | Cohorts handle newly indexed historical mail; PHP syntax and native backfill checked. |
| api/aliases.php | M8/M12/L1. Atomic batches, metadata-only mode, opt-in pagination, remove unused name generator | Legacy unpaged GET remains. Browser bulk and rollback checks passed. |
| aliases.php | M12/L2. Query one address page and offer More addresses | Requires another page action above 100. Browser builder checked. |
| app/Layout.php | M12. Bound sidebar and add full-address search/navigation | At most 100 initially listed. Browser pages rendered. |
| assets/app.js | H4/M12/L3. Remove premature read styling, paginate/search aliases and advance successful random draft | Preserves domain/mode. Single and bulk browser tests passed. |
| assets/features.js | H3/H4/M2/M6/M7. Handle revision, explicit visible read, compact cursor, incremental older rows and stale notice | Expanded history can reset after a change. Browser load and JS syntax checked; long browsing sessions unmeasured. |
| app/BackupService.php | H8/M14. Private staging, revision-based state token and capped projected alias snapshot | In-flight previews across upgrade may need regeneration. Round trip, preview invalidation and 50k export/decode passed. |
| backup.php | H8/M14/L2. Private recovery path, remove redundant validation, mask database errors, refresh JS URL | Backup service verified; browser Replace workflow untested. |
| sessions.php | L2. Align shared script URL | Syntax and asset checks passed. |
| settings.php | L2. Align shared script URL | Settings page browser check passed. |
| sw.js | L2. Match new application URLs and rotate cache namespace | Browser installs the updated static cache; syntax and asset checks passed. |
| README.md, PROJECT_DOCUMENTATION.md | H1/M13. Point to release-specific deployment and testing instructions | Historical notes retained for reference. Documentation reviewed. |
| tests/regression.php | H1/M8/M9/M11/M14. Isolated app and database regression suite | CLI only. Eight assertions passed. |
| tests/imap-fixture.php, tests/dovecot_fixture.py, tests/run-imap.sh | H2–H7, M1/M4/M5/M15. Disposable native IMAP/TLS regression suite and launcher | Requires local Dovecot 2.3 for reproduction. No provider account needed. |
| tests/.htaccess | H8. Deny web access to test files on Apache | Host override enforcement remains a deployment check. |
| REMEDIATION.md | All findings. Deployment instructions, evidence, changes and limitations | Documentation only. |

## F. Compatibility

The PHP/SQLite architecture, URLs, public settings and migration backup formats are retained. Existing data and encrypted keys stay in place during an overlay. The database upgrade adds metadata and preserves existing message IDs within the same mailbox generation. The browser retains alias previews, custom and random bulk creation, success confirmation, manual flags, encrypted migration and mobile navigation. Intentional corrections include the read-only GET behavior, rejection of unsafe IMAP transport and HTTP, and refusal to act on stale local IDs. Configure server-side HTTPS correctly before deploying behind a proxy.

## G. Assessment

The clean package, confirmed UID catch-up and server-verified flags address the highest-impact defects demonstrated in the audit. This build is a staging candidate. Production approval depends on rotation of exposed credentials, private-path and web-server checks, a backed-up upgrade rehearsal, and read/Trash tests against the actual provider. No deployment or credential rotation was performed.
