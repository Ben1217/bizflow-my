# Finish M3, then M4: corrections

The official plan, from 28 December 2026. It replaces earlier plans where they differ. The tests it names are in [tests.md](tests.md).

Most of M3 works, and an invoice from the app became valid in LHDN's sandbox. A few planned parts are missing. They come first, and
then credit and debit notes.

**Change to the plan: no real sandbox for now.** LHDN replied on 29 December 2026 and allows the sandbox tests, but they are on hold:
nothing is sent to the sandbox until the owner allows it again. The fake server is used instead, and the open sandbox tests are marked
"on hold" in [tests.md](tests.md).

| Evening | What is built | What it shows at the end |
|---|---|---|
| Now | Merge Evening 22 | `main` works, with the fake server for now |
| 23 | Safety gaps | Registration numbers encrypted, no lost invoices |
| 24 | Invoice page gaps | Timeline, automatic refresh, notifications |
| 25 | Correct an invalid invoice | Invalid becomes valid with the same number |
| 26 | Credit notes in the app | A partial credit with correct stock |
| 27 | Debit notes, and sending both to LHDN | A valid credit note |
| Before 28 | Check an unclear cancellation automatically | The app finds out by itself what LHDN did |
| 28 | Buyer rejections and sandbox tests | M4 finished |

## What is missing from M3

| Planned | Found in the code | Fix on |
|---|---|---|
| Correct an invalid invoice and send it again | Not built. The only way out is to cancel it, duplicate it and issue a new one | Evening 25 |
| Block issuing without a MyInvois connection | No such check, so the invoice waits as Queued | Evening 23 |
| Watchdog for lost jobs | The scheduler only runs Horizon's snapshot | Evening 23 |
| Block production unless allowed | No separate switch, only the addresses decide | Evening 23 |
| `myinvois_api_logs` table | Not built | Evening 23 |
| Timeline on the invoice page | Not built | Evening 24 |
| Page refreshes while waiting | Only a button | Evening 24 |
| Notify the user about an invalid invoice | No notifications | Evening 24 |
| Production build in GitHub Actions | Not in `checks.yml` | Now |

## Now: merge Evening 22

- [ ] Look at the six screenshots, and remove personal details and QR codes. A QR code opens the invoice for anyone.
- [ ] Add the production build to GitHub Actions.
- [ ] Open the pull request, read the changes, wait for the checks, and merge.
- [ ] Update the local `main`.
- [ ] Protect `main` on GitHub: require a pull request and passing checks.
- [ ] Save the M3 checklist, this checklist and the test tables in the repository.

**Done when:** an invoice sent from `main`, not from the branch, becomes valid. The fake server is enough for now.

## Evening 23: safety gaps

Goal: protect company details and never lose an invoice silently.

- [ ] Encrypt the company's registration number, and the company details saved on issued invoices. The customer side is already
  encrypted.
- [ ] Encrypt the rows that already exist, and test this on a copy of the database first.
- [ ] Block issuing when the company has no MyInvois connection, and link to the connection page.
- [ ] Add a watchdog that runs every few minutes. It finds queued invoices with no job and submitted invoices nobody is checking, and
  starts them again.
- [ ] Let the watchdog use the existing send and check actions, so their protection against duplicates still applies. It must not
  resend an invoice that needs reconciliation.
- [ ] Refuse LHDN's production addresses unless a separate setting allows them. Keep it off.
- [ ] Add a small log of LHDN calls: which call, status and duration. Never save the body, token or secret.
- [ ] T-5: issuing with the same key but a different version returns 422. The same key and version still returns the first invoice.
  Remove the T-5 label from the five tests that check something else, but keep the tests.
- [ ] T-23: refuse a payload over 300 KB before sending, and show a clear reason.
- [ ] T-31: test the watchdog.

### Decisions for part A

Added on 28 December 2026.

- Encrypt the company TIN too, and not only the registration number and the saved company details. Its index goes, because nothing can
  search for an encrypted value.
- Encrypt both the dev and the sandbox database. Ask before starting the sandbox MySQL, and start only MySQL.
- Before encrypting, back up each database and its `APP_KEY`, and store them in separate places. Test on a copy first.
- Keep the old backups until it is confirmed that the encrypted data works, and then ask about them.
- `DemoInvoiceSeeder` may use an invented connection, but refuses to run when the app points to a real address of LHDN.
- The watchdog leaves these alone, and the app shows them as needing attention: a refused login, an invoice that needs
  reconciliation, and an invoice past one day of trying.

**Done when:** a company's registration number cannot be read in the database, and an invoice issued while Redis is stopped is sent
after Redis returns.

### Part B: missing tests, in its own pull request

Everything above is part A.

- [x] T-8 with two requests for the last unit.
- [x] T-12: waiting as long as LHDN asks does not count as a try.
- [x] T-25: a job that queries without a company set throws.
- [x] T-27: no API response and no log line contains a secret.
- [x] M-1, M-2, M-3, M-7 and M-9. Test M-9 in the calculation only, and keep the limit of 100 lines for an invoice.

## Evening 24: invoice page gaps

Goal: the user sees what happened without pressing a button.

- [x] Build the timeline from the audit log: issued, sent, submitted, valid or invalid, paid, cancelled.
- [x] Refresh the page every few seconds while the invoice is queued or submitted. Stop when there is a result or the tab is hidden.
- [x] Notify the person who issued the invoice when it is invalid, rejected or needs reconciliation. Email through Mailpit is enough
  for now.
- [x] Send each notification once, even if the job runs twice.
- [x] Show the time sent to LHDN on the PDF in UTC, with Malaysian time beside it. SB-16 needs both.
- [x] When Redis is down, "Send to LHDN" answers with an error. Show a clear message instead, and let the user try again.
- [x] When Redis is down, issuing an invoice still answers within about 2 seconds. On 29 December 2026 it took 10.6 seconds.
- [x] Make the scheduler's container log show its runs, the watchdog included. It has shown none since 27 December 2026.
- [x] Small fix of its own: while Redis is down, cancelling a valid invoice and checking a TIN probably still answer with an
  error 500. Reproduce it first, and then show a clear message, as sending does.
- [x] When LHDN answers 429 to a status check, the wait must not count as a try. Now a few of them make the next check wait up to
  an hour. Part B of Evening 23 fixed the same for sending.
- [x] Complete T-18 (31 December) and T-29 (the web page).
- [x] Complete T-16 (the notification).

**Done when:** you issue an invoice and watch it become Valid without touching the page.

## Evening 25: correct an invalid invoice

Goal: fix LHDN's complaint and send the same invoice again.

- [x] Allow correcting only an invoice that is invalid or rejected. A valid one is never edited.
- [x] Show LHDN's reasons beside the form.
- [x] Keep the same number. The sandbox accepted this in SB-8.
- [x] Let the user take the customer's and company's current details, because the mistake is often there.
- [x] In one transaction, return the stock for all old lines, take it for the new lines, calculate the totals again and save an audit
  row.
- [x] Keep the old attempt and its errors, so the history stays complete.
- [x] Refuse a correction that makes the total lower than the payments already recorded.
- [x] Complete T-11: a refused invoice can be corrected.

**Done when:** an invoice refused by the fake server is corrected, becomes valid with the same number, and the stock is right.

**Watch out for:** two people correcting it together. Use the version check from drafts.

## Evening 26: credit notes in the app

Goal: reduce a valid invoice without changing it.

- [x] Allow a credit note only for a valid invoice. It gets its own number series.
- [x] Let the user choose lines and enter a quantity or amount, with a reason.
- [x] Copy tax type and rate from the original line, not from today's tax rates.
- [x] Stop the total credit on a line from going above the original, counting every credit note that is not cancelled. Lock the
  original invoice while checking.
- [x] Ask whether the goods came back. Only then return the stock.
- [x] Reduce the invoice's balance by the credit. If it was already paid, show "Refund due". Do not build refunds yet.
- [x] Show the notes on the original invoice, and link back to it.
- [x] Add the tests T-20, T-21 and M-10.

**Done when:** M-10, T-20 and T-21 pass, crediting 6 of 5 remaining units is refused, and two credit notes made at the same moment
cannot go over the limit.

## Evening 27: debit notes, and sending both to LHDN

Goal: LHDN accepts both kinds of note.

- [x] Add debit notes with a reason. They raise the amount, have no upper limit and never change stock.
- [x] Read LHDN's credit note page and sample files first, and confirm the document type codes.
- [x] Refer to the original with its LHDN document ID and our invoice number.
- [x] Reuse the existing send, check, retry and reconciliation code. Do not write a second version.
- [x] T-22: compare the documents with reviewed JSON files: invoice, credit note, debit note, exempt line and line discount.
- [x] Create a PDF for each note, with the original invoice number on it.
- [x] Refuse to cancel an invoice that still has an active note, and list those notes.
- [x] A note that LHDN refuses still counts until the user cancels it. The page of the note and the page of the invoice both say
  clearly that LHDN refused it, and what to do next: cancel it, and then issue a new one. Test exactly that.

**Done when:** a credit note becomes valid in the sandbox (SB-11), and cancelling its invoice is refused (SB-10). Both sandbox tests
stay open: no sandbox submissions until the owner allows them again. Until then the fake server stands in for LHDN.

## Small task before Evening 28: check an unclear cancellation automatically

Goal: the 72 hours never run out unnoticed because LHDN gave no clear answer.

Before this, the app looked once, right after the unclear answer. After that, only the user could find out with "Check with LHDN".

- [x] Let the scheduler check invoices, credit notes and debit notes with an unclear cancellation, from 2 minutes after the request.
- [x] Reuse `SettleCancellation`, which only reads at LHDN. Never send the cancellation again automatically.
- [x] When LHDN cancelled it, finish the cancellation in the app. When it is still valid, clear the request and tell the user to cancel
  it again before the deadline.
- [x] Wait longer between checks when LHDN or Redis is down, and stay within the limits of LHDN.
- [x] Change the text on the invoice and note pages, which now says that the app does not check by itself.
- [x] Test it with the fake server: cancelled, still valid, no answer, and two checks at the same moment.

How it works now:

- The checks come 2, 4, 8, 16, 32 and 64 minutes after the request, and then every hour. They stop 24 hours after the deadline.
- Each company asks about at most 5 documents a minute. LHDN recommends at most 300 of these requests a minute for each client ID
  (https://sdk.myinvois.hasil.gov.my/einvoicingapi/06-get-submission/, read 2027-01-01).
- The person who asked to cancel gets an email when it is still valid, 12 hours before the deadline when there is no answer, and when the
  app stops. Somebody who left the company is replaced by the person who issued the invoice. Each comes once for each request.
- Whoever got one of the last two also hears when it turns out to be cancelled, so that they do not issue a note that is not needed.
- Nobody gets an email about what they just found out themselves with "Check with LHDN".

**Done when:** a cancellation whose answer was lost is settled without a click.

## Evening 28: buyer rejections and sandbox tests

Goal: finish M4 with recorded facts.

- [ ] Check valid invoices inside the 72 hours for a buyer's request to reject. Save the time and notify the user.
- [ ] Let the user accept the request by cancelling in the normal way.
- [ ] Click the real Cancel button in the sandbox (SB-9). So far only a script used that route.
- [ ] Run SB-12 to SB-16: two workers, a killed worker, a cleared token, a burst of 30, and just after midnight.
- [ ] Run SB-3 and SB-4 when there is a test buyer.
- [ ] Update the findings file, the fake server and the README, then record the demo video.

**Done when:** every SB test is marked done, or open with a reason.

**Watch out for:** a buyer's rejection needs a second sandbox account. Without one, test it with the fake server and say so.

## Tests that are fine as they are

- T-6 uses 8 requests at once, because the test is repeated ten times.
- The backend tests simulate LHDN's answers instead of calling the fake server.
- T-15 repeats the request after a minute, and not at once.
- T-30 is checked by two tests.

## Known flaky test

- `suggests unit codes, and leaves room to type a name instead of a code`, in `apps/web/tests/product-pages.test.ts`. On 31 December
  2026 it failed once while the backend tests, the web tests and a build all ran at the same time on one computer. It passed when the
  web tests ran again without that load. Not fixed yet. If it fails, run the web tests again on their own.

## What not to build yet

| Leave out | Comes in |
|---|---|
| Dashboard, reports, audit log screen | M5 |
| Login, roles, company switcher | M6 |
| Public server | M7 |
| Digital signature, refund notes, consolidated invoices | M8 or later |

## If we fall behind

Move debit notes and buyer rejections to the end. Do not cut Evening 23 or 25: one protects registration numbers, and the other fixes
a dead end that real users will reach.
