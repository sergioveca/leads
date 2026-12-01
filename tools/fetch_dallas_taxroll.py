#!/usr/bin/env python3
"""Download, parse and validate Dallas County's weekly tax roll (TRW, ~320 MB zip) joined with the appraisal
district's (DCAD) current data file (~200 MB zip).

    python3 tools/fetch_dallas_taxroll.py            # newest roll -> data/tx/dallas_tax_delinquent.csv
    python3 tools/fetch_dallas_taxroll.py --dry-run  # parse + validate only
    python3 tools/fetch_dallas_taxroll.py --force    # re-parse even if this roll was already loaded

Same contract as fetch_tarrant_taxroll.py: exit 1 on any problem so nothing bad is committed; GITHUB_OUTPUT gets
changed/rows/roll. Both sites allow downloads (robots.txt); a tool User-Agent (curl) like the other fetchers.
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
from parse_dallas_taxroll import parse  # noqa: E402

PAGE = "https://www.dallascounty.org/departments/tax/tax-roll.php"
SITE = "https://www.dallascounty.org"
DCAD_PAGE = "https://www.dallascad.org/DataProducts.aspx"
DCAD_SITE = "https://www.dallascad.org/"
UA = "curl/8.5.0 Leads/1.0 (+https://leads.4-return.com)"
DATA = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "data", "tx")
CSV = os.path.join(DATA, "dallas_tax_delinquent.csv")
SOURCE = os.path.join(DATA, "dallas_tax_delinquent.source.json")
MIN_ROWS = 5000


def output(**kv):
    path = os.environ.get("GITHUB_OUTPUT")
    if path:
        with open(path, "a") as fh:
            for k, v in kv.items():
                fh.write(f"{k}={v}\n")


def get(url):
    req = urllib.request.Request(url.replace(" ", "%20"), headers={"User-Agent": UA, "Accept": "*/*"})
    return urllib.request.urlopen(req, timeout=900)


def download(url, path):
    with get(url) as r, open(path, "wb") as fh:
        shutil.copyfileobj(r, fh, 1 << 20)
    print(f"Downloaded {url} ({os.path.getsize(path):,} bytes)")


def trw_url():
    html = get(PAGE).read().decode("utf-8", "replace")
    links = [u.strip() for u in re.findall(r'href="([^"]*trwfile\.\d+\.zip\s*)"', html, re.I)]
    if not links:
        sys.exit(f"No trwfile.NNN.zip link on {PAGE}")
    u = links[0]
    return u if u.startswith("http") else SITE + u


def dcad_url():
    """Newest DCAD<year>_CURRENT.ZIP whose year is not in the future (the next year's preliminary file appears early)."""
    html = get(DCAD_PAGE).read().decode("utf-8", "replace")
    found = {}
    for href in re.findall(r'href="(ViewPDFs\.aspx\?[^"]*DCAD(\d{4})_CURRENT\.zip)"', html, re.I):
        found[int(href[1])] = href[0]
    year = datetime.now(timezone.utc).year
    years = sorted(y for y in found if y <= year)
    if not years:
        sys.exit(f"No DCAD<year>_CURRENT.ZIP on {DCAD_PAGE}")
    href = found[years[-1]].replace("&amp;", "&").replace("\\", "%5C")
    return DCAD_SITE + href


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--force", action="store_true")
    ap.add_argument("--trw")
    ap.add_argument("--dcad")
    args = ap.parse_args()

    url = trw_url()
    name = url.rsplit("/", 1)[-1]
    print(f"Newest roll: {url}")
    prev = json.load(open(SOURCE)) if os.path.exists(SOURCE) else {}
    if prev.get("file") == name and not args.force and not args.dry_run and not args.trw:
        print(f"{name} already loaded ({prev.get('rows')} rows); nothing to do")
        output(changed="false")
        return

    tmp = tempfile.mkdtemp()
    try:
        trw = args.trw or os.path.join(tmp, name)
        if not args.trw:
            download(url, trw)
        dcad = args.dcad
        durl = ""
        if not dcad:
            durl = dcad_url()
            dcad = os.path.join(tmp, "dcad.zip")
            download(durl, dcad)
        out = os.path.join(tmp, "out.csv")
        st = parse(trw, dcad, out)
        for k, v in st.items():
            print(f"  {k}: {v}")
        problems = []
        if st["rows"] < MIN_ROWS:
            problems.append(f"only {st['rows']} delinquent residential accounts (expected {MIN_ROWS}+)")
        if st["delinquent_accounts"] and st["unmatched"] > 0.2 * st["rows"]:
            problems.append(f"{st['unmatched']} accounts missing from the DCAD file")
        if prev.get("rows") and st["rows"] < 0.5 * int(prev["rows"]):
            problems.append(f"{st['rows']} rows is less than half of the previous roll ({prev['rows']})")
        if problems:
            sys.exit("Validation failed: " + "; ".join(problems))
        print(f"Parsed {st['rows']} delinquent residential accounts ({st['with_suit']} with a tax suit)")
        if args.dry_run:
            print("Dry run: nothing written")
            output(changed="false", rows=st["rows"], roll=st["roll_date"])
            return
        os.makedirs(DATA, exist_ok=True)
        shutil.move(out, CSV)
        json.dump({"file": name, "url": url, "dcad_url": durl, "roll_date": st["roll_date"], "rows": st["rows"],
                   "with_suit": st["with_suit"], "with_judgment": st["with_judgment"],
                   "fetched_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}, open(SOURCE, "w"), indent=2)
        print(f"Wrote {CSV}")
        output(changed="true", rows=st["rows"], roll=st["roll_date"])
    finally:
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == "__main__":
    main()
