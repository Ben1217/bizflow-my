# M3: send invoices to LHDN

Today an issued invoice stops at “Queued”. After M3 it goes to the MyInvois sandbox, comes back as valid or invalid, and a valid one gets a working QR code. The estimate is eight evenings of two to three hours, numbered 15 to 22.

Build against the fake server first, but contact the real sandbox early. The fake server can only confirm what you already believe about LHDN.

| Evening | You build | What you can show at the end |
| --- | --- | --- |
| 15 | Connection settings and token | A green “Test connection” |
| 16 | Invoice payload | An invoice in LHDN’s format |
| 17 | Submit job | An invoice marked as submitted |
| 18 | Polling and status screen | Valid or invalid shown on the invoice |
| 19 | Errors and retries | Every failure has a clear result |
| 20 | Unknown outcomes | A killed worker never sends twice |
| 21 | TIN check and QR code | A PDF whose QR code opens LHDN’s page |
| 22 | Sandbox tests | A written record of what LHDN really does |

## Before evening 15

Clean up M2:

- [ ] Merge `fix/dialogs-closing-while-saving`, then update your local `main`.
- [ ] Update `nesbot/carbon`, and look at the high `npm audit` issue in `tar`. Run all tests after each update.
- [ ] Add the production build to GitHub Actions, because it only runs on your machine now.
- [ ] Warn the user before issuing when the text contains characters the PDF cannot print.

Get sandbox access:

- [ ] Register the company in the [pre-production portal](https://preprod.myinvois.hasil.gov.my), then register your system there as an ERP to receive a client ID and secret. Production credentials do not work in the sandbox.
- [ ] Create a separate test company in the app that matches the sandbox registration. LHDN refuses a submitter that does not match, so the fictitious demo company cannot be used.
- [ ] If you cannot get access, continue with the fake server. Say clearly in the README that it was not tested against LHDN.

Match LHDN’s current rules, from the [SDK release notes](https://sdk.myinvois.hasil.gov.my/sdk-1-0-release/) read on 26 December 2026:

- [ ] Unit codes must be on LHDN’s list. Your product form accepts any code with the right shape, so load the list and correct existing products.
- [ ] State, country, tax type and currency codes must match the published tables too.
- [ ] State code 17 is only for consolidated invoices or transactions outside Malaysia. Do not offer it for a normal Malaysian customer.
- [ ] A passport number must be 12 characters. Check how a shorter one should be sent before you add the rule.
- [ ] Payment terms are limited to 300 characters, and dates must be written as YYYY-MM-DD.

## Evening 15: connection settings and token

Goal: the app can log in to LHDN safely.

- [ ] Create the `myinvois_connections` table. Encrypt the client secret and never return it from the API.
- [ ] Create the `myinvois_api_logs` table. Record the call, status and duration, never the secret, token or body.
- [ ] Build the settings screen with the environment, client ID, client secret and a “Test connection” button.
- [ ] Keep the LHDN addresses in configuration, not in a form.
- [ ] Put every LHDN call behind one client class. Later features must not call LHDN directly.
- [ ] Save the token in Redis until shortly before it expires. Use a lock so ten jobs cause one login.
- [ ] Block production addresses unless `MYINVOIS_ALLOW_PRODUCTION` is on. Keep it off.

Done when: “Test connection” works with the fake server and the real sandbox (SB-1), a wrong secret shows a clear error (SB-2), and T-27 finds no secret in any response or log.

## Evening 16: invoice payload

Goal: turn an issued invoice into the document LHDN expects.

- [ ] Download LHDN’s sample JSON files and use them for the exact field names.
- [ ] Build the payload from the details saved at issue, not from the current customer or company.
- [ ] Use document version 1.0, which needs no digital signature. Keep signing behind an interface so version 1.1 can be added later.
- [ ] Set the issue date and time when the job runs, in UTC. Between midnight and 8 a.m. in Malaysia, the UTC date is the day before.
- [ ] Write amounts as plain decimals. LHDN no longer accepts scientific notation.
- [ ] Refuse a payload over 300 KB.
- [ ] Save reviewed example files: a normal invoice, an exempt line and a line discount. Tests compare the output with them.

Done when: the invoice parts of T-18, T-22 and T-23 pass. Credit and debit note examples wait for M4.

## Evening 17: submit job

Goal: send one invoice and record exactly what was sent.

- [ ] Create the `einvoice_submissions` table, with one row for each attempt.
- [ ] Save the attempt as `pending` before calling LHDN. If the worker dies, this row proves that something may have been sent.
- [ ] Replace the empty `SubmitInvoice` job. Lock the invoice, build the payload, save the attempt, send it, then record the answer.
- [ ] Do not keep a database lock open while waiting for LHDN.
- [ ] Add submit to the fake server, with accepted and rejected answers.
- [ ] Decide what happens to invoices that were already “Queued” before M3. Leave the demo ones alone and make new ones, so nothing is sent by surprise.
- [ ] Send one simple invoice to the real sandbox tonight. This is the quickest way to find a wrong hash or field name.

Done when: an accepted invoice becomes `submitted`, a rejected one becomes `invalid` with its errors saved (T-11), and the sandbox accepts your simple invoice.

Watch out for: `submitted` does not mean valid. LHDN checks the content afterwards.

## Evening 18: polling and status screen

Goal: the user sees the final result without asking.

- [ ] Ask LHDN for the result a short time after sending, then wait longer between tries.
- [ ] When valid, save LHDN’s document ID, long ID and validation time.
- [ ] When invalid, get the error details and show them in plain words on the invoice.
- [ ] Let the user correct an invalid invoice and send it again.
- [ ] Refresh the invoice page while a result is pending, and update the timeline and list tabs.
- [ ] Notify the person who created the invoice when it is invalid.

Done when: T-10 and T-30 pass, and you can watch an invoice change from Queued to Submitted to Valid.

Watch out for: correcting an invalid invoice may change its quantities. Stock must be corrected as well, and only once.

## Evening 19: errors and retries

Goal: each failure leads to one correct action.

| What happens | What the app does |
| --- | --- |
| Cannot connect, nothing was sent | Try again later |
| 429, too many requests | Wait for the time LHDN gives; do not count it as a try |
| 401, token expired | Log in once and repeat once |
| 400 or 403 | Stop and show the reason |
| 422, duplicate submission | Wait, then look up the invoice at LHDN |
| Timeout or 5xx after sending | Do not resend; look it up (evening 20) |

- [ ] Build these actions with the retry times from the background jobs section.
- [ ] After the last retry, set the status to `submission_failed` and offer a manual “Try again”.
- [ ] Make the fake server produce each failure on request.
- [ ] Use LHDN’s new error reference pages to write clear messages for common errors.

Done when: T-12, T-15 and T-16 pass.

## Evening 20: unknown outcomes

Goal: never create the same invoice at LHDN twice. This is the most important evening of M3.

- [ ] If an attempt is still `pending`, do not send again. Search LHDN for your invoice number first.
- [ ] If LHDN has it, save its ID and continue with polling.
- [ ] If LHDN does not have it, mark the attempt as failed and send a new one with a new issue time.
- [ ] If the search itself fails, wait. Never treat “cannot check” as “not there”.
- [ ] Confirm which search filter finds your own invoice number, and allow for a short delay before a new document appears.
- [ ] Test two workers starting the same invoice together.

Done when: T-13, T-14, T-17 and T-32 pass, and killing the worker straight after sending leaves one document at LHDN.

## Evening 21: TIN check and QR code

Goal: catch a wrong customer before issuing, and finish the PDF.

- [ ] Check the TIN with LHDN when the TIN, ID type or ID value changes. Save the result and time, and do not check again for each invoice.
- [ ] Show valid, invalid or not checked. An invalid TIN blocks issuing; a TIN that is not checked only gives a warning.
- [ ] If LHDN is unavailable, still save the customer and leave the TIN as not checked.
- [ ] Take the general-public TIN from the current [e-Invoice guideline](https://www.hasil.gov.my/wp-content/uploads/IRBM-e-Invoice-Guideline.pdf).
- [ ] Build the validation link from the portal address, the document ID and the long ID: `{portal}/{uuid}/share/{longid}`. This settles the open question in the spec: LHDN’s FAQ says to use the portal address, not the API address.
- [ ] Print the QR code only on a valid invoice. Show the UTC time that was sent with Malaysian time beside it.
- [ ] Add the check for a saved MyInvois connection to the issue step, which M2 left out.

Done when: scanning the PDF with your phone opens the correct invoice on LHDN’s sandbox page.

## Evening 22: sandbox tests

Goal: replace assumptions with recorded facts.

- [ ] Run SB-1 to SB-8 from the sandbox test plan.
- [ ] Write the results in `docs/lhdn-findings.md`, especially one-sen differences (SB-6), line discounts (SB-7) and reusing an invalid invoice’s number (SB-8).
- [ ] Change the fake server wherever the real one behaved differently, then run all tests again.
- [ ] Use a new number prefix whenever you reset your database. Otherwise the app starts again at INV-000001, a number the sandbox may already have.
- [ ] Save screenshots of a valid invoice and record a short video for the README. Hide the client secret and any real TIN.
- [ ] Update the README with what works, and state that it was tested in the sandbox only.

Done when: an invoice made in the browser becomes valid in the sandbox, and its QR code opens. M3 is finished.

## What not to build yet

| Leave out | Comes in |
| --- | --- |
| Cancel, credit and debit notes, SB-9 to SB-16 | M4 |
| Dashboard, reports, audit log screen | M5 |
| Login, roles, company switcher, rate limits on your own API | M6 |
| Public server | M7 |
| Version 1.1 digital signature | M8, needs a certificate from a Malaysian CA |

## If you fall behind

Keep the status screen plain and move notifications to M4. Do not cut evening 20. A duplicate invoice at the tax office is the worst fault this app could have.

