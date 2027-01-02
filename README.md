# InvoiceDesk

An invoicing app for small businesses in Malaysia, prepared for LHDN's MyInvois e-Invoice system.
It is under development and runs on your own computer only.

- `apps/api`: the backend, Laravel with MySQL and Redis
- `apps/web`: the frontend, Nuxt
- `apps/fake-myinvois`: a stand-in for LHDN's server, for development

## Start it

You need Docker with Compose, and `make`.

```sh
make up
make seed
```

Then open <http://localhost:8080>. The first `make up` takes several minutes, because it builds the images and
installs all packages.

- `make up` creates the two `.env` files and the app key when they are missing, installs the PHP packages and starts
  everything.
- `make seed` creates the database tables and adds a fictitious company with 5 customers and 30 products, 22 of them in stock.
  It only adds what is missing, so you can run it again without losing your changes.

Sample invoices are separate, so `make seed` never adds them. This adds 2 drafts and 4 issued invoices, which are unpaid,
partially paid and paid:

```sh
docker compose exec app php artisan db:seed --class=DemoInvoiceSeeder
```

They go into a company of their own, "Sample Company (demo data only)", with invented details such as the TIN `DEMO0000000`.
No other company is changed, and running it again adds nothing. Issued invoices can never be deleted, so the samples stay.

This company has an invented connection to MyInvois, so its invoices go to the fake server and become valid after a few seconds.
The command refuses to run when the app points to LHDN's sandbox or production.

The app asks for a login. The demo owner is `owner@bizflow.test`, with a random password that nobody knows, so set your own
first: choose "Forgot your password?" on the login page, and open the link in the email at <http://localhost:8025>.

Until other roles exist, every member of a company is an owner, and may do everything in that company. With `AUTH_DRIVER=dev`
in `apps/api/.env`, every request runs as the demo owner without a login. The app only starts with it on a development computer.

| Address | What it is |
| --- | --- |
| <http://localhost:8080> | The app |
| <http://localhost:8080/health> | Whether MySQL and Redis answer |
| <http://localhost:8080/horizon> | Background jobs |
| <http://localhost:8025> | Emails the app sends, none of which leave your computer |

The database password is in both `.env` and `apps/api/.env`. Change it in both files, before the first `make up`.

## Run the checks

```sh
make test                                                             # backend tests, in their own database
docker compose exec app ./vendor/bin/pint --test                      # PHP code style
docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=1G
docker compose exec web-dev npm test                                  # frontend tests
docker compose exec web-dev npm run lint
docker compose exec web-dev npm run typecheck
```

`make test` includes tests that send several requests at the same moment. To repeat only those, ten times in a row:

```sh
docker compose exec app sh tests/repeat-concurrency-tests.sh
```

To run only the tests for the PDF or for payments:

```sh
docker compose exec app ./vendor/bin/pest tests/Feature/InvoicePdfTest.php
docker compose exec app ./vendor/bin/pest tests/Feature/PaymentTest.php tests/Feature/PaymentConcurrencyTest.php
docker compose exec web-dev npx vitest run tests/invoice-payments.test.ts
```

GitHub runs the same checks on every push, with a real MySQL database, and repeats the concurrency tests ten times too.

## Try the PDF and payments

Add the sample invoices as described under "Start it". The command prints the path of their list, such as
`/companies/…/invoices`. Open it on <http://localhost:8080>. The menu always leads to your first
company, because switching companies is not built yet.

1. Open the invoice with 48 lines and choose Download PDF. The table headings repeat on every page, and the totals and page
   numbers are at the end. LHDN's QR code is at the top right once the invoice is valid.
2. Change the company profile and download it again. The PDF still shows the details from when the invoice was issued.
3. Open an unpaid invoice and choose Record payment. Enter less than the balance, and the status becomes Partially paid.
4. Try to pay more than the balance. It is refused, and the form keeps what you typed.
5. Pay the rest, and the status becomes Paid. Then void one payment, and the balance and the status go back.

A PDF takes a few seconds on Windows, because Docker reads the fonts slowly from the project folder.

## Try the TIN check

Connect the company to MyInvois with any client ID and secrets, because the fake server accepts them. Then save a customer
with an ID and one of these TINs:

| TIN | Answer of the fake server |
| --- | --- |
| `C4040404040` | Does not match the ID |
| `C4000000000` | Written in a wrong way |
| Any other | Matches |

With the client ID `too-busy` it asks the app to wait two minutes. With `too-busy-no-header` it says so only in a message, like
LHDN's sandbox, and the app waits one minute. LHDN's four General TINs, `EI00000000010` to `EI00000000040`, are never sent,
because many buyers share them. The app says when one is used for the wrong kind of buyer.

## Try the QR code

Connect the company to MyInvois, issue an invoice and wait about ten seconds, until its status is Valid. Then download the
PDF, and open "View on LHDN's website", which shows a page of the fake server at <http://localhost:8090>. A phone can read
the code but not open that address, because it is on your computer. The fake server forgets its documents when it restarts,
and their pages with them.

On a real server `MYINVOIS_PORTAL_URL` is LHDN's website, and never the address of the API:

| Environment | `MYINVOIS_PORTAL_URL` |
| --- | --- |
| Sandbox | `https://preprod.myinvois.hasil.gov.my` |
| Production | `https://myinvois.hasil.gov.my` |

The app refuses every production address of LHDN unless `MYINVOIS_ALLOW_PRODUCTION=true` is set, because invoices are real there.
Leave it off everywhere else.

Set it before the app is updated. Without it, or without `https` in production, every page, PDF and payment of a valid
invoice answers with an error, so that nobody sends out a PDF without its QR code. A payment is still saved then, although
the page says that it could not be recorded.

## Try cancelling an invoice

Connect the company to MyInvois, issue an invoice with a product from the stock, and wait about ten seconds until its
status is Valid. Then choose Cancel invoice and give a reason. The status becomes Cancelled, the product is back in the
stock, and the PDF says CANCELLED instead of showing the QR code.

LHDN allows this only for 72 hours after it found the invoice valid. An invoice with payments cannot be cancelled until they
are voided. An invalid or rejected invoice is cancelled only in the app, because LHDN has no valid copy of it.

These client IDs show what can go wrong with a valid invoice:

| Client ID | Answer of the fake server |
| --- | --- |
| `cancel-too-late` | The 72 hours are over |
| `cancel-refused` | A credit or debit note refers to this invoice |
| `cancel-lost-answer` | Cancels it, but the answer never arrives. The app then looks up the status and finds it cancelled |

## Try credit and debit notes

Issue an invoice with a product from the stock, and wait until its status is Valid.

1. Choose Create credit note under Credit notes. Each line shows what is left to credit.
2. For the product choose A quantity, and enter more than what is left. The form says so at once. Enter less, and say whether
   the goods came back.
3. For another line choose An amount. It is before tax, and it never changes the stock.
4. Choose Review credit note. Nothing is saved until you choose Issue credit note. The note gets its own number, such as
   `CN-000001`, and the app sends it to LHDN. After a few seconds its status is Valid.
5. Go back to the invoice. Its balance is lower, or it shows Refund due when more was already paid.
6. Open the note and choose Cancel credit note. The balance, the stock and what is left to credit go back. When its goods were
   sold again, it is refused until there is enough stock, unless the company allows negative stock.
7. Choose Download PDF on the page of the note. It shows the number of the invoice, the reason and LHDN's QR code, and it says
   CANCELLED once the note is cancelled.

A debit note works the same way under Debit notes, but it raises what the customer owes. It only has amounts, and it never
changes the stock.

- An invoice cannot be cancelled while it has a credit or debit note that is not cancelled. The page names them.
- A credit note by quantity uses the price with the debit notes added. Such a debit note cannot be cancelled before that credit note.
- With the client ID `reject-all` or `invalid-all` LHDN's stand-in refuses the note. It still counts until you cancel it. The page
  of the note and the page of the invoice say so. Change the client ID back, cancel the note, and issue a new one.

Invoices, credit notes and debit notes must have different numbers, so the app refuses the same text for two of
`INVOICE_NUMBER_PREFIX`, `CREDIT_NOTE_NUMBER_PREFIX` and `DEBIT_NOTE_NUMBER_PREFIX`.

## Try correcting an invoice

Connect the company to MyInvois with any client ID. Save a customer with an ID and one of these TINs, which are invented. They
pass the TIN check, but LHDN's stand-in then refuses the document:

| TIN | Answer of the fake server |
| --- | --- |
| `C4040404041` | Accepts the document, and finds it invalid after a few seconds |
| `C4000000001` | Rejects the document at once |

1. Issue an invoice for this customer with a product from the stock, and wait until its status is Invalid or Rejected.
2. Change the TIN of the customer to any other, such as `C2584563200`.
3. Open the invoice and choose Correct invoice. LHDN's reasons stay in view. Under Customer details choose Use the
   details of today, change a quantity if you like, and choose Review correction. Nothing is saved yet.
4. Choose Correct and send to LHDN. The invoice keeps its number and becomes Valid, and the stock follows the new quantity.

A line keeps the tax that was saved with it, even when the tax rate was changed since. Choose a rate to use the one of today.

## Use LHDN's sandbox

This starts a second copy of the app, which sends its invoices to LHDN's real sandbox instead of the fake server. It has its own
database, so nothing from development can reach LHDN.

1. Register on LHDN's sandbox portal, <https://preprod.myinvois.hasil.gov.my>, and add an ERP system there. It gives you a
   client ID and two client secrets. Those of production do not work here.
2. Set `SANDBOX_NUMBER_PREFIX` in `.env`, for example to `SB1`. The first invoice is then `SB1-000001`.
3. Run `make sandbox-up` and `make sandbox-seed`, and open <http://localhost:8081>.
4. Enter the TIN and registration number of the sandbox taxpayer in the company profile, and connect it to MyInvois. A person
   without a registered business chooses MyKad as the registration type.

Choose a new prefix whenever you reset this database. The app then counts from 1 again, and LHDN may already have those numbers.
`make sandbox-stop` stops this copy and keeps its database.

## What works so far

Sending invoices was tested in LHDN's sandbox only, and never in production. An invoice from the app became valid there on
2026-12-28. What the sandbox does differently from LHDN's documentation is in [docs/lhdn-findings.md](docs/lhdn-findings.md).

- Company profile, for a registered business or a person with a MyKad. The TIN, the registration number and the company details
  saved with each issued invoice are encrypted, so keep the `APP_KEY`: without it nobody can read them
- Tax rates, with the Malaysian SST rates as defaults
- Customers, with search and encrypted ID numbers
- Products, with exact prices, LHDN classification and unit codes, and a default tax rate
- Stock levels, changed only by movements that are kept as a history
- Draft invoices, with an editor that works by keyboard and totals from the server
- Autosave, which never overwrites a draft that was changed in another tab
- Issuing an invoice, which gives it a number, takes its products from the stock and locks it, all together or not at all. The company
  needs a connection to MyInvois first, and an invoice larger than the 300 KB that LHDN accepts is refused
- A page for each issued invoice, with the seller and buyer as they were when it was issued, its lines, taxes and totals
- A PDF of each issued invoice, made from the details saved when it was issued, over as many pages as it needs, and a warning before issuing
  when it cannot print some of the text, such as Tamil, Jawi or emoji
- Payments, in parts or in full, which can be voided but never edited, and never add up to more than the invoice
- The JSON document that LHDN needs for each issued invoice, and a check before issuing for details that
  LHDN would reject, such as a line for the general public without the classification 004
- A connection to MyInvois for each company, with both client secrets encrypted and a login token that all workers share.
  In development it logs in to the fake server
- A check with LHDN whether a customer's TIN belongs to their ID, after saving new details and with a button. A TIN that does
  not match stops an invoice, and one that was not checked only gives a warning. The whole app asks at most 12 times a
  minute for each MyInvois client ID
- Issued invoices are sent to LHDN in the background, never twice, and the invoice page shows whether LHDN received or
  rejected them. When LHDN's answer stays unclear, the invoice requires reconciliation and only the user can have it sent
  again. In development they go to the fake server
- A log of each call to LHDN, with its name, status and duration but no details. Rows are deleted after 30 days
- A watchdog that starts lost background jobs again every five minutes, for a day after issuing. After that, or when LHDN refuses
  the login or its answer stays unclear, the invoice needs attention, which the list and the invoice page show
- LHDN's result for each submitted invoice: valid, or invalid with the reasons. The app asks for it by itself for a day, and
  the invoice page has a button that asks at once
- LHDN's QR code on the PDF of each valid invoice, with LHDN's document ID and the time of validation, and a link to LHDN's
  public page on the invoice page. Anyone who has this link can see the invoice at LHDN
- Correcting an invoice that LHDN found invalid or rejected. It keeps its number and its issue date, the stock follows the new
  lines, and a review shows every change before it is sent again. The version that LHDN refused is kept, encrypted, and
  the total can never go below what is already paid
- Cancelling an invoice, at LHDN too when it is valid there, with a reason and within LHDN's 72 hours. The stock comes back
  exactly once. When LHDN gives no clear answer, the page says so, and the invoice changes only once LHDN confirms it. The app
  asks again by itself, less and less often, until a day after the 72 hours, but never sends the cancellation again. An
  invoice that was cancelled on LHDN's website is cancelled in the app at the next check, which the user starts with a button
- Credit notes for a valid invoice, by quantity or by amount, with the tax of the original line. No line can be credited for more
  than it was, also when two people do it at the same moment. They lower the balance, show when a refund is due, and return
  goods to the stock only when the user says that they came back
- Debit notes for a valid invoice, which raise the balance by an amount for a line, with the tax of that line
- Both kinds of note are sent to LHDN by themselves, checked, and cancelled there within 72 hours, with the same code as
  invoices. When LHDN refuses one, it counts until the user cancels it, and the pages of the note and the invoice say so. This
  was only tested with the fake server, not in LHDN's sandbox
- A PDF of each credit and debit note, with the number of its invoice, the reason, and LHDN's QR code once it is valid
- An email to the person who issued an invoice, or last corrected it, when LHDN finds it invalid or rejects it, when it requires
  reconciliation, and when the app stops trying: after a day, after a refused login or after a mistake in the app. It has the
  number, the status and a link, and no details of the customer or the company. There is one for each attempt and result.
  When the email cannot be sent, the app tries again for a day, and the invoice is not affected.
  Every invoice gets its own email, so when many fail together, for example because LHDN refuses the login, as many emails arrive
- An email to the person who asked to cancel an invoice or note, when LHDN did not do it, when there is still no clear answer 12 hours
  before the 72 hours end, and when the app stops asking. Whoever got one of the last two also hears when it is cancelled after all.
  Nobody gets an email about what they just found out with the button
- An invoice list with the payment status, status tabs, search and a button that duplicates an invoice
- A dashboard, which opens after the login: what is owed and overdue, the sales and payments of the last 6 months, the invoices
  and refused notes that need the user, and the latest 5 invoices. Sales are before tax, with debit notes added and credit notes taken off in the month of the note.
  Cancelled, rejected and invalid documents do not count, and neither do voided payments. Months and due dates follow Malaysian time
- Each company sees only its own data

Not built yet: looking up a TIN, cancelling an invoice or note before LHDN has a result,
a screen for the audit log, and roles.
