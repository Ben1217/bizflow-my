# What LHDN's sandbox really does

Facts from LHDN's sandbox (`preprod-api.myinvois.hasil.gov.my`), and not from its documentation. Production was never tested.
Times are in UTC. No TIN, ID number or link to a document belongs in this file, because a link shows the invoice to anyone.

## Invoices sent

The first three were sent on 2026-12-27, as invoice version 1.0 in JSON, with one line of RM 10.00 without tax or discount. The seller
was a person, not a business, and the buyer was the general public.

| Invoice | Classification | City of the buyer | Result |
|---|---|---|---|
| `SB1-000001` | `022` | empty | Not accepted: `CF340` |
| `SB1-000001`, sent again | `022` | `NA` | Accepted, then invalid: `CV317` and `ERR236` |
| `SB1-000002` | `004` | `NA` | Valid |

`SB1-000001` was first sent twice with the empty city, because the app did not show the reason the first time.

The tests below sent two more invoices from the app and 19 copies, whose numbers start with `SB1-T`. The app does not know
these copies. 17 of them are valid documents in the sandbox, and two are invalid.

## SB-6: a difference of one sen

LHDN does **not** check the amounts, so only our own tests protect them.

1. `SB1-000003` from the app: three lines of RM 1.05 with 10% tax. Each line has RM 0.11 tax, so the total is RM 0.33, although 10%
   of RM 3.15 is RM 0.32. **Valid.**
2. Copies of it, each with one amount that is too high, by RM 0.01 and by RM 1.00: the total tax, the payable amount, the amount
   including tax, the net amount of a line and the tax of a line. **All ten valid.**

## SB-7: discounts on a line

1. `SB1-000004` from the app: one line of RM 10.00 with RM 1.75 discount, as an `AllowanceCharge`. **Valid**, with RM 8.25 net.
2. Copies of it with a discount of the whole price, without the `AllowanceCharge`, and with the net amount as the gross one
   (`ItemPriceExtension`). **All valid.**

LHDN shows a `totalDiscount` of 0 for all of them. It does not add up the discounts of the lines.

## SB-8: a number that is used again

| Document | Result |
|---|---|
| Number of an invalid document, corrected, with the same time of issue | Valid |
| The same number again, although it is valid now, with a new time of issue | Valid, twice |
| Number and time of issue of a valid document, with other text | Invalid: `DV302`, duplicated document |
| Exactly the same request within 10 minutes | Refused with status 422 |

So the number of an invalid invoice can be used again. LHDN does not stop a second *valid* invoice with the same number either, and
only the app does. The fake server does not have `DV302`, because the app never sends such a document.

## X-3 to X-5

These extra tests were drafted on 2026-12-28, and run on the same day. They were called SB-3 to SB-5 at first, before the original SB
list was found. Both lists are in [plan/tests.md](plan/tests.md).

### X-3: general public, with mixed classifications

| Document | Lines | Result |
|---|---|---|
| Draft in the app | `004` and `022` | The app refuses to issue it and names line 2. No number is used |
| Copy `SB1-T3A` | `004` and `004` | Valid |
| Copy `SB1-T3B` | `004` and `022` | Not accepted: `CF372`, "All line items should have the same classification code" |

So the app is right to ask for `004` on every line. The text of `CF372` does not mention the general public. Whether LHDN also
refuses mixed classifications for a **named** buyer was not tested, and the app allows them.

### X-4: the status while LHDN is validating

`SB1-000006`, asked three times within about a second:

| Time | Answer |
|---|---|
| 06:39:40 | LHDN has accepted the invoice |
| 06:39:41, twice | Status 404, the submission is not found |
| 06:39:42 | `overallStatus` is `InProgress`, but the document is `Valid` already |
| 06:39:46 | The app shows it as valid, after its first check |

The 404 was seen for about one second, for this one invoice only. That does not show how LHDN behaves in general.

The document status `Submitted` was not observed. The app waits five seconds before it asks, so it did not meet the 404. If it did,
it would ask again.

### X-5: cancelling

`SB1-000007` with two pens from the stock:

| Step | Result |
|---|---|
| Issued | Valid, and the stock went from 300 to 298. The PDF has a QR code |
| Cancelled by a script that called the app's real cancel route. Nobody clicked the Cancel button | Status 200, and cancelled at LHDN with our reason |
| Afterwards | The stock is 300 again, with one movement. The PDF says CANCELLED and has no QR code |
| Cancelled again, directly at LHDN | Status 400, with `IncorrectState` in the `details` |

The `overallStatus` of the submission stays `Valid` after cancelling, and only the document is `Cancelled`.

This found a mistake in the app: it did not look for the code in the `details`, so it would not have recognised an invoice that is
cancelled already.

## Differences from the documentation

| Subject | Documentation | Sandbox | In the app |
|---|---|---|---|
| City of the general public | Empty in the sample of a consolidated invoice | Refused with `CF340`, "City is required" | Sends `NA` |
| Errors of a document that is not accepted | `errorCode`, `error`, `innerError` | `code`, `message`, `details` | Reads both |
| An identical request, status 422 | An error with the code `DuplicateSubmission` | `error` is only a sentence | Treats every 422 as a lost answer, and looks for the invoice first |
| Too many requests, status 429 | A `Retry-After` header | No such header, and the seconds are in the `message`. Its exact words were not saved | Reads the header, and otherwise waits a minute. A status check still counts it as a try |
| `overallStatus` of a finished submission | Small letters, such as `valid` | `Valid` and `Invalid` | Not affected |
| `overallStatus` before the result | `in progress` | `InProgress` | Reads both |
| A submission that was just accepted | – | Status 404 for about one second, seen for one invoice only (`SB1-000006`) | Asks after five seconds |
| Refusing to cancel, status 400 | The reason in `errorCode` | `code` is `ValidationError`, and the reason is the `code` in the `details`. Seen only for `IncorrectState` | Reads both |
| `longId` of an invalid document | – | Empty text | Treated as none |

The reasons of an invalid document do have the documented names, `errorCode`, `error` and `innerError`.

## Confirmed

- **A seller can be a person.** LHDN accepts a seller without a business registration.
- **A buyer without an ID needs classification `004` on the line.** The General TIN `EI00000000010` with the ID `NA` was invalid with
  `022` (`ERR236`), and so was state `17` (`CV317`). The app now refuses to issue such an invoice. Every line needs
  `004`, see X-3.
- **A document that was not accepted can be sent again with the same number.** `SB1-000001` was accepted after two refusals.
- **An invalid document lists the errors of several steps at once**, here of steps 4 and 5.
- **The QR code works.** Scanned from the PDF of `SB1-000002`, it opened LHDN's page for the invoice.
- **Validation is fast.** LHDN's own times show one second between receiving and validating, both times.
- **A login with details from the production portal was refused**, and new ones from the sandbox portal worked. LHDN answers 400
  `invalid_client` for an unknown client ID and for a wrong secret alike, so the answer does not show which one is wrong.
- **The company name was not checked against the TIN.** An invented name was accepted. This may differ in production.

## Not tested yet

- Rate limits exactly. LHDN recommends 100 submissions a minute, but refused the tenth of a quick series
- X-1, the TIN check, and X-2, an invoice to a named buyer with several taxes. Both are waiting for LHDN
- Mixed classifications for a named buyer
- Cancelling after 72 hours (`OperationPeriodOver`), or with a credit or debit note (`ActiveReferencingDocuments`). That LHDN
  refuses these in the same format as `IncorrectState` is an assumption of the fake server and the tests. The app reads both formats
- The error format of other refusals with status 400 or 403
