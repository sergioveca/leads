#!/usr/bin/env python3
"""Parse the Tarrant County (TX) tax roll export into a list of delinquent residential accounts.

Input: TaxRollYYYYMMDD.ZIP from tarrantcountytx.gov (Master.DAT 781-byte records, Rec.DAT 267-byte records,
Stats.txt control totals; layout "Tax Roll Record Definition", Nov 3, 2026). Positions below are 1-based inclusive.

Output CSV (one row per account with unpaid prior-year taxes, residential only: SPTB codes A*, B*, M*):
account, tad_account, sptb, address, owner1, owner2, mail_address, mail_city, mail_state, mail_zip, exemptions,
year_built, sqft, deed_date, land_value, impr_value, delinquent_due, delinquent_years, first_year,
lawsuit_number, lawsuit_filed, judgment_date, bankruptcy_filed, roll_date

    python3 tools/parse_tarrant_taxroll.py TaxRoll20261125.zip out.csv
"""
import csv
import io
import re
import sys
import zipfile
from collections import Counter
from datetime import datetime

# Master.DAT stores the state property category (SPTB) as a 3-digit number; the county's "SPTB Codes" table maps
# it to the Texas code. Residential = A (single-family), B (2-4 units / multifamily), M (mobile homes).
RESIDENTIAL = {
    "039": "A", "001": "A1", "020": "A2", "018": "A3", "023": "A4",
    "004": "B1", "005": "B2", "011": "B3", "015": "B4",
    "052": "M", "053": "MO", "029": "M1", "057": "M2", "014": "M3", "059": "M4",
}
# Roll codes: 01 real property, 09 mobile home (02 personal property, 03 minerals are left out).
ROLLS = ("01", "09")

COLUMNS = ["account", "tad_account", "sptb", "address", "owner1", "owner2", "mail_address", "mail_city", "mail_state",
           "mail_zip", "exemptions", "year_built", "sqft", "deed_date", "land_value", "impr_value", "delinquent_due",
           "delinquent_years", "first_year", "lawsuit_number", "lawsuit_filed", "judgment_date", "bankruptcy_filed",
           "homestead", "over65", "roll_date"]

# Owner Exemption Codes are numbers joined by hyphens ("1-2-52"); per the county's Exemption Type Codes table
# 1 = HS001 general homestead, 3 = OV003 over 65 (the letter forms are accepted too).
HOMESTEAD = {"1", "HS001", "HS"}
OVER65 = {"3", "OV003", "OO65", "OV65"}


def f(line, a, b):
    """Field at 1-based inclusive positions a..b, trimmed."""
    return line[a - 1:b].strip()


def date(s):
    """MM/DD/YYYY -> YYYY-MM-DD; blank / 01/01/9999 / junk -> ''."""
    s = s.strip()
    if not s or s.endswith("9999"):
        return ""
    try:
        return datetime.strptime(s, "%m/%d/%Y").strftime("%Y-%m-%d")
    except ValueError:
        return ""


def num(s):
    try:
        return float(s.strip() or 0)
    except ValueError:
        return 0.0


def member(z, name):
    for n in z.namelist():
        if n.lower().rsplit("/", 1)[-1] == name.lower():
            return n
    raise SystemExit(f"{name} not found in zip: {z.namelist()}")


def lines(z, name):
    with z.open(member(z, name)) as fh:
        for raw in io.TextIOWrapper(fh, encoding="latin-1", newline=""):
            yield raw.rstrip("\r\n")


def stats(z):
    out = {}
    for line in lines(z, "Stats.txt"):
        if ":" in line:
            k, v = line.split(":", 1)
            out[k.strip()] = v.strip()
    return out


def parse(zip_path, out_path):
    """Returns a dict of counts; writes the CSV."""
    z = zipfile.ZipFile(zip_path)
    st = stats(z)
    roll_date = date(st.get("Accounts Paid Through", "")) or ""
    m = re.search(r"(\d{8})", zip_path.rsplit("/", 1)[-1])
    if not roll_date and m:
        roll_date = datetime.strptime(m.group(1), "%Y%m%d").strftime("%Y-%m-%d")

    # pass 1: receivables -> per account unpaid prior years, lawsuit, judgment, bankruptcy
    rec_count = 0
    max_year = 0
    acc = {}
    for line in lines(z, "Rec.DAT"):
        if not line.strip():
            continue
        rec_count += 1
        try:
            year = int(f(line, 31, 34))
        except ValueError:
            continue
        max_year = max(max_year, year)
        due = num(f(line, 79, 90))
        suit = date(f(line, 139, 148))
        judg = date(f(line, 111, 120))
        bk = date(f(line, 167, 176))
        if due <= 0 and not suit and not judg and not bk:
            continue
        a = acc.setdefault(f(line, 1, 30), {"years": {}, "suit": "", "suit_no": "", "judg": "", "bk": ""})
        if due > 0:
            a["years"][year] = a["years"].get(year, 0.0) + due
        if suit > a["suit"]:
            a["suit"], a["suit_no"] = suit, f(line, 121, 138)
        a["judg"] = max(a["judg"], judg)
        a["bk"] = max(a["bk"], bk)

    # delinquent = owes for a tax year before the current one (the current levy is due Jan 31)
    def delinquent(a):
        return {y: d for y, d in a["years"].items() if y < max_year and d > 0}

    master_count = 0
    sptb_all = Counter()
    rows = []
    for line in lines(z, "Master.DAT"):
        if not line.strip():
            continue
        master_count += 1
        account = f(line, 1, 30)
        a = acc.get(account)
        prior = num(f(line, 713, 724))
        if a is None and prior <= 0:
            continue
        years = delinquent(a) if a else {}
        if not years and prior <= 0:
            continue
        sptb = f(line, 31, 33).upper()
        roll = f(line, 34, 35)
        sptb_all[(sptb, roll)] += 1
        if sptb not in RESIDENTIAL or roll not in ROLLS:
            continue
        sptb = RESIDENTIAL[sptb]
        street_no = f(line, 224, 230).lstrip("0")
        street = f(line, 199, 223)
        mail = " ".join(x for x in (f(line, 427, 456), f(line, 457, 486)) if x)
        ex = {x.strip().upper() for x in f(line, 597, 611).split("-") if x.strip()}
        due = round(sum(years.values()), 2) if years else round(prior, 2)
        rows.append({
            "account": account,
            # TAD (appraisal district) account = the tax account's last 8 digits; DealMachine's APN for Tarrant
            "tad_account": account[-8:] if account.isdigit() and len(account) == 11 else account,
            "sptb": sptb,
            "address": f"{street_no} {street}".strip() if street else "",
            "owner1": f(line, 327, 376),
            "owner2": f(line, 377, 426),
            "mail_address": mail,
            "mail_city": f(line, 487, 516),
            "mail_state": f(line, 517, 536),
            "mail_zip": f(line, 537, 554)[:5],
            "exemptions": f(line, 597, 611),
            "year_built": f(line, 243, 246).lstrip("0"),
            "sqft": f(line, 231, 236).lstrip("0"),
            "deed_date": date(f(line, 587, 596)),
            "land_value": int(num(f(line, 667, 677))),
            "impr_value": int(num(f(line, 678, 688))),
            "delinquent_due": f"{due:.2f}",
            "delinquent_years": len(years) or 1,
            "first_year": min(years) if years else "",
            "lawsuit_number": a["suit_no"] if a else "",
            "lawsuit_filed": a["suit"] if a else "",
            "judgment_date": a["judg"] if a else "",
            "bankruptcy_filed": a["bk"] if a else "",
            "homestead": 1 if ex & HOMESTEAD else 0,
            "over65": 1 if ex & OVER65 else 0,
            "roll_date": roll_date,
        })

    rows.sort(key=lambda r: r["account"])
    with open(out_path, "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=COLUMNS)
        w.writeheader()
        w.writerows(rows)
    return {
        "roll_date": roll_date, "max_year": max_year, "master": master_count, "rec": rec_count,
        "stats_master": st.get("Total Master Records", ""), "stats_rec": st.get("Total Receivable Records", ""),
        "delinquent_any_type": sum(sptb_all.values()), "rows": len(rows),
        "with_suit": sum(1 for r in rows if r["lawsuit_filed"]), "with_judgment": sum(1 for r in rows if r["judgment_date"]),
        "sptb_top": sptb_all.most_common(15),
    }


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    for k, v in parse(sys.argv[1], sys.argv[2]).items():
        print(f"{k}: {v}")
