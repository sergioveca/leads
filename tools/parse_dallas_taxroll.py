#!/usr/bin/env python3
"""Parse Dallas County's (TX) tax roll (TRW) into a list of delinquent residential accounts.

Inputs (both free on the county's sites):
- trwfile.NNNNNN.zip, Dallas County Tax Office (weekly; "Tax Roll (TRW) File Layout" form TRW-02, 2026): one
  fixed-width record per account, tax year and jurisdiction. Delinquent = levy balance left on a record whose
  due date has passed.
- DCAD<year>_CURRENT.ZIP, Dallas Central Appraisal District data products: property address, state property
  code (SPTD), values, year built, deed date. The TRW has no property class or full address.

Output CSV: the same columns as tools/parse_tarrant_taxroll.py plus city, zip (property city/zip from DCAD).
Residential only: SPTD A11 single family, A12 townhouse, A13 condo, A20 mobile home on owner's land, B11/B12
(residential division: duplexes, small multifamily), M31 mobile home on leased space.

    python3 tools/parse_dallas_taxroll.py trwfile.762838.zip DCAD2026_CURRENT.ZIP out.csv
"""
import csv
import io
import re
import sys
import zipfile
from collections import Counter
from datetime import datetime

RESIDENTIAL = {"A11", "A12", "A13", "A20", "B11", "B12", "M31"}

COLUMNS = ["account", "tad_account", "sptb", "address", "owner1", "owner2", "mail_address", "mail_city", "mail_state",
           "mail_zip", "exemptions", "year_built", "sqft", "deed_date", "land_value", "impr_value", "delinquent_due",
           "delinquent_years", "first_year", "lawsuit_number", "lawsuit_filed", "judgment_date", "bankruptcy_filed",
           "homestead", "over65", "roll_date", "city", "zip"]

UNIT = re.compile(r"^(STE|SUITE|APT|UNIT|BLDG|TRLR|LOT|SPC|SPACE|#)(\s|\d|$)", re.I)
STREET = re.compile(r"^(\d|P\.?\s*O\.?\s*BOX|PO BOX|BOX |RR |HC |PMB )", re.I)


def f(line, a, b):
    """Field at 1-based inclusive positions a..b, trimmed."""
    return line[a - 1:b].strip()


def cents(s):
    """Numeric field with an assumed 2-place decimal."""
    s = s.strip()
    neg = s.endswith("-") or s.startswith("-")
    s = s.strip("-+")
    try:
        v = int(s or 0) / 100.0
    except ValueError:
        return 0.0
    return -v if neg else v


def ymd(s):
    """YYYYMMDD -> YYYY-MM-DD ('' when blank or invalid)."""
    s = s.strip()
    if len(s) != 8 or not s.isdigit() or s.startswith("0000"):
        return ""
    try:
        return datetime.strptime(s, "%Y%m%d").strftime("%Y-%m-%d")
    except ValueError:
        return ""


def mdy(s):
    s = s.strip()
    try:
        d = datetime.strptime(s, "%m/%d/%Y")
    except ValueError:
        return ""
    return "" if d.year < 1901 else d.strftime("%Y-%m-%d")


def num(s):
    try:
        return float((s or "").strip() or 0)
    except ValueError:
        return 0.0


def member(z, pattern):
    for n in z.namelist():
        if re.search(pattern, n.rsplit("/", 1)[-1], re.I) and not n.endswith("/"):
            return n
    raise SystemExit(f"{pattern} not found in zip: {z.namelist()[:20]}")


def lines(z, name):
    with z.open(name) as fh:
        for raw in io.TextIOWrapper(fh, encoding="latin-1", newline=""):
            yield raw.rstrip("\r\n")


def dcad_rows(z, name, wanted):
    """DCAD CSV rows (dicts) whose ACCOUNT_NUM is in `wanted`."""
    with z.open(member(z, "^" + re.escape(name) + "$")) as fh:
        r = csv.reader(io.TextIOWrapper(fh, encoding="latin-1", newline=""))
        head = next(r)
        i = head.index("ACCOUNT_NUM")
        for row in r:
            if len(row) == len(head) and row[i].strip() in wanted:
                yield dict(zip(head, row))


def cause_date(cause, fallback):
    """Filing year from a Dallas tax suit cause number (TX-22-01916, TX-2022-01916) as YYYY-01-01."""
    m = re.match(r"^\s*[A-Z]{1,4}-?(\d{2}|\d{4})-", cause or "")
    if not m:
        return fallback
    y = int(m.group(1))
    y = y + 2000 if y < 100 and y <= int(fallback[2:4] or 99) else (y + 1900 if y < 100 else y)
    return f"{y}-01-01" if 1980 <= y <= int(fallback[:4] or 2100) else fallback


def split_mail(lines_):
    """Owner block lines -> (extra name lines, street line(s)). The street is the first line that looks like one."""
    lines_ = [x for x in lines_ if x]
    for i, x in enumerate(lines_):
        if STREET.match(x):
            names = [n for n in lines_[:i] if not UNIT.match(n)]
            units = [n for n in lines_[:i] if UNIT.match(n)]
            return names, " ".join(lines_[i:] + units)
    return lines_[:-1], (lines_[-1] if lines_ else "")


def parse(trw_zip, dcad_zip, out_path):
    """Returns a dict of counts; writes the CSV."""
    z = zipfile.ZipFile(trw_zip)
    flat = member(z, r"^flat\d*\.")
    m = re.search(r"\.(\d{8})\.", flat)
    roll_date = datetime.strptime(m.group(1), "%Y%m%d").strftime("%Y-%m-%d") if m else ""
    roll_key = roll_date.replace("-", "")

    # pass 1: TRW -> per account unpaid past-due years, suit, bankruptcy, exemptions, mailing
    records = 0
    acc = {}
    for line in lines(z, flat):
        if len(line) < 440:
            continue
        records += 1
        due_date = f(line, 101, 108)
        bal = cents(f(line, 111, 121))
        if bal <= 0 or not due_date.isdigit() or (roll_key and due_date >= roll_key):
            continue
        account = f(line, 1, 34)
        try:
            year = int(f(line, 35, 38))
        except ValueError:
            continue
        a = acc.get(account)
        if a is None:
            a = acc[account] = {"years": {}, "suit": "", "cause": "", "bank": "", "hs": False, "o65": False,
                                "defer": False, "owner": [], "city": "", "state": "", "zip": "", "situs": "", "ymax": 0}
        a["years"][year] = a["years"].get(year, 0.0) + bal
        if f(line, 122, 122) and not a["suit"]:
            a["suit"], a["cause"] = f(line, 122, 122), f(line, 123, 162)
        if f(line, 163, 163):
            a["bank"] = f(line, 164, 203) or f(line, 163, 163)
        a["hs"] |= f(line, 88, 88) == "Y"
        a["o65"] |= f(line, 89, 89) == "Y"
        a["defer"] |= f(line, 219, 219) == "D"
        if year >= a["ymax"]:  # newest year's owner block and situs
            a["ymax"] = year
            a["owner"] = [f(line, 226, 265), f(line, 266, 305), f(line, 306, 345), f(line, 346, 385)]
            a["city"], a["state"], a["zip"] = f(line, 386, 425), f(line, 426, 427), f(line, 428, 439)[:5]
            no, name = f(line, 441, 448).lstrip("0"), f(line, 449, 488)
            a["situs"] = f"{no} {name.split(',')[0].strip()}".strip()

    # pass 2: DCAD -> class, values, address, owner names, deed date, year built
    d = zipfile.ZipFile(dcad_zip)
    wanted = set(acc)
    appr = {}
    sptd_all = Counter()
    for r in dcad_rows(d, "ACCOUNT_APPRL_YEAR.CSV", wanted):
        sptd = r.get("SPTD_CODE", "").strip().upper()
        div = r.get("DIVISION_CD", "").strip().upper()
        sptd_all[(div, sptd)] += 1
        if sptd in RESIDENTIAL and div == "RES":
            appr[r["ACCOUNT_NUM"].strip()] = r
    info = {r["ACCOUNT_NUM"].strip(): r for r in dcad_rows(d, "ACCOUNT_INFO.CSV", set(appr))}
    res = {}
    for r in dcad_rows(d, "RES_DETAIL.CSV", set(appr)):
        res.setdefault(r["ACCOUNT_NUM"].strip(), r)

    rows = []
    unmatched = 0
    for account, ap in appr.items():
        a = acc[account]
        i = info.get(account)
        if i is None:
            unmatched += 1
            continue
        extra, mail = split_mail(a["owner"][1:])
        owner1 = i.get("OWNER_NAME1", "").strip().rstrip("&").strip() or a["owner"][0]
        owner2 = i.get("OWNER_NAME2", "").strip() or " ".join(extra)
        addr = " ".join(x for x in (i.get("STREET_NUM", "").strip(), i.get("STREET_HALF_NUM", "").strip(),
                                    i.get("FULL_STREET_NAME", "").strip()) if x)
        unit = i.get("UNIT_ID", "").strip()
        if unit:
            addr += f" #{unit}"
        city = re.sub(r"\s*\(.*\)$", "", i.get("PROPERTY_CITY", "").strip())
        rd = res.get(account, {})
        years = a["years"]
        due = round(sum(years.values()), 2)
        ex = []
        if a["hs"]:
            ex.append("HS")
        if a["o65"]:
            ex.append("OV65")
        if a["defer"]:
            ex.append("DEFERRAL")
        rows.append({
            "account": account,
            "tad_account": account,  # DCAD account number (17 chars)
            "sptb": ap["SPTD_CODE"].strip().upper(),
            "address": addr or a["situs"],
            "owner1": owner1,
            "owner2": owner2,
            "mail_address": mail,
            "mail_city": a["city"],
            "mail_state": a["state"],
            "mail_zip": a["zip"],
            "exemptions": "-".join(ex),
            "year_built": (rd.get("YR_BUILT", "").strip().lstrip("0")),
            "sqft": (rd.get("TOT_LIVING_AREA_SF", "").strip().lstrip("0")),
            "deed_date": mdy(i.get("DEED_TXFR_DATE", "")),
            "land_value": int(num(ap.get("LAND_VAL"))),
            "impr_value": int(num(ap.get("IMPR_VAL"))),
            "delinquent_due": f"{due:.2f}",
            "delinquent_years": len(years),
            "first_year": min(years),
            # the TRW flags a suit (A, L pending; J judgment) with its cause number but no dates: the filing year
            # comes from the cause number ("TX-22-01916" = 2022), else the roll date
            "lawsuit_number": a["cause"] if a["suit"] else "",
            "lawsuit_filed": cause_date(a["cause"], roll_date) if a["suit"] else "",
            "judgment_date": cause_date(a["cause"], roll_date) if a["suit"] == "J" else "",
            "bankruptcy_filed": roll_date if a["bank"] else "",
            "homestead": 1 if a["hs"] else 0,
            "over65": 1 if a["o65"] else 0,
            "roll_date": roll_date,
            "city": city,
            "zip": i.get("PROPERTY_ZIPCODE", "").strip()[:5],
        })

    rows.sort(key=lambda r: r["account"])
    with open(out_path, "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=COLUMNS)
        w.writeheader()
        w.writerows(rows)
    suits = Counter(acc[r["account"]]["suit"] for r in rows)
    return {
        "roll_date": roll_date, "records": records, "delinquent_accounts": len(acc), "rows": len(rows),
        "unmatched": unmatched, "with_suit": sum(1 for r in rows if r["lawsuit_filed"]),
        "with_judgment": sum(1 for r in rows if r["judgment_date"]), "suit_codes": dict(suits),
        "sptd_top": sptd_all.most_common(12),
    }


if __name__ == "__main__":
    if len(sys.argv) != 4:
        sys.exit(__doc__)
    for k, v in parse(sys.argv[1], sys.argv[2], sys.argv[3]).items():
        print(f"{k}: {v}")
