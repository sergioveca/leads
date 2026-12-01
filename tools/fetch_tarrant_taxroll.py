#!/usr/bin/env python3
"""Find, download, parse and validate Tarrant County's newest tax roll export (weekly, ~400 MB zip).

    python3 tools/fetch_tarrant_taxroll.py            # newest roll -> data/tx/tarrant_tax_delinquent.csv
    python3 tools/fetch_tarrant_taxroll.py --dry-run  # parse + validate only
    python3 tools/fetch_tarrant_taxroll.py --force    # re-parse even if this roll was already loaded

Same contract as the Michigan fetchers: exit 1 on any problem so nothing bad is committed; GITHUB_OUTPUT gets
changed/rows/roll. The county's front end wants a tool User-Agent (curl), like Wayne's.
"""
import argparse
import json
import os
import re
import shutil
import sys
import tempfile
import urllib.request
from datetime import datetime, timezone

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from parse_tarrant_taxroll import parse  # noqa: E402

PAGE = "https://www.tarrantcountytx.gov/content/main/en/tax/property-tax/tarrant-county-tax-roll.html"
SITE = "https://www.tarrantcountytx.gov"
UA = "curl/8.5.0 Leads/1.0 (+https://leads.4-return.com)"
DATA = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "data", "tx")
CSV = os.path.join(DATA, "tarrant_tax_delinquent.csv")
SOURCE = os.path.join(DATA, "tarrant_tax_delinquent.source.json")
MIN_ROWS = 5000  # Nov 2026 roll: 16,244 delinquent residential accounts


def output(**kv):
    path = os.environ.get("GITHUB_OUTPUT")
    if path:
        with open(path, "a") as fh:
            for k, v in kv.items():
                fh.write(f"{k}={v}\n")


def get(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept": "*/*"})
    return urllib.request.urlopen(req, timeout=600)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--force", action="store_true")
    ap.add_argument("--zip-url")
    args = ap.parse_args()

    url = args.zip_url
    if not url:
        html = get(PAGE).read().decode("utf-8", "replace")
        links = sorted(set(re.findall(r'href="([^"]*TaxRoll(\d{8})\.zip)"', html, re.I)), key=lambda x: x[1])
        if not links:
            sys.exit(f"No TaxRollYYYYMMDD.zip link on {PAGE}")
        url = links[-1][0]
        url = url if url.startswith("http") else SITE + url
    name = url.rsplit("/", 1)[-1]
    print(f"Newest roll: {url}")

    prev = {}
    if os.path.exists(SOURCE):
        prev = json.load(open(SOURCE))
    if prev.get("file") == name and not args.force and not args.dry_run:
        print(f"{name} already loaded ({prev.get('rows')} rows); nothing to do")
        output(changed="false")
        return

    tmp = tempfile.mkdtemp()
    try:
        zpath = os.path.join(tmp, name)
        with get(url) as r, open(zpath, "wb") as fh:
            shutil.copyfileobj(r, fh, 1 << 20)
        print(f"Downloaded {os.path.getsize(zpath):,} bytes")
        out = os.path.join(tmp, "out.csv")
        st = parse(zpath, out)
        for k, v in st.items():
            print(f"  {k}: {v}")
        problems = []
        if st["stats_master"] and int(st["stats_master"].replace(",", "")) != st["master"]:
            problems.append(f"Master.DAT has {st['master']} records, Stats.txt says {st['stats_master']}")
        if st["stats_rec"] and int(st["stats_rec"].replace(",", "")) != st["rec"]:
            problems.append(f"Rec.DAT has {st['rec']} records, Stats.txt says {st['stats_rec']}")
        if st["rows"] < MIN_ROWS:
            problems.append(f"only {st['rows']} delinquent residential accounts (expected {MIN_ROWS}+)")
        if prev.get("rows") and st["rows"] < 0.5 * int(prev["rows"]):
            problems.append(f"{st['rows']} rows is less than half of the previous roll ({prev['rows']})")
        if problems:
            sys.exit("Validation failed: " + "; ".join(problems))
        print(f"Parsed {st['rows']} delinquent residential accounts ({st['with_suit']} with a tax suit, {st['with_judgment']} with a judgment)")
        if args.dry_run:
            print("Dry run: nothing written")
            output(changed="false", rows=st["rows"], roll=st["roll_date"])
            return
        os.makedirs(DATA, exist_ok=True)
        shutil.move(out, CSV)
        json.dump({"file": name, "url": url, "roll_date": st["roll_date"], "rows": st["rows"],
                   "with_suit": st["with_suit"], "with_judgment": st["with_judgment"],
                   "fetched_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}, open(SOURCE, "w"), indent=2)
        print(f"Wrote {CSV}")
        output(changed="true", rows=st["rows"], roll=st["roll_date"])
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == "__main__":
    main()
