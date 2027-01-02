# Test tables

The original test list for InvoiceDesk. When a test in the code has the same number but checks something else, this list is right.

## T: behaviour tests

| ID | Area | Case | Level |
|---|---|---|---|
| T-1 | Issue | A draft with all data issues, gets a number, deducts stock and queues one job | Feature |
| T-2 | Issue | Missing buyer phone blocks issuing and names the field | Feature |
| T-3 | Issue | A stale `version` returns 409 and changes nothing | Feature |
| T-4 | Issue | Same `Idempotency-Key` twice returns the first response and one document number | Feature |
| T-5 | Issue | Same key with a different body returns 422 | Feature |
| T-6 | Numbering | 8 parallel issues for one company produce 8 distinct numbers with no gap | Concurrency |
| T-7 | Numbering | Two companies number independently | Feature |
| T-8 | Stock | Two parallel issues for the last unit: one succeeds, one is refused for insufficient stock | Concurrency |
| T-9 | Stock | Cancel reverses the movements and on-hand returns to the old value | Feature |
| T-10 | Submit | Fake server accepts, then validates: the document ends `valid` with UUID and long ID | Feature |
| T-11 | Submit | Fake server refuses a document: the reason is stored and the invoice can be corrected | Feature |
| T-12 | Submit | Fake server returns 429 with a waiting time: the job is released and no try is used | Feature |
| T-13 | Submit | The fake hangs after reading the request: the attempt stays `pending`, the next run reconciles, and the fake sees one document | Feature |
| T-14 | Submit | A `pending` attempt that was sent exists when the job starts: the job searches first and does not send blindly | Feature |
| T-15 | Submit | 401 on the first call: one login, one repeat, success | Feature |
| T-16 | Submit | When automatic tries run out, the invoice shows a clear problem, can be sent by hand, and the user is notified | Feature |
| T-17 | Submit | Two workers start the same document together: the fake sees one request | Concurrency |
| T-18 | Time | Sent at 16:30 UTC on 31 Dec: payload date is 31 Dec UTC, PDF shows 1 Jan Malaysian time | Unit |
| T-19 | Cancel | Inside the window succeeds; at 72 h plus one second the action is refused locally | Feature |
| T-20 | Cancel | An invoice with an active credit note cannot be cancelled | Feature |
| T-21 | Notes | Credit note against a document that is not `valid` is refused | Feature |
| T-22 | Builder | Golden files: invoice, credit note, debit note, exempt line, line discount, each compared with a reviewed JSON file | Unit |
| T-23 | Builder | A payload over 300 KB is refused before sending | Unit |
| T-24 | Tenancy | Route walk: every company route answers 404 to a non-member | Feature |
| T-25 | Tenancy | A job that queries a tenant model without a company set throws | Unit |
| T-26 | Roles | Each role against each endpoint gives the expected 200 or 403 (M6) | Feature |
| T-27 | Secrets | After saving credentials, no API response and no log line contains the secret | Feature |
| T-28 | Export | A customer named `=HYPERLINK("x")` appears in the CSV with a leading apostrophe (M5) | Feature |
| T-29 | Output | A description containing `<script>` is escaped on the page and in the PDF | E2E, Feature |
| T-30 | Poll | `in progress` three times, then `valid`: the schedule advances and stops | Feature |
| T-31 | Watchdog | A `queued` document with no job is dispatched again once | Feature |
| T-32 | Reconcile | Fake has the document: UUID adopted, no second submission. Fake does not have it: it is sent once more | Feature |
| T-33 | Auth | The application refuses to start when `APP_ENV` is production and the development login is on | Feature |
| T-34 | Auth | With real login on, every route except login, password reset and health answers 401 without a session | Feature |
| T-35 | Dashboard | The sample invoices give the amounts that were worked out by hand, and no other company counts | Feature |

T-29 has a web test and a PDF test, and was checked by hand in a browser on 29 December 2026. A full E2E test is still open,
because the project has no browser tests yet.

T-11, T-14, T-16 and T-32 are worded to match the statuses in the code (`rejected`, `needs_reconciliation`).

## M: money tests

| ID | Case | Expected |
|---|---|---|
| M-1 | The worked example from the design | Net 183.37, tax 16.34, incl 199.71, adjustment -0.01, payable 199.70 |
| M-2 | Tax on a single line of 0.005 | 0.01 (half up, not banker's rounding) |
| M-3 | Quantity 3.3333 times price 0.9999 | Rounded once per line, then summed |
| M-4 | Totals ending in .01, .02, .03, .04, .06, .07, .08, .09 | Payable ends in .00, .00, .05, .05, .05, .05, .10, .10 |
| M-5 | Payable already ending in .05 | Adjustment 0.00 |
| M-6 | Line discount equal to the line gross | Line net 0.00, tax 0.00, no negative values |
| M-7 | Mixed tax types (6%, 10%, exempt, zero-rated) on one document | One tax subtotal per type |
| M-8 | Exempt line without a reason | Issue blocked |
| M-9 | 200 lines of 0.01 | Sum equals 2.00; no float drift |
| M-10 | Credit note for half of a line | Quantity and amount limited to what the original still allows |

## SB: sandbox tests

Status on 31 December 2026. The open tests are on hold: no sandbox submissions until the owner allows them again. LHDN replied on
29 December 2026 and allows these tests, but that does not end the hold.

| ID | Scenario | Expected result | Status |
|---|---|---|---|
| SB-1 | Test connection with correct credentials | Success; token cached for about an hour | Done |
| SB-2 | Test connection with a wrong secret | LHDN's error shown, the secret never echoed | Done |
| SB-3 | Invoice with 3 lines and mixed tax types | Valid; long ID stored; QR link opens | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-4 | Customer with an invalid TIN | Invalid, with an error naming the buyer TIN | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-5 | A mandatory field removed | Rejected or invalid, with the error list shown | Done with an empty city (`CF340`) |
| SB-6 | Totals deliberately off by one sen | Record whether LHDN tolerates it | Done: accepted |
| SB-7 | Line discount mapped in each candidate way | Record which mapping validates | Done: all valid |
| SB-8 | Resubmit an invalid document under the same number | Record whether it is accepted | Done: valid |
| SB-9 | Cancel inside the window, with the real button | Cancelled; stock reversed | Open, on hold: no sandbox submissions until the owner allows them again (a script did it once) |
| SB-10 | Cancel an invoice that has an active credit note | `ActiveReferencingDocuments` handled | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-11 | Credit note referencing a valid invoice | Valid | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-12 | Two workers submit the same document at once | One submission | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-13 | Kill the worker right after the request is sent | Reconcile finds the document; no duplicate | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-14 | Clear the token cache mid-run | One new login, call succeeds | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-15 | Burst of 30 submissions | 429 answers handled; none lost | Open, on hold: no sandbox submissions until the owner allows them again |
| SB-16 | Submit just after midnight Malaysian time | Payload uses the UTC date; PDF shows both times | Open, on hold: no sandbox submissions until the owner allows them again |

## X: extra sandbox tests

These were written when the SB list was missing, and were called SB-1 to SB-5 until 2026-12-28. The results are in
[lhdn-findings.md](../lhdn-findings.md).

| ID | Test | Status |
|---|---|---|
| X-1 | TIN check of a customer | Open, on hold: no sandbox submissions until the owner allows them again |
| X-2 | Invoice to a named buyer with several taxes | Open, on hold: no sandbox submissions until the owner allows them again |
| X-3 | General public, with mixed classifications | Done |
| X-4 | The status while LHDN is validating | Done |
| X-5 | Cancelling a valid invoice with a script | Done |
