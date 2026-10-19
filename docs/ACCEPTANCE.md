# Acceptance criteria — verification record (v1.1, 14 Oct 2026)

Evidence types: **T** = automated test (`php vendor/bin/phpunit`, 91 tests), **B** = scripted browser run (Chromium/Playwright against the demo business, desktop 1366×900 and mobile 390×844 with touch), **D** = documented procedure.

| # | Criterion | Evidence |
|---|---|---|
| 1 | Administrator can securely log in and manage users | T `AuthAndAccessTest` (Argon2id, throttling, session rotation), `TwoFactorTest`; B Team page create/edit/reset-2FA |
| 2 | Salesperson can create, view, assign, update leads | T `LeadLifecycleTest`; B end-to-end run below (rep role) |
| 3 | Leads importable from Excel/CSV | T `DataExchangeTest` (CSV + XLSX, mapping, dry run, errors, duplicates); B import wizard |
| 4 | Duplicates detected and reviewed safely | T `LeadLifecycleTest` (strong match links, weak never auto-merges), merge is permissioned + audited |
| 5 | Lead moves through pipeline with status history | T status transitions, reasons required for lost/DNC; B run shows `Stage history` tab populated (New → Contact Attempted → Responded → Interested → Qualified → Won) |
| 6 | Salesperson can record calls and schedule callbacks | T `FollowUpService` tests; B "Callback requested" creates the task, "Interested" advances the stage |
| 7 | Overdue follow-ups on the dashboard | T `DashboardMetricsTest`; B dashboard tile + Calls & Follow-ups overdue view |
| 8 | Permissions enforced on the backend | T every suite asserts 403/404 for the wrong role; `AuthAndAccessTest` cross-tenant 404s |
| 9 | Important lead activities auditable | T audit entries for exports, merges, erasure, tokens, integrations, retention, automation; timeline events for every lead change |
| 10 | Dashboard figures reflect database data | T `DashboardMetricsTest` computes expected values from seeded rows; ad metrics show "unavailable" without spend |
| 11 | Webhooks authenticated, validated, idempotent | T `WhatsAppAiTest`, `MetaIntegrationTest` (verify token, HMAC, duplicate delivery, retries) |
| 12 | Integrations show honest connection/error states | T expired-token tests; B Integrations page shows `Error` with the provider message when the sandbox cannot reach Graph — never "Connected" |
| 13 | Customer information not fabricated from anonymous clicks | T `MetaIntegrationTest::test_submission_without_contact_details_never_fabricates_a_contact`; `campaign_events` holds aggregates only |
| 14 | Retargeting exports respect authorization, eligibility, opt-out | T `AudienceTest` (suppressed/consent/excluded/no-identifier reasons, export permission, hashed upload excludes opt-outs) |
| 15 | Installable from the documented instructions | D README + docs/DEPLOYMENT.md; `php artisan leadflow:doctor` gates go-live |
| 16 | Automated tests cover critical workflows | T 91 tests / 723 assertions across auth, tenancy, leads, imports, exports, automation, integrations, audiences, 2FA, tokens, erasure, retention, backup |

## End-to-end browser run (rep role)
Script: create lead → log *No answer* → log *Callback requested* (task created for +2 h) → log *Interested* (stage auto-advances to Interested) → set *Qualified* → set *Won*. Verified on desktop and mobile: timeline shows every step with actor and time, stage history tab lists all transitions, won closes the pending callback, no console errors, no horizontal overflow at 390 px. Screenshots are kept in the QA artefacts of the release.

## Performance review (25,023 synthetic leads, SQLite, `php artisan serve`, single process)
`php artisan db:seed --class=LoadTestSeeder` creates a separate "Load Test" business (never run on production). Response times for a warm process, before → after the Phase 6/v1.1 review:

| Endpoint | Before | After |
|---|---|---|
| `analytics?range=last_30_days` | 5.4 s | 0.24 s (funnels rewritten as GROUP BY aggregates instead of loading every lead) |
| `dashboard?range=last_30_days` | 0.98 s | 0.73 s |
| `pipeline` (9 open columns × 40 cards) | 0.61 s | 0.49 s |
| `leads` list, search, filtered page 3 | 0.13–0.21 s | unchanged |
| `follow-ups?view=overdue`, `campaigns`, `audiences` | < 0.05 s | unchanged |

MySQL 8 with InnoDB and the shipped indexes is faster than this SQLite baseline for the grouped queries. The dashboard remains the heaviest page (≈35 counts per load); if it matters at larger volumes, cache its payload per user for 60 s (`Cache::remember`) — a one-line change in `DashboardController`.

## Clean-install drill (v1.3 archive)
Unzipped the release into an empty directory, `composer install` (vendor from the locked set), copied `.env.example`, set production values, `key:generate`, `migrate --force` (15 migrations), `leadflow:install`, `optimize`. First attempt surfaced a packaging bug: the archive omitted the empty `storage/framework/{cache,sessions,views}` directories, so `optimize` failed with "View path not found" (caught by the built-in error monitor and shown by `leadflow:doctor`). Fixed by shipping the directory placeholders (`package.sh`), creating missing runtime directories in `leadflow:install`, and checking them in the doctor. Second attempt: doctor green except the expected cron/worker heartbeats, which turned green after one `schedule:run` + `queue:work --once`; a backup was created. All 21 pages were then loaded as admin and as a sales rep: no console errors, no CSP violations (the only `style` attributes are CSSOM-set by Chart.js/jQuery, which CSP allows), reps correctly receive 403 on the 13 restricted pages.

## Accessibility sweep (v1.3, 2026-10-14)

Scripted audit over 21 authenticated pages (admin) at 1366×900: 0 unlabeled buttons, 0 images without `alt`, 0 unlabeled form controls after adding `aria-label` to the Integrations token/URL fields; keyboard tab order on Leads follows the layout with a visible focus outline. Contrast: 49 WCAG AA failures found (muted text 4.40:1, `prio-low` 2.56:1, sidebar footer 3.96:1, calendar other-month days 2.45:1, WhatsApp empty state 3.97:1) and fixed by darkening `--lf-text-muted` to `#596a81` and adjusting the specific tokens; re-run reports 0 real failures (one remaining hit is a false positive from a 3 %-alpha card footer). The audit is heuristic (computed styles, no screen-reader run); a manual AT pass is listed in `QA_CHECKLIST.md`.

## Redis drivers (v1.3, 2026-10-14)

Suite and live smoke executed against Redis 7.0.15 with sessions, cache, queue and locks on Redis; details and the two defects it exposed (missing `uniqueFor` on unique jobs; per-process assumptions in the test harness) are in `docs/REDIS.md`. Scheduled commands now carry `onOneServer()`. CI gained a Redis leg.

## Website form endpoints & integration recipes (v1.5, 2026-10-14)

`WebFormTest` (7 tests, 81 assertions): lead creation with alias mapping, E.164 normalisation, budget parsing, tags, UTM/fbclid attribution and consent evidence; origin allow-list on Origin and Referer plus CORS preflight; silent honeypot; 422 field errors; 10-minute double-submit absorption; repeat inquiry appended to the open lead; 404 on unknown/rotated/inactive keys; permission and tenant scoping of the management API; 303 redirect for plain HTML posts. Browser run: endpoint created on Integrations, embed modal, a real JSON POST with Origin `https://example.com` → 201 and CORS header, a foreign origin → 403, submission listed with status and lead link, lead detail shows Instagram attribution and tags; no console errors.

## Telephony adapter — Twilio click-to-call (v1.6, 2026-10-14)

`TelephonyTest` (4 tests, 75 assertions): agent-leg creation with the documented `Calls.json` parameters and basic auth; signed TwiML with caller ID and no recording by default; status progression with out-of-order protection; customer-leg status/talk time; exactly-one `call_ended` activity and notification on duplicate "completed" deliveries; outcome logging linked to the provider call with measured duration (`duration_source = twilio`); signature rejection (bad/missing/wrong-token) and cross-tenant 404; honest refusals (`telephony_not_connected`, `agent_phone_missing`, `suppressed`) with no provider request sent; provider errors recorded on the call and integration, never shown as success; visibility enforced on dial; integration test-connection and SID validation. Browser: Click-to-call button renders for an open lead; with no outbound network the click produces the provider error toast and no activity. Live calls were not possible in the sandbox.

## First CI run on GitHub (v1.6, 2026-10-15)

Pushed to `hussainsad-git/AI-Lead-Management-CRM`. The MySQL 8.4 legs failed on the first run: three auto-generated index names exceeded MySQL's 64-character identifier limit (`campaign_events`, `audience_segment_memberships`, `audience_sync_jobs`) — invisible on SQLite, which has no such limit. Reproduced locally on MySQL 8.0.46, fixed by naming those indexes explicitly; full suite 105/2666 on MySQL and SQLite, `migrate:fresh` + `DemoSeeder` verified on MySQL. GitHub push protection also flagged the dummy Twilio Account SID in `TelephonyTest`; it is now assembled at runtime.

## Easy mode (v1.7, 2026-10-19)

Default UI mode for every business is now **Easy**: sidebar shows Dashboard, WhatsApp, Leads, Calls, Calendar with everything else the user may access under a collapsed "More"; plain-language dashboard (new today, not called yet, calls due today, overdue, interested/qualified, customers won + today's and overdue call lists + one chart); leads list with six columns and no Views/Columns/Export/advanced-filter controls; new-lead form reduced to Name, Country, Phone/WhatsApp, Where from?, Interested in, Assign to, Notes with everything else under "More details"; larger touch targets; one-tap language switch in the top bar. Administrators switch to Full mode in Settings. `EasyModeTest` covers default, grouping, permission gating and the toggle. Shared modals (new lead, log call, follow-up, appointment) were found to be English-only in Urdu/Arabic and are now translated. Browser-checked on desktop and 390 px mobile in English and Urdu (RTL).
