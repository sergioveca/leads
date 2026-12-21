#!/usr/bin/env bash
# Signs in to a running dev server (php -S) and checks the main pages render without errors.
# Usage: tests/http_smoke.sh http://127.0.0.1:8080 admin@example.com password parcel_id
set -euo pipefail
BASE=$1 EMAIL=$2 PASS=$3 PID=$4
JAR=$(mktemp) fails=0

csrf() { grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
page() { # page <path> <must-contain>
  local body code
  body=$(curl -sS -b "$JAR" -c "$JAR" -w '\n%{http_code}' "$BASE$1")
  code=${body##*$'\n'}; body=${body%$'\n'*}
  if [ "$code" = 200 ] && grep -qF -- "$2" <<<"$body" && ! grep -q 'Something went wrong\|Fatal error\|Warning:' <<<"$body"; then
    echo "ok   GET $1"
  else
    echo "FAIL GET $1 (HTTP $code)"; grep -m3 -i 'error\|warning' <<<"$body" || true; fails=$((fails+1))
  fi
}

TOKEN=$(curl -sS -c "$JAR" "$BASE/login" | csrf)
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data-urlencode "_csrf=$TOKEN" --data-urlencode "email=$EMAIL" --data-urlencode "password=$PASS" "$BASE/login"

page / "Pipeline"
page /leads "Working pool"
page "/leads?view=delivered&status=any&sort=delivered" "Delivered to clients"
page "/leads?view=all&status=dead&min=0" "Dead / not interested"
page "/lead?id=$PID" "Exclusive to"
page /admin "Run all jobs until done"
page /admin " EST"

# one round of "Run all jobs until done" (real jobs, ~50 s) answers with JSON listing what is left
TOKEN=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/admin" | csrf)
RUN=$(curl -sS -b "$JAR" -c "$JAR" --max-time 90 --data-urlencode "_csrf=$TOKEN" "$BASE/admin/run.json")
if grep -q '"pending"' <<<"$RUN" && grep -q '"log"' <<<"$RUN"; then echo "ok   POST /admin/run.json: $(cut -c1-300 <<<"$RUN")"; else echo "FAIL /admin/run.json: $(cut -c1-300 <<<"$RUN")"; fails=$((fails+1)); fi
page /lists "Tired landlords"
page / "Wayne and Macomb County Treasurers"
page /leads "Suggested searches"
page "/leads?all%5B%5D=sheriff_sale&s=sheriff" "Small list, highest urgency"
page "/leads?m%5Blandlord%5D=all&m%5Bblight%5D=any&m%5Bfire%5D=any&min=0" "Motivators"
page "/leads?stack=2&min=0&ptype=house" "Save list"
page "/leads?per=250&min=0" "per page"
page "/leads" 'placeholder="auto (50)"'
page "/leads?m%5Bfire%5D=all" 'placeholder="auto (0)"'

# "Skip trace all matching" estimate (dry run, no credits) answers with JSON
TOKEN=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/leads" | csrf)
EST=$(curl -sS -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "dry=1" --data-urlencode "query=all%5B%5D=blight&min=0" "$BASE/trace.json")
if grep -q '"remaining"' <<<"$EST" && grep -q '"credits_left"' <<<"$EST"; then echo "ok   trace-all estimate: $EST"; else echo "FAIL trace-all estimate: $EST"; fails=$((fails+1)); fi

# bulk status on all matching leads (select-all scope)
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data-urlencode "_csrf=$TOKEN" --data-urlencode "scope=all" --data-urlencode "query=all[]=fire&view=all&status=any" \
  --data-urlencode "bulk_status=contacted" --data-urlencode "back=/leads?view=all&status=contacted&min=0" "$BASE/leads/status"
page "/leads?view=all&status=contacted&min=0" "lead(s) set to Contacted"

# save a list from the Leads page, then it appears on /lists and exports
TOKEN=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/leads" | csrf)
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data-urlencode "_csrf=$TOKEN" --data-urlencode "name=CI absentee blight" \
  --data-urlencode "all[]=absentee" --data-urlencode "all[]=blight" --data-urlencode "min=0" "$BASE/lists/save"
page /lists "CI absentee blight"
LID=$(curl -sS -b "$JAR" "$BASE/lists" | grep -o 'list=[0-9]*">Open' | tail -1 | grep -o '[0-9]*')
curl -sS -b "$JAR" -o "$JAR.csv" "$BASE/export.csv?all%5B%5D=absentee&min=0&list=$LID"; HDR=$(head -1 "$JAR.csv")
if grep -q 'motivators' <<<"$HDR"; then echo "ok   list export"; else echo "FAIL list export: $HDR"; fails=$((fails+1)); fi

# add a note through the form and see it on the timeline
TOKEN=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/lead?id=$PID" | csrf)
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data-urlencode "_csrf=$TOKEN" --data-urlencode "id=$PID" \
  --data-urlencode "status=offer" --data-urlencode "note=Offered 35k via HTTP test" "$BASE/lead/update"
page "/lead?id=$PID" "Offered 35k via HTTP test"

# SMS export = campaign: old link redirects, new-campaign page, create (follow-up), campaign page and CSV
LOC=$(curl -sS -b "$JAR" -o /dev/null -w '%{redirect_url}' "$BASE/export-sms.csv?view=all&status=any&min=0")
if [[ "$LOC" == */campaigns/new\?view=all* ]]; then echo "ok   export-sms.csv redirects to a new campaign"; else echo "FAIL export-sms.csv redirect: $LOC"; fails=$((fails+1)); fi
page "/leads" "Add selected to campaign"
page "/campaigns/new?view=all&status=any&min=0" "Create campaign &amp; download CSV"
page /campaigns "Skip trace runs"
page "/leads?traced=ready&min=0" "Traced, not texted yet"
page "/leads" "Hide leads already in a campaign"
page "/leads?status=any&texted=never" "Not in a campaign yet"
CID=$(cat storage/cache/smoke_campaign.txt 2>/dev/null || echo 1)
page "/campaign?id=$CID" "Download CSV"
curl -sS -b "$JAR" -o "$JAR.csv" "$BASE/campaign.csv?id=$CID"; HDR=$(head -1 "$JAR.csv")
if [[ "$HDR" == first_name,last_name,phone,address,* ]] && [ "$(wc -l < "$JAR.csv")" -ge 2 ]; then echo "ok   campaign.csv header and rows"; else echo "FAIL campaign.csv: $HDR"; fails=$((fails+1)); fi
TOKEN=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/campaigns/new?view=all&status=any&min=0" | csrf)
LOC=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{redirect_url}' --data-urlencode "_csrf=$TOKEN" --data-urlencode "view=all" --data-urlencode "status=any" \
  --data-urlencode "min=0" --data-urlencode "name=CI follow-up" --data-urlencode "include_texted=1" "$BASE/campaigns/create")
if [[ "$LOC" == */campaign\?id=*download=1 ]]; then echo "ok   POST /campaigns/create"; else echo "FAIL POST /campaigns/create: $LOC"; fails=$((fails+1)); fi
page /campaigns "CI follow-up"
page "/campaign?id=$CID" "Follow-up SMS"
# draft campaigns: Add to campaign (picker, then a new draft), draft page, trace estimate, lists button
page /lists "Add to campaign"
TOKEN=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/lists" | csrf)
PICK=$(curl -sS -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "scope=all" --data-urlencode "query=view=all&status=any&min=0&q=TEST T-" "$BASE/campaigns/add")
if grep -q 'New campaign' <<<"$PICK" && ! grep -q 'Fatal error\|Warning:' <<<"$PICK"; then echo "ok   POST /campaigns/add picker"; else echo "FAIL /campaigns/add picker: $(grep -m2 -i 'error\|warning' <<<"$PICK")"; fails=$((fails+1)); fi
LOC=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{redirect_url}' --data-urlencode "_csrf=$TOKEN" --data-urlencode "scope=all" --data-urlencode "query=view=all&status=any&min=0&q=TEST T-" \
  --data-urlencode "campaign=new" --data-urlencode "name=CI draft" "$BASE/campaigns/add")
DID=${LOC##*id=}
if [[ "$LOC" == */campaign\?id=* ]]; then echo "ok   POST /campaigns/add → draft $DID"; else echo "FAIL POST /campaigns/add: $LOC"; fails=$((fails+1)); fi
page "/campaign?id=$DID" "Export SMS CSV"
page /campaigns "CI draft"
EST=$(curl -sS -b "$JAR" -c "$JAR" --data-urlencode "_csrf=$TOKEN" --data-urlencode "id=$DID" --data-urlencode "dry=1" "$BASE/campaign/trace.json")
if grep -q '"remaining"' <<<"$EST"; then echo "ok   POST /campaign/trace.json (estimate): $EST"; else echo "FAIL /campaign/trace.json: $EST"; fails=$((fails+1)); fi
RU=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$TOKEN" --data-urlencode "id=$DID" "$BASE/campaign/remove-untextable")
if [[ "$RU" == 302*"/campaign?id=$DID" ]]; then echo "ok   POST /campaign/remove-untextable"; else echo "FAIL /campaign/remove-untextable: $RU"; fails=$((fails+1)); fi
page "/podio/new?phone=3135550001&reply=Well%20it%27s%2070%2C000" "70,000"
page "/podio/new?phone=3135550001&address=618%20Gladstone" "Create in Podio"
page "/podio/new" "it needs the seller"
page "/podio/check" "Not connected"
page "/lead?id=$PID" "Exclusive to"

# workspace switcher: Kortwin (TX) has its own lists, picker and suggestions; switching back restores Home Detroit
page / "Kortwin Properties (TX)"
WS=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$TOKEN" --data-urlencode "ws=2" --data-urlencode "back=/lists" "$BASE/workspace")
if [[ "$WS" == 302*"/lists" ]]; then echo "ok   POST /workspace (Kortwin)"; else echo "FAIL /workspace: $WS"; fails=$((fails+1)); fi
page /lists "Tax lawsuit filed, individuals"
page /leads "Tax judgment (sale coming)"
page "/leads?county=TARRANT&min=0" "Tarrant"
page / "Tarrant tax roll loaded"
page / "Dallas tax roll loaded"
page "/leads?county=DALLAS&min=0" "Leads"
# per-workspace environment: Kortwin has no texting yet, so no Home Detroit auto switch or SMS page
page / "Texting not set up"
page /sms "has no texting in Leads yet"
page / "Texas county tax offices"
AU=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' --data-urlencode "_csrf=$TOKEN" --data-urlencode "do=play" --data-urlencode "back=/" "$BASE/sms/auto")
if [ "$AU" = 302 ]; then echo "ok   POST /sms/auto refused for Kortwin"; else echo "FAIL /sms/auto Kortwin: $AU"; fails=$((fails+1)); fi
page /campaigns "Campaigns"
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data-urlencode "_csrf=$TOKEN" --data-urlencode "ws=1" --data-urlencode "back=/" "$BASE/workspace"
page /lists "Tired landlords"

# export includes the new columns
curl -sS -b "$JAR" -o "$JAR.csv" "$BASE/export.csv?view=delivered&status=any"; HDR=$(head -1 "$JAR.csv")
if grep -q 'status,exclusive_client,delivered_at,delivery_channel' <<<"$HDR"; then echo "ok   export.csv columns"; else echo "FAIL export.csv header: $HDR"; fails=$((fails+1)); fi

# SMS page, a thread, and the Telnyx webhook (unsigned: stored and acknowledged, not applied)
page /sms "Conversations"
page /leads "● Auto"
page "/sms?f=all" "Save SMS settings"
page "/sms/thread?phone=3135550001" "Conversation"
HOOK=$(curl -sS -w ' %{http_code}' -H 'Content-Type: application/json' --data '{"data":{"event_type":"message.received","id":"ci-1","payload":{"text":"hi","from":{"phone_number":"+13135550001"}}}}' "$BASE/telnyx/webhook")
if [ "$HOOK" = '{"ok":true} 200' ]; then echo "ok   POST /telnyx/webhook"; else echo "FAIL /telnyx/webhook: $HOOK"; fails=$((fails+1)); fi
page /sms "bad signature"
WK=$(curl -sS -o /dev/null -w '%{http_code}' -X POST -H 'X-Leads-Worker: wrong' "$BASE/sms/worker")
if [ "$WK" = '403' ]; then echo "ok   POST /sms/worker without the token: 403"; else echo "FAIL /sms/worker: $WK"; fails=$((fails+1)); fi

CT=$(curl -sS -o /dev/null -w '%{http_code}' "$BASE/cron/tick")
if [ "$CT" = '405' ]; then echo "ok   GET /cron/tick: 405 (POST only)"; else echo "FAIL /cron/tick: $CT"; fails=$((fails+1)); fi
CS=$(curl -sS "$BASE/cron/status")
if echo "$CS" | grep -q '"tick_age_s"'; then echo "ok   /cron/status: $CS"; else echo "FAIL /cron/status: $CS"; fails=$((fails+1)); fi

# Reports tab: costs and the weekly lead report (no Podio in CI: the page says so instead of failing)
page /reports "Costs and profit"
page "/reports?period=last_month" "Weekly lead reports"
page /reports "Save invoice details"
page "/reports/leads?week=2026-12-07" "Seller Leads Detail"
page /tracerfy "Skiptrace"

# Claude access: no key = 401; a key made on /admin works for the JSON API and the MCP endpoint
NK=$(curl -sS -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' --data '{}' "$BASE/mcp")
if [ "$NK" = '401' ]; then echo "ok   POST /mcp without a key: 401"; else echo "FAIL /mcp without a key: $NK"; fails=$((fails+1)); fi
TOKEN=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/admin" | csrf)
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data-urlencode "_csrf=$TOKEN" --data-urlencode "name=CI http" "$BASE/admin/api-key"
KEY=$(curl -sS -b "$JAR" -c "$JAR" "$BASE/admin" | grep -o 'lk_[0-9a-f]\{48\}' | head -1)
page /admin "Claude access"
API=$(curl -sS -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' --data '{"min_score":0,"limit":2,"view":"all","status":"any"}' "$BASE/api/v1/search_leads")
if grep -q '"ok":true' <<<"$API" && grep -q '"parcel_id"' <<<"$API"; then echo "ok   POST /api/v1/search_leads"; else echo "FAIL /api/v1/search_leads: $(cut -c1-300 <<<"$API")"; fails=$((fails+1)); fi
MCP=$(curl -sS -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"dashboard","arguments":{}}}' "$BASE/mcp")
if grep -q '"isError":false' <<<"$MCP" && grep -q '"top_leads"' <<<"$MCP"; then echo "ok   POST /mcp tools/call dashboard"; else echo "FAIL /mcp tools/call: $(cut -c1-300 <<<"$MCP")"; fails=$((fails+1)); fi
NT=$(curl -sS -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $KEY" -H 'Content-Type: application/json' --data '{"jsonrpc":"2.0","method":"notifications/initialized"}' "$BASE/mcp")
if [ "$NT" = '202' ]; then echo "ok   MCP notification: 202"; else echo "FAIL MCP notification: $NT"; fails=$((fails+1)); fi

rm -f "$JAR" "$JAR.csv"
[ $fails -eq 0 ] && echo "All HTTP checks passed" || { echo "$fails HTTP check(s) FAILED"; exit 1; }
