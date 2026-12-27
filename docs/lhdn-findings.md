# What LHDN's sandbox really does

Facts from LHDN's sandbox (`preprod-api.myinvois.hasil.gov.my`), and not from its documentation. Production was never tested.
Times are in UTC. No TIN, ID number or link to a document belongs in this file, because a link shows the invoice to anyone.

## Invoices sent

The first three were sent on 2026-12-27, as invoice version 1.0 in JSON, with one line of RM 10.00 without tax or discount. The seller
was a person with an individual TIN and a MyKad number, and the buyer was the general public.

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

## Differences from the documentation

| Subject | Documentation | Sandbox | In the app |
|---|---|---|---|
| City of the general public | Empty in the sample of a consolidated invoice | Refused with `CF340`, "City is required" | Sends `NA` |
| Errors of a document that is not accepted | `errorCode`, `error`, `innerError` | `code`, `message`, `details` | Reads both |
| An identical request, status 422 | An error with the code `DuplicateSubmission` | `error` is only a sentence | Treats every 422 as a lost answer, and looks for the invoice first |
| Too many requests, status 429 | A `Retry-After` header | No such header, and the seconds are in the `message` | Waits at least a minute anyway |
| `overallStatus` of a finished submission | Small letters, such as `valid` | `Valid` and `Invalid` | Not affected |
| `longId` of an invalid document | – | Empty text | Treated as none |

The reasons of an invalid document do have the documented names, `errorCode`, `error` and `innerError`.

## Confirmed

- **A seller can be a person.** The ID type `NRIC` with an individual TIN (`IG…`) is accepted.
- **A buyer without an ID needs classification `004` on the line.** The General TIN `EI00000000010` with the ID `NA` was invalid with
  `022` (`ERR236`), and so was state `17` (`CV317`). The app now refuses to issue such an invoice. That *every* line needs `004` is
  how we read the rule. An invoice with mixed lines was not tested.
- **A document that was not accepted can be sent again with the same number.** `SB1-000001` was accepted after two refusals.
- **An invalid document lists the errors of several steps at once**, here of steps 4 and 5.
- **The QR code works.** Scanned from the PDF of `SB1-000002`, it opened LHDN's page for the invoice.
- **Validation is fast.** LHDN's own times show one second between receiving and validating, both times.
- **A login with details from the production portal was refused**, and new ones from the sandbox portal worked. LHDN answers 400
  `invalid_client` for an unknown client ID and for a wrong secret alike, so the answer does not show which one is wrong.
- **The company name was not checked against the TIN.** An invented name was accepted. This may differ in production.

## Not tested yet

- Rate limits exactly. LHDN recommends 100 submissions a minute, but refused the tenth of a quick series
- SB-1 to SB-5, whose steps are not in this repository
- `overallStatus` while LHDN is still validating. The app expects `in progress`, as documented
- The error format of refusals with status 400 or 403, and of cancelling
