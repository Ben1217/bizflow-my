# What LHDN's sandbox really does

Facts from LHDN's sandbox (`preprod-api.myinvois.hasil.gov.my`), and not from its documentation. Production was never tested.
Times are in UTC. No TIN, ID number or link to a document belongs in this file, because a link shows the invoice to anyone.

## Invoices sent

All three were sent on 2026-12-27, as invoice version 1.0 in JSON, with one line of RM 10.00 without tax or discount. The seller
was a person with an individual TIN and a MyKad number, and the buyer was the general public.

| Invoice | Classification | City of the buyer | Result |
|---|---|---|---|
| `SB1-000001` | `022` | empty | Not accepted: `CF340` |
| `SB1-000001`, sent again | `022` | `NA` | Accepted, then invalid: `CV317` and `ERR236` |
| `SB1-000002` | `004` | `NA` | Valid |

`SB1-000001` was first sent twice with the empty city, because the app did not show the reason the first time.

## Differences from the documentation

| Subject | Documentation | Sandbox | In the app |
|---|---|---|---|
| City of the general public | Empty in the sample of a consolidated invoice | Refused with `CF340`, "City is required" | Sends `NA` |
| Errors of a document that is not accepted | `errorCode`, `error`, `innerError` | `code`, `message`, `details` | Reads both |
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

- SB-6: whether LHDN accepts a difference of one sen
- SB-7: discounts on a line
- SB-8: whether the number of an *invalid* invoice can be used again. `SB1-000001` is invalid now and can be used for it
- SB-1 to SB-5, whose steps are not in this repository
- `overallStatus` while LHDN is still validating. The app expects `in progress`, as documented
- The error format of refusals with status 400, 403 or 422, and of cancelling
