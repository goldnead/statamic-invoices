<?php

declare(strict_types=1);

namespace Goldnead\Invoices\Support;

/**
 * The standard VAT rate of every EU member state, with the date it was read.
 *
 * A data source, not a rule. {@see TaxRules} only reaches for it when an
 * installation has switched it on (`tax.oss.shipped_rates`) *and* destination
 * taxation applies (`tax.oss.destination_taxation`), i.e. for a consumer in
 * another member state once the seller is past the 10.000 € threshold
 * (§ 3a Abs. 5 Satz 3, § 3c Abs. 4 UStG). Everything else keeps answering as
 * before, which is the promise to installations that never asked for this.
 *
 * **The table ages.** Member states change their rates, usually on 1 January or
 * 1 July, with a few months' notice. Every result that used this table carries
 * {@see self::AS_OF} in its notes, so an invoice written from a stale table
 * says which table it was written from. A zone the operator writes for a
 * country always beats this table, which is the way to correct a rate before
 * the addon catches up.
 *
 * Basis points, as everywhere in this addon: 1900 is 19 %, 2550 is 25,5 %.
 *
 * This is the addon's reading of published tables, not tax advice. Check the
 * rate of every country you actually sell into against the primary source
 * before the first invoice goes out.
 */
final class EuStandardRates
{
    /**
     * The day the rates below were last checked against the sources.
     */
    public const AS_OF = '2026-02-02';

    /**
     * Where the rates come from. The first is the primary source, filled in by
     * the member states themselves; the other two are the tables the values
     * were read from and cross-checked against each other.
     *
     * Changes the tables name since 2024: Finland 24 → 25,5 % (1.9.2024),
     * Slovakia 20 → 23 % (1.1.2025), Estonia 22 → 24 % (1.7.2025),
     * Romania 19 → 21 % (1.8.2025).
     *
     * @var list<string>
     */
    public const SOURCES = [
        'European Commission, Taxes in Europe Database (TEDB): https://ec.europa.eu/taxation_customs/tedb/',
        'Tax Foundation, "2026 VAT Rates in Europe", as of January 2026: https://taxfoundation.org/data/all/eu/value-added-tax-vat-rates-europe/',
        'Fiscalead, "VAT rates in Europe in 2026", 2 February 2026: https://www.fiscalead.com/en/vat-rates-in-europe-in-2026-full-review-by-country/',
    ];

    /**
     * Standard rate per member state, ISO 3166-1 alpha-2 (Greece is GR here,
     * EL only in VAT IDs), in basis points.
     *
     * @var array<string, int>
     */
    public const RATES = [
        'AT' => 2000,
        'BE' => 2100,
        'BG' => 2000,
        'CY' => 1900,
        'CZ' => 2100,
        'DE' => 1900,
        'DK' => 2500,
        'EE' => 2400,
        'ES' => 2100,
        'FI' => 2550,
        'FR' => 2000,
        'GR' => 2400,
        'HR' => 2500,
        'HU' => 2700,
        'IE' => 2300,
        'IT' => 2200,
        'LT' => 2100,
        'LU' => 1700,
        'LV' => 2100,
        'MT' => 1800,
        'NL' => 2100,
        'PL' => 2300,
        'PT' => 2300,
        'RO' => 2100,
        'SE' => 2500,
        'SI' => 2200,
        'SK' => 2300,
    ];

    /**
     * Printed books and sheet music only, checked 2026-12-20. Missing = unknown.
     * EU Commission https://europa.eu/youreurope/business/finance-and-tax/vat/vat-rules-rates/index_en.htm
     * Product scope checked separately (the EU overview lists several rates):
     * AT UStG 1994 § 10 (2), Anlage 1, CN 4901/4904 (RIS, Gesetzesnummer 10004873).
     * DE UStG § 12 (2), https://www.gesetze-im-internet.de/ustg_1980/anlage_2.html (49).
     * FR https://bofip.impots.gouv.fr/bofip/1437-PGP.html/identifiant=BOI-TVA-LIQ-30-10-40-20260729
     * ES Art. 91.Dos.1.2 https://www.boe.es/buscar/act.php?id=BOE-A-1992-28740#a91
     * NL (losse muziekuitgaven) https://www.belastingdienst.nl/wps/wcm/connect/bldcontentnl/belastingdienst/zakelijk/btw/tarieven_en_vrijstellingen/goederen_9_btw/boeken_en_periodieken/boeken/
     * SE 9 kap. 9 § https://www.riksdagen.se/sv/dokument-och-lagar/dokument/svensk-forfattningssamling/mervardesskattelag-2023200_sfs-2023-200/
     */
    public const PRINT_RATES = ['AT' => 1000, 'DE' => 700, 'ES' => 400, 'FR' => 550, 'NL' => 900, 'SE' => 600];

    public const PRINT_AS_OF = '2026-12-20';

    /** The standard rate of one member state, or null for anything else. */
    public static function for(string $country): ?int
    {
        return self::RATES[strtoupper($country)] ?? null;
    }

    /**
     * The zone {@see TaxRules} would have found had the operator written it:
     * one country, one rate, under the tax class the table stands for.
     *
     * @return array{0: string, 1: array{countries: list<string>, rates: array<string, int>, shipped: true}}|null
     */
    public static function zoneFor(string $country, string $taxClass): ?array
    {
        $country = strtoupper($country);
        $rate = self::for($country);

        if ($rate === null) {
            return null;
        }

        return ['eu-'.strtolower($country), [
            'countries' => [$country],
            'rates' => [$taxClass => $rate],
            'shipped' => true,
        ]];
    }
}
