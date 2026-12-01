<?php
declare(strict_types=1);

namespace Leads\Sources;

/**
 * Dallas County (TX) tax roll, Kortwin workspace. tools/fetch_dallas_taxroll.py (weekly GitHub workflow
 * "Dallas tax roll") joins the Tax Office's TRW file with the appraisal district (DCAD) data into
 * data/tx/dallas_tax_delinquent.csv, same columns as Tarrant's plus the property city/zip. Imported the same way.
 * Parcel ids are "TX-DAL-<DCAD account>"; apn = DCAD account.
 */
final class DallasTaxRoll extends TarrantTaxRoll
{
    public const JOB = 'dallas_taxroll';
    public const SOURCE = 'Dallas County Tax Office';
    public const PREFIX = 'TX-DAL-';
    public const COUNTY = 'DALLAS';
    public const KEY = 'dallas';
}
