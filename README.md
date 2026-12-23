# Statamic Invoices

An invoice for every payment: a number that is unique and continuous, VAT decided by the buyer's
country, and a document that never changes.

Sits on `goldnead/statamic-payments`. It writes invoices; it does not take money, and it does not do
bookkeeping.

## What it is for

`statamic-payments` can take money in Germany. It cannot, on its own, be *used* in Germany to sell a
digital product to a consumer, because that requires an invoice — with a gapless number, the right
VAT rate, and the sender's details on it. This addon is that missing half.

## Requirements

- PHP 8.2+, Statamic 6, Laravel 12 or 13
- `goldnead/statamic-payments` ^1.9 — earlier versions do not record the buyer's country or the
  discount per line, and neither can be reconstructed afterwards
- `goldnead/statamic-brand-context` ^1.11 — every mail this addon sends leaves through its
  `BrandMailer`, so that each brand's invoice goes out under its own sender identity
- `dompdf/dompdf` ^3.1 — pure PHP, so installing this addon does not also install a Node runtime or
  a system binary. It is a real dependency and not a suggestion, because delivering an invoice
  without a file to attach is not a smaller version of the feature

## Installation

```bash
composer require goldnead/statamic-invoices
php artisan vendor:publish --tag=invoices-config
php artisan migrate
```

Then fill in who is sending the invoices, **before the first one goes out**:

```php
// config/invoices.php
'seller' => [
    'name' => 'Adrian Goldner',
    'address' => "Beispielweg 1\n60311 Frankfurt am Main",
    'vat_id' => 'DE123456789',
    'tax_number' => '01/234/56789',
],
```

A document missing the sender's details is not a valid invoice in Germany — and it cannot be
corrected afterwards, only reversed and reissued.

## The number

German law wants a series that is unique and continuous. Both of those are properties of
**concurrency**, not of arithmetic: two checkouts finishing in the same millisecond both read the
same maximum and both write the same number, and neither notices.

So the number comes from a counter row that is locked while it is incremented, inside the same
transaction that writes the invoice. Two processes queue; nobody gets the same number; nothing is
skipped. A write that fails takes its number back with it.

```php
'number' => [
    'prefix' => 'RE',
    'period' => 'Y-m',   // monthly. 'Y' yearly, '' never restarts
    'pad' => 3,          // RE2026-08-001
    'prefix_per_brand' => [3 => 'CW', 4 => 'HM'],
],
```

**One series per brand.** Two brands sharing a counter each end up with a series full of holes from
their own point of view — and it is each brand that has to answer for its own numbering.

**Which brand an invoice belongs to is read off the payment**, never off the process that writes it.
`statamic-payments` stamps `brand_id` on the row while the buyer is still there; a webhook, a console
run and a follow-up charge have no brand in the environment, and asking the environment there gets
the default brand's answer rather than none. A payment that carries no brand at all still gets its
invoice — refusing a document to somebody who has paid would leave a hole in a series that has to be
gapless — but it says so in the log.

**A payment that went to somebody else gets no invoice.** Some addons take money for another seller,
straight into that seller's account: a choir that sells its own concert tickets, for example. They
write the seller's name into the payment's `meta` as `sold_by`. The sale is not this site's, so the
invoice is not either.

```
php artisan invoices:brand-check
```

Lists invoices whose brand is not their payment's, with number, expected brand and actual brand. It
reports and changes nothing: the number came out of one brand's counter and was counted there, so
what a wrong document needs is a credit note plus a new invoice in the right series, and that is a
decision for a person. A non-zero exit code means there were findings.

Changing the format later renumbers nothing: the resolved series is stored on the counter, so an old
invoice stays in the series it was issued in.

## It does not change

An invoice is immutable once written, and that is enforced on the model rather than agreed by
convention:

```php
$invoice->update(['buyer_name' => 'Someone else']);  // RuntimeException
$invoice->delete();                                   // RuntimeException
```

A correction is a **second document**. `Invoices::creditNoteFor($payment)` writes a credit note that
takes the next number in the series, copies the original's figures, and points at what it reverses.
The tax is copied rather than recalculated — the rate that applied is the rate that applied, and
looking it up again a month later could produce a different one, at which point the two documents
would not cancel out.

Requires `goldnead/statamic-payments ^1.34`. Credit notes and counter-invoices
use the event's `refundId` to identify the booking. Partial refunds without a
reference or allocation stay in `invoices:pending`. When a refund completes
the payment without an allocation, the credit covers all remaining units.
Full refunds include free items.

Use `invoices:pending --write` to retry missing counter-invoices. A reversal
requires a credit with the same payment and refund ID. Reversals without
a match remain open for review, including historical credits with ID zero.

For an intra-community supply of goods, both the destination and the country
issuing the buyer's VAT ID must be EU member states other than the country of
dispatch. A German VAT ID on goods shipped from Germany to Austria leaves the
configured origin or destination rate in effect.

Invoice lines use `tax.product_classes` first, then the catalogue's `tax_class`,
then `tax.default_product_class`. Offers and SKUs can point to an underlying product.
Goods and shipping use the delivery country when supplied. Shipping is split by net
physical goods value per tax treatment and credited with the same split. Without
physical products the original allocation across main supplies applies. Ambiguous
refund events stay pending. Reversals issue a numbered invoice referencing both documents.

## Events

| Event | When |
|---|---|
| `InvoiceIssued` | An invoice exists. Fired after the transaction, so a listener always finds the row. |
| `CreditNoteIssued` | An invoice was reversed. Carries both documents, because a credit note read alone says nothing about what it undid. |
| `InvoiceDelivered` | The invoice reached the buyer's mailbox, and at which address. An event rather than a column, because the row refuses every update once it exists. |

Filing it and handing it to an accountant hang off those.

### As webhooks, through the Webhook Manager

With `goldnead/statamic-webhook-manager` installed, the three events appear there as triggers
("Invoices: invoice issued" / "Rechnungen: Rechnung ausgestellt"). Nothing to switch on: offering a
trigger sends nothing, data leaves only through an outbound webhook somebody creates.
`INVOICES_WEBHOOK_MANAGER=false` (`invoices.webhook_manager.enabled`) hides them. Each is
delivered in the brand of the document, not the brand that happens to be current (an invoice is
written in a payment webhook, where none is). A document naming a brand that cannot be set is
**not delivered** and logged, rather than sent through the current brand's hooks. A moment inside
a database transaction goes out after the commit, never after a rollback.

**Duplicates and order.** `event_id` is the same every time the same moment is told again, so a
receiver can drop the repeat; a delivery to the same address within the same minute counts as
one. `occurred_at` is the document's own time (`issued_at`), not the time of sending. **Order is
not guaranteed:** `invoices.delivered` can reach a receiver before `invoices.issued` (the mail goes
out from a listener of the same event). Sort by `occurred_at`, deduplicate by `event_id`.

Every body has the shape the whole suite sends:

```json
{
  "event": "invoices.issued",
  "event_id": "9b2e61c0d4a7f3e8b1c6d0a9e4f7b2c5d8a1e3f6",
  "occurred_at": "2026-09-24T10:12:03+02:00",
  "brand": { "id": 2, "handle": "nordlicht" },
  "subject_type": "invoice",
  "subject_id": 17,
  "invoice": { "...": "see below" }
}
```

| Trigger | Besides the common keys |
|---|---|
| `invoices.issued` | `invoice` |
| `invoices.credit_note_issued` | `credit_note` (same shape as `invoice`), `reverses` (`id`, `number`) |
| `invoices.delivered` | `invoice`, `to` (the address it was mailed to) |

**`invoice`**: `id`, `number`, `kind` (`invoice`, `credit_note`), `payment_id`,
`reverses_invoice_id`, `issued_at`, `currency`, `net_cent`, `tax_cent`, `gross_cent`, `tax_zone`,
`buyer_name`, `buyer_email`, `buyer_country`, `buyer_vat_id`, `items[]` (`product`, `name`,
`quantity`, `unit_net_cent`, `discount_cent`, `net_cent`, `tax_rate_bp`, `tax_cent`, `gross_cent`).

**Never in a body:** the postal address, the seller block, the record of the VAT id check (service,
status, the authority's reference), `meta`, a link to the PDF. Money is always `*_cent` next to
`currency`; times are ISO 8601. `brand` is `null` where brand-context cannot name one.

## The PDF

The document is rendered from the same Blade template the preview shows. There is no second layout
to keep in step, which is the one thing a printed invoice cannot afford.

```php
app(\Goldnead\Invoices\Contracts\PdfRenderer::class)->render($invoice);   // PDF bytes
```

**The same invoice always yields the same bytes.** It is read off the stored row and its items —
never recalculated — and the two things a PDF engine normally stamps with the wall clock (creation
date, document id) are derived from the invoice instead. So a copy fetched in nine years is the
document the buyer already has, not a similar one. Change the tax rules, the seller, the price basis
or the number format afterwards: an invoice already written does not move a byte.

The legal texts (`tax.texts`, `tax.legal_bases`) stay yours to change. They are resolved once, when
the invoice is written, and frozen onto it as prose — so an edit today changes what tomorrow's
invoices say and nothing about yesterday's.

The engine is bound to an interface, not hard-wired. A host that already runs a headless browser, or
has a print house with a template of its own, rebinds it:

```php
$this->app->bind(\Goldnead\Invoices\Contracts\PdfRenderer::class, MyRenderer::class);
```

## Sending it to the buyer

On `InvoiceIssued`, so exactly the invoices that were written get sent, once each — no schedule, and
no second place that decides whether a document should exist. A payment that is missing a mandatory
detail still produces **no invoice at all**, and `invoices:pending` says which detail; the sending
path cannot reach around that, because it only ever receives an invoice somebody else wrote.

```php
'delivery' => [
    'enabled' => true,                        // off: the host sends them itself
    'subject' => 'Ihre Rechnung :number',
    'filename' => 'Rechnung-:number.pdf',
    'template' => 'invoices-invoice',         // see "Writing the mail in the Control Panel"
    'reply_to' => null,                       // INVOICES_MAIL_REPLY_TO; empty sets no Reply-To
    'reply_to_name' => null,                  // INVOICES_MAIL_REPLY_TO_NAME
    'zero_tax_guard' => [
        'enabled' => true,                    // INVOICES_HOLD_UNEXPECTED_ZERO_TAX
        'accept' => ['reverse_charge', 'intra_community_supply', 'export', 'outside_scope'],
    ],
],
```

**One mail per invoice.** Whether an invoice went out is recorded in `invoice_deliveries` (the
invoice row itself cannot change). The row is claimed before the mail is built, and its unique
`invoice_id` lets exactly one attempt through: an event that arrives twice sends once. An attempt
that fails (the renderer, the mail server) turns its claim into `failed`, so the next one can
send (see "A failed send is tried again"). A process
that dies mid-send leaves the claim in `sending`; that invoice is not sent again by itself, because
nobody can tell whether the first one arrived. The same holds for a mail server that accepted the
message and then timed out before it answered: the attempt counts as failed, its claim is
released, and the next attempt sends a second copy. That is the one case where a buyer can get the
invoice twice; it is preferred over the opposite failure, a buyer who never gets it.
`php artisan invoices:held` lists invoices stuck in `sending` together with the held ones. It exits with 1 while a row waits for a person (held, `sending`, `failed_final`); rows that are only `failed` are retried by `invoices:retry` and keep the exit code at 0.

### A failed send is tried again

A send that fails (the PDF renderer, the mail server) keeps its row in `invoice_deliveries` as
`failed`, with the attempt counted and the cause in `last_error`. `php artisan invoices:retry`
picks those rows up and sends again. Only `failed` rows: never `sent`, `sending`, `held` or
`failed_final`. The claim is atomic, so two runs at once send one mail.

```php
'delivery' => [
    'retry' => [
        'max_attempts' => 3,    // INVOICES_RETRY_MAX_ATTEMPTS, the first send included
        'after_minutes' => 10,  // INVOICES_RETRY_AFTER_MINUTES, doubled for every attempt made
        'schedule' => true,     // INVOICES_RETRY_SCHEDULE
    ],
],
```

With the defaults the retries come about 10 and 20 minutes after the failure before the third and
last send. After the last one the row is `failed_final`: it is logged at `error` with the message
`invoices: delivery failed for good, out of attempts` (invoice, attempts, last error, what to
do), no longer retried, and listed by `invoices:held`. The way out is the same as for a held
invoice: fix the cause, then `php artisan invoices:release RE-2026-10-001`.

**The scheduler must run.** The addon puts `invoices:retry` on Laravel's scheduler every five
minutes, so the site needs the usual cron entry and nothing else:

```
* * * * * cd /path/to/site && php artisan schedule:run >> /dev/null 2>&1
```

A host that schedules the command itself sets `delivery.retry.schedule` to `false` and registers
`$schedule->command('invoices:retry')->everyFiveMinutes()->withoutOverlapping()`. Without a running
scheduler nothing is retried; `invoices:retry` by hand does the same.

The event firing again before the wait is over sends nothing either; the wait applies to every
caller. A retry skips the zero-tax guard: the row got past it the first time (or was released on
purpose), and an invoice cannot change in between.

A process that dies mid-send still leaves `sending`, and that invoice is still not retried (see
above). `invoices:release` refuses a `sending` row younger than 10 minutes
(`delivery.release_sending_after_minutes`, `INVOICES_RELEASE_SENDING_AFTER_MINUTES`), because that
is most likely a send still running; an older one can be released. A release that fails is not
retried either; it puts the hold back.

**A sender that is refused before the claim leaves no row and is not retried.** A brand that
declared a mail identity without an address is a configuration fault that repeats for every
invoice; it is logged (`invoices: <number> was not sent; the sender identity was refused.`) and
nothing else happens until somebody fixes the configuration. Only a sender refused after the
claim, or an exception while building or sending, ends as `failed`.

**The covering letter names what was bought**, word for word as the invoice lines do, and carries
the `Reply-To` you set (also on the settings screen).

### An invoice whose zero tax nobody decided is held back

A line at 0 % is held when its product has a tax class (`tax.product_classes`, then
`tax.default_product_class`), the class is not an exemption, and the zero came from a cross-border
rule rather than from the class itself: not from the zone's rate for that class, not from the
exemption, not from § 19. The case behind it: a third country and a product with
`digital => false` end in the export rule, "Steuerfreie Ausfuhrlieferung.", for something that was
a video session. **This decides no tax question.** It compares the document with your
configuration and stops it before the buyer has it, because an invoice in a mailbox can only be
cancelled.

`accept` lists the rules (`TaxResult::MECHANISM_*`) whose zero you have decided. **By default it is
all four that `TaxRules` applies by itself**, so upgrading stops no invoice that went out before;
held is only a zero no rule explains, such as a line written before the `tax_mechanism` column
existed (for those only the § 19 switch counts). **Narrow it to make the guard bite.** Export and
`outside_scope` follow from a buyer's country and the `digital` flag of a product, not from a
decision of yours. A site that never decided to sell tax-free abroad keeps only what stands on a VAT
ID the register confirmed:

```php
'accept' => ['reverse_charge', 'intra_community_supply'],
```

The tax class is looked up as `TaxRules` looks it up, so with `tax.default_product_class` set,
every product has a rated class, including one you never listed.

A held invoice is not sent, now or on a retry. It is logged at `error` with the message
`invoices: invoice held back, zero tax where the product's tax class carries a rate` (the lines,
their class and rule, and what to do), recorded in `invoice_deliveries` with status `held` and
reason `unexpected_zero_tax`, and, where statamic-payments keeps a communication log, noted on the
payment as a failed invoice mail with `held` in its details. The way out: clarify the tax question,
cancel with `Invoices::creditNoteFor()`, fix the configuration, write it again. To send it as it is:

```bash
php artisan invoices:held               # held and stuck invoices
php artisan invoices:release RE-2026-10-001
```

`invoices:release` sends without asking the guard again, logs the decision at `warning`, and refuses
an invoice that was already sent. A release that does not get the mail out keeps the invoice held.

The mail leaves through brand-context's `BrandMailer`, which decides **who it comes from**:

- a brand that declared `settings.mail.from_address` sends under it, over the mailer it named;
- a brand that declared a mail identity and left out the address sends **nothing** — the invoice
  exists, the delivery is refused and logged. Falling back to the host-wide sender would put one
  brand's invoice under another brand's name, which is the failure this is guarding;
- a brand that declared nothing at all falls back to the seller frozen onto *that* invoice
  (`invoices.seller_per_brand`), and only then to `config('mail.from')`.

`php artisan vendor:publish --tag=invoices-views` publishes the covering letter alongside the
document itself.

### Writing the mail in the Control Panel (optional)

With [goldnead/statamic-email-templates](https://github.com/goldnead/statamic-email-templates)
installed, the invoice mail registers there as `invoices-invoice` (config `delivery.template`, env
`INVOICES_MAIL_TEMPLATE`), listed under "Invoices" with its occasion (`InvoiceIssued`) and
placeholders: `{{ buyer.name }}` (without a stored name the part of the address before the `@`, never the whole
address), `{{ buyer.email }}` (the full address),
`{{ invoice.number }}`, `{{ invoice.date }}`, `{{ amount }}`, `{{ seller.name }}`, `{{ site_name }}`,
`{{ product }}` (the invoice lines, comma-separated) and `{{ portal_url }}` (the sign-in page of the
statamic-payments customer account, where the invoice can be downloaded; empty without it).
An import (`php please email-templates:import`) writes the shipped wording as an entry. On an
email-templates before 2.8, which has no registry, the mail is offered to that import as a source
instead.

The template is where a site keeps its own voice: "du" or "Sie", its own subject, its own sign-off.
To keep a slug the site already uses, point `delivery.template` at it.

Once an entry with that slug exists, it writes subject and text, in the layout email-templates wraps
it in; the PDF is attached as before and the sender rules above still apply. **Without an entry, or
without the addon, the built-in mail goes out unchanged.** `delivery.template` set to null or `''`
turns the template off.

## Selling to businesses

A seller who only sells to businesses has three cases, not twenty-seven. A supply to a business
abroad is taxed where the buyer sits (§ 3a Abs. 2 UStG), so no German VAT is charged in any of
them and what differs is the sentence on the document:

| Zone | Buyer | On the invoice |
|---|---|---|
| `de` | domestic | no VAT, § 19 UStG (or your ordinary rate) |
| `eu-b2b` | EU business with a confirmed VAT ID | no VAT, both VAT IDs, "Steuerschuldnerschaft des Leistungsempfängers" plus the English line (§ 14a Abs. 1 UStG) |
| `third-country-b2b` | business outside the EU | no VAT, "Leistung im Inland nicht steuerbar" / "Not taxable in Germany" |

### The gate

Put the middleware on your own checkout route. It refuses a buyer with no country, no company
name, an EU buyer without a confirmed VAT ID, and a third-country buyer who has not said they are
buying as a business:

```php
Route::post('/checkout', CheckoutController::class)
    ->middleware('invoices.business-buyer');
```

On admission it merges the frozen check into the request as `vat_id_check`. Put that into the
payment's `meta` and the invoice reads it from there — nothing asks the confirmation service
twice, and nothing looks it up again at render time.

`POST /!/invoices/buyer-check` answers the same question for a form while the buyer is typing. It
is a convenience, not the gate: a client can ignore it, and the middleware asks again on the
server.

### When the confirmation service is down

The purchase goes through. The check comes back `pending`, the invoice says "VAT ID provided,
verification pending", and the case appears under **Utilities → USt-IdNr.-Prüfungen** in the
Control Panel. `php artisan invoices:recheck-vat-ids` asks again later and writes what it found
into `invoice_vat_id_checks` — never into the invoice, which does not change. The command exits
non-zero only when a number that was pending now comes back invalid, so it can sit in a schedule
without teaching anybody to ignore it.

The distinction it is built around: `valid: false` is an answer and means invalid; a timeout, a
500, an unreadable body or VIES' own `MS_UNAVAILABLE` inside an HTTP 200 are non-answers and mean
pending. Collapsing the two would tell a business with a correct number that it is wrong.

### Configuration

```php
'tax' => [
    'business_only' => ['enabled' => true, 'require_company' => true],
    'vat_id_check' => [
        'enabled' => true,      // off leaves every check "unchecked", so no EU sale gets through
        'service' => 'vies',
        'timeout' => 8,         // past it the check is pending, not invalid
        'cache_hours' => 168,   // only a *confirmed* number is remembered
    ],
    'merchant_vat_id' => env('INVOICES_SELLER_VAT_ID'),  // makes the enquiry a qualified one
],
```

Bind `Contracts\VatIdVerifier` to your own implementation to use the German BZSt enquiry
(§ 18e UStG) instead of VIES.

## Selling to consumers in other EU countries (OSS)

Once your B2C turnover into other member states passes €10,000 a year, a consumer in Austria pays
Austrian VAT. Switch `tax.oss.destination_taxation` on for that, and either write a zone for every
country you sell into, or let the addon supply the standard rates:

```php
'oss' => [
    'destination_taxation' => true,
    'shipped_rates' => true,          // off by default: nothing changes until you ask
    'shipped_rates_class' => 'standard',
],
```

`Support\EuStandardRates` holds the standard rate of all 27 member states with the date they were
read (`AS_OF`) and their sources. Every line taxed from that table says so in its notes. A zone you
write for a country always beats the table, which is how you correct a rate before the addon
catches up. For physical goods the table treats `reduced` as printed books and sheet music
in AT, DE, ES, FR, NL and SE (20 December 2026). Configure your own zones for other countries or
other goods using that class. A business with a confirmed VAT ID
still gets reverse charge, and `tax.small_business` still switches everything off. Check the rates
of the countries you actually sell into; this is the addon's reading of published tables, not tax
advice.

Every invoice line keeps the mechanism and the place of supply the rules decided (`tax_mechanism`,
`place_of_supply`), so the tax report can say where the tax is owed a year later.

## Exports for tax and bookkeeping

**Control Panel → Utilities → Invoice export** (permission `access invoice-exports utility`), for
the brand you are looking at:

- **Tax report** for any period: net, tax and gross per treatment (taxable, small business, reverse
  charge, exempt, …), place of supply and rate, credit notes subtracted. Under § 19 the turnover is
  listed with a tax of zero. Tax owed in other member states (the OSS figure) is shown separately.
- **Documents as CSV**, one row per document and rate, credit notes with a minus. Three profiles:
  semicolon with UTF-8 (Excel, DATEV, Lexware Office), semicolon with Windows-1252, comma with a
  decimal point. The column names are fixed German headers, so a saved import mapping keeps working.
- **PDF archive**: every document of the period in one ZIP, built by a queued job
  (`BuildPdfArchive`, timeout 1800 seconds) and stored on `invoices.export.disk` (private, `local`
  by default) until it is downloaded. Set `retry_after` of your queue connection above 1800,
  otherwise a second worker starts the same archive while the first is still rendering. A job the
  queue gives up on shows as failed on the screen.

Text columns that start with `=`, `+`, `-`, `@`, a tab or a carriage return get a leading apostrophe,
so a spreadsheet opens them as text rather than running them as a formula.

**Upgrading to 2.2:** run `php artisan migrate` before the next sale. The writer fills two new
columns on `invoice_items`, and an invoice written before the migration has run fails.

The same from the command line, with any combination of delimiter, encoding and decimal mark:

```bash
php artisan invoices:export csv --month=2026-08 --output=august.csv
php artisan invoices:export report --quarter=2026-Q3
php artisan invoices:export pdf --year=2025 --output=belege-2025.zip   # or --queue
```

Periods: `--from/--to`, `--month`, `--quarter`, `--year`, in the application's time zone. Lines
written before 2.2 carry no mechanism and place of supply; the export derives both from the
document and says how many it derived.

**Console and scheduled runs on a multi-brand host.** `invoices:pending`, `invoices:retry`,
`invoices:recheck-vat-ids` and `invoices:export` run once per brand, on that brand's rows and with
the settings saved for it (seller, delivery, tax); `--brand=<handle or id>` restricts a run to one.
`invoices:release` sends under the invoice's own brand. `invoices:brand-check` and `invoices:held`
stay cross-brand on purpose. Without `--output` a CSV on standard output needs `--brand`; with
`--output=belege.csv` every brand gets its own file (`belege_marke-2.csv`). Single-brand installs
are unaffected.

## What it deliberately does not do

- **Bookkeeping, a native DATEV EXTF batch, dunning.** The CSV imports into bookkeeping software;
  posting accounts are that software's job.
- **Storing the PDF.** It is generated on demand and byte-identical every time, so a stored copy
  would be a second source of truth with nothing to add — and a disk to manage, back up and keep
  for ten years.
- **E-invoicing (ZUGFeRD, XRechnung, EN 16931).** A PDF is a picture of an invoice, not a
  structured one. German B2B issuing obligations phase in from 2027; that is a format, a validator
  and a profile decision, and it is its own piece of work rather than a flag on this one.
- **Sending the credit note.** `CreditNoteIssued` fires and nothing listens. Whether a reversal
  should land in the buyer's inbox on its own, or beside the refund the provider already announced,
  is a decision the host has to make.
- **Re-sending by hand.** A delivery that fails is logged with the invoice number and the reason;
  there is no `invoices:send` yet. A held invoice is released on the command line
  (`invoices:release`), not in the Control Panel.
- **The OSS threshold.** Below €10,000 of annual turnover into other EU countries the seller's own
  rate applies; above it, the recipient's. That is a state over time and needs a turnover figure,
  which is a bookkeeping question rather than a per-line one. The seam is named in the code, and the
  rates for the other side of it ship with the addon (see OSS above).
  The same threshold matters under **§ 19**: a small business selling to a consumer in another
  member state above it owes that country's VAT unless it uses the EU small business scheme
  (§ 19a UStG). `tax.small_business.eu_threshold_mode` and `eu_scheme` tell the addon which case
  you are in; it warns on the result, it does not decide. None of this is tax advice.
- **Deciding what a VAT ID means without being asked.** The confirmation is a network call, so it
  lives outside the calculation: `TaxRules` still only ever sees a shape and a verdict handed to
  it. See "Selling to businesses" below for the part that does the asking.
