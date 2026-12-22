#!/bin/bash
# End-to-end test for df-semantic against a running DreamFactory (docker compose stack).
# Uses the demo SQLite service `db` (customers, orders, ...). Creates and removes its own
# entries, temporary roles/apps/services, and a throwaway sysadmin; never touches other data.
#   bash semantic-itest.sh            (run on the docker host)
#
# Environment (defaults are the dfdev layout):
#   DF_COMPOSE      docker-compose.yml of the stack      (/root/df-bug-squasher/dreamfactory/docker-compose.yml)
#   DF_WEB          compose service running DreamFactory (web)
#   DF_APP_DIR      app root inside that container       (/opt/dreamfactory)
#   DF_BASE         DreamFactory URL inside the container (http://localhost)
#   ADMIN_SETUP     tinker script printing EMAIL=/PASS= of a throwaway sysadmin
#                   (/root/df-bug-squasher/test-scripts/system-mcp/admin_setup.php)
#   ADMIN_TEARDOWN  tinker script removing it, printing a TEARDOWN line
#                   (/root/df-bug-squasher/test-scripts/system-mcp/admin_teardown.php)
#                   The default pair is shared with df-mcp-server's system-mcp-itest.sh and uses one
#                   fixed email: running both suites at once logs one of them out. Point these at a
#                   copy with another email to run them side by side.
#   SYSDB_QUERY     php script run as `php script "SQL"` that prints rows of the system DB, tab-separated
#                   (/root/df-bug-squasher/test-scripts/system-mcp/mysqlq.php)
# The container needs curl and python3 (the AI drafting fixture listens on 127.0.0.1:8098 inside it).
set -uo pipefail
COMPOSE="docker compose -f ${DF_COMPOSE:-/root/df-bug-squasher/dreamfactory/docker-compose.yml}"
WEB=${DF_WEB:-web}
APP_DIR=${DF_APP_DIR:-/opt/dreamfactory}
DF_BASE=${DF_BASE:-http://localhost}
ADMIN_SETUP=${ADMIN_SETUP:-/root/df-bug-squasher/test-scripts/system-mcp/admin_setup.php}
ADMIN_TEARDOWN=${ADMIN_TEARDOWN:-/root/df-bug-squasher/test-scripts/system-mcp/admin_teardown.php}
SYSDB_QUERY=${SYSDB_QUERY:-/root/df-bug-squasher/test-scripts/system-mcp/mysqlq.php}
for f in "$ADMIN_SETUP" "$ADMIN_TEARDOWN" "$SYSDB_QUERY"; do [ -f "$f" ] || { echo "missing $f (see the header for the env vars)"; exit 1; }; done
$COMPOSE cp "$ADMIN_SETUP" $WEB:/tmp/semantic_itest_admin_setup.php >/dev/null 2>&1
$COMPOSE cp "$ADMIN_TEARDOWN" $WEB:/tmp/semantic_itest_admin_teardown.php >/dev/null 2>&1
eval "$($COMPOSE exec -T $WEB sh -c "cd $APP_DIR && php artisan tinker /tmp/semantic_itest_admin_setup.php 2>/dev/null" </dev/null | grep -E '^(EMAIL|PASS)=')"
[ -n "${PASS:-}" ] || { echo "admin setup failed"; exit 1; }
cat > /tmp/semantic-itest-inner.sh <<'INNER'
B=${DF_BASE:-http://localhost}
PASSN=0; FAILN=0
ok(){ echo "  PASS  $1"; PASSN=$((PASSN+1)); }
bad(){ echo "  FAIL  $1"; [ -n "${2:-}" ] && echo "        ${2:0:400}"; FAILN=$((FAILN+1)); }
chk(){ if python3 -c "import json,sys; J=json.loads(sys.argv[2]); sys.exit(0 if ($1) else 1)" "$1" "$3" 2>/dev/null; then ok "$2"; else bad "$2" "$3"; fi; }
T=$(curl -s -X POST $B/api/v2/system/admin/session --data-urlencode email=$EMAIL --data-urlencode password=$PASS | python3 -c 'import sys,json;print(json.load(sys.stdin)["session_token"])')
A=(-H "X-DreamFactory-Session-Token: $T" -H "Content-Type: application/json")
api(){ curl -s "${A[@]}" "$@"; }
code(){ curl -s -o /tmp/si_body -w '%{http_code}' "${A[@]}" "$@"; }
# The enriched model (what get_data_model asks for when the semantic catalog is on).
model(){ curl -s "$@" "$B/api/v2/db/_spec?model=true&enrich=true"; }
sem(){ curl -s "$@" "$B/api/v2/db/_spec?model=semantics"; }
same(){ python3 -c "import json,sys; a=json.loads(sys.argv[1]); b=json.loads(sys.argv[2]); sys.exit(0 if a.get('semantics')==b.get('semantics') else 1)" "$1" "$2" && ok "$3" || bad "$3" "$1 VS $2"; }
role(){ api -X POST "$B/api/v2/system/role?fields=id" -d "{\"resource\":[{\"name\":\"$1\",\"is_active\":true,\"role_service_access_by_role_id\":$2}]}" | python3 -c 'import sys,json;print(json.load(sys.stdin)["resource"][0]["id"])'; }
appkey(){ api -X POST "$B/api/v2/system/app?fields=id,api_key" -d "{\"resource\":[{\"name\":\"$1\",\"is_active\":true,\"type\":0,\"role_id\":$2}]}" | python3 -c 'import sys,json;r=json.load(sys.stdin)["resource"][0];print(r["id"], r["api_key"])'; }

echo "== clean slate"
for id in $(api "$B/api/v2/system/semantic/db" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin).get("resource",[]) if e["name"].startswith("itest ")))'); do api -X DELETE "$B/api/v2/system/semantic/db/$id" >/dev/null; done

echo "== create (draft)"
R=$(api -X POST "$B/api/v2/system/semantic/db" -d '{"resource":[
 {"kind":"term","name":"itest shipped order","definition":{"meaning":"An order that has left the warehouse","synonyms":["dispatched"],"maps_to":{"table":"orders","field":"status","value":"shipped"}}},
 {"kind":"metric","name":"itest revenue","description":"Total of order amounts","definition":{"table":"orders","aggregates":[{"function":"SUM","field":"total_amount","alias":"revenue"}],"filter":"status != {excluded}","params":[{"name":"excluded","type":"string","description":"status to leave out"}],"unit":"USD"}},
 {"kind":"query","name":"itest customer by email","definition":{"question":"Find a customer by email","table":"customers","fields":["id","first_name","last_name","email"],"filter":"email = {email}","params":[{"name":"email","type":"string"}]}}]}')
chk 'len(J["resource"])==3 and all(e["status"]=="draft" for e in J["resource"])' "3 entries created as draft" "$R"
IDS=$(echo "$R" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin)["resource"]))')
set -- $IDS; TERM_ID=$1; METRIC_ID=$2; QUERY_ID=$3

echo "== validation"
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"metric","name":"itest bad","definition":{"table":"orders","aggregates":[{"function":"SUM","field":"amount"}]}}')
[ "$c" = 400 ] && grep -q "orders.amount does not exist" /tmp/si_body && ok "unknown column rejected (400)" || bad "unknown column rejected" "$c $(cat /tmp/si_body)"
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"query","name":"itest bad2","definition":{"question":"q","table":"orders","filter":"id = {x}"}}')
[ "$c" = 400 ] && grep -q "no param declares it" /tmp/si_body && ok "undeclared placeholder rejected (400)" || bad "undeclared placeholder rejected" "$c $(cat /tmp/si_body)"
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"term","name":"itest shipped order","definition":{"meaning":"dup"}}')
[ "$c" = 400 ] && ok "duplicate name rejected (400)" || bad "duplicate name rejected" "$c"

echo "== drafts stay out of the model"
M=$(model "${A[@]}")
chk '"semantics" not in J or not any(x.get("name","").startswith("itest") or x.get("term","").startswith("itest") for k in ("glossary","metrics","verified_queries") for x in J["semantics"].get(k,[]))' "no draft entries in the data model" "$M"

echo "== approve"
for id in $IDS; do api -X POST "$B/api/v2/system/semantic/db/$id/approve" >/dev/null; done
L=$(api "$B/api/v2/system/semantic/db?status=approved")
chk 'sum(1 for e in J["resource"] if e["name"].startswith("itest"))==3' "all three approved" "$L"

echo "== model as admin"
M=$(model "${A[@]}")
chk 'any(g["term"]=="itest shipped order" for g in J["semantics"]["glossary"])' "glossary term in model" "$M"
chk '[c for c in J["tables"]["orders"]["columns"] if c["name"]=="status"][0]["value_meanings"]["shipped"]=="itest shipped order"' "orders.status value 'shipped' annotated" "$M"
chk '[m for m in J["semantics"]["metrics"] if m["name"]=="itest revenue"][0]["run_with"]["arguments"]["aggregates"][0]["field"]=="total_amount"' "metric carries aggregate_data arguments" "$M"
chk '[q for q in J["semantics"]["verified_queries"] if q["name"]=="itest customer by email"][0]["run_with"]["tool"]=="get_table_data"' "verified query carries get_table_data" "$M"
chk '"orders" not in J["semantics"]["other_tables"] and "customers" not in J["semantics"]["other_tables"] and any(t not in ("orders","customers") for t in J["semantics"]["other_tables"])' "tables without definitions are listed under other_tables" "$M"

echo "== opt-in: plain ?model=true is the stock model"
M=$(curl -s "${A[@]}" "$B/api/v2/db/_spec?model=true")
chk '"semantics" not in J and not J["description"].endswith("recorded for a table or column.")' "no semantics block or new description without enrich=true" "$M"

echo "== preview endpoint matches"
P=$(api "$B/api/v2/system/semantic/db/_preview")
chk 'any(m["name"]=="itest revenue" for m in J["semantics"]["metrics"])' "_preview shows approved metric" "$P"
same "$P" "$(sem "${A[@]}")" "_preview is exactly ?model=semantics (admin)"

echo "== overview"
# One database without entries and one that is switched off; neither is ever connected to.
for n in empty off; do api -X DELETE "$B/api/v2/system/service?filter=name%3Dsemantic_itest_$n" >/dev/null 2>&1; done
DBS=$(api -X POST "$B/api/v2/system/service?fields=id" -d '{"resource":[{"name":"semantic_itest_empty","label":"itest empty","type":"mysql","is_active":true,"config":{"host":"127.0.0.1","port":1,"database":"x","username":"x","password":"x"}},{"name":"semantic_itest_off","label":"itest off","type":"mysql","is_active":false,"config":{"host":"127.0.0.1","port":1,"database":"x","username":"x","password":"x"}}]}' | python3 -c 'import sys,json;print(" ".join(str(r["id"]) for r in json.load(sys.stdin)["resource"]))')
O=$(api "$B/api/v2/system/semantic")
chk '[r for r in J["resource"] if r["service"]=="db"][0]["counts"]["metric"]["approved"]>=1 and [r for r in J["resource"] if r["service"]=="db"][0]["type"] and "semantic_itest_empty" not in [r["service"] for r in J["resource"]]' "lists the services that have entries" "$O"
O=$(api "$B/api/v2/system/semantic?all=true")
chk '[r for r in J["resource"] if r["service"]=="semantic_itest_empty"]==[{"service":"semantic_itest_empty","label":"itest empty","type":"mysql","counts":{}}] and all(isinstance(r["counts"],dict) for r in J["resource"])' "all=true adds a database without entries, counts {}" "$O"
chk 'not {"semantic_itest_off","system","files","user"} & {r["service"] for r in J["resource"]} and [r for r in J["resource"] if r["service"]=="db"][0]["counts"]["metric"]["approved"]>=1' "all=true leaves out inactive databases and other services" "$O"
for id in $DBS; do api -X DELETE "$B/api/v2/system/service/$id" >/dev/null; done

echo "== _request builds what an entry runs"
req(){ code -X POST "$B/api/v2/system/semantic/db/_request" -d "$1"; }
# Send a built request as the caller (default: the admin session).
send(){ local u; u=$(python3 -c 'import json,sys,urllib.parse as p; r=json.loads(sys.argv[1]); print(r["path"]+"?"+p.urlencode({k:str(v).lower() if isinstance(v,bool) else v for k,v in r["query"].items()}))' "$1"); shift; if [ $# -eq 0 ]; then api "$B/api/v2/$u"; else curl -s "$@" "$B/api/v2/$u"; fi; }
refused(){ c=$(req "$1"); [ "$c" = 400 ] && grep -qF "$2" /tmp/si_body && ok "$3 (400)" || bad "$3" "$c $(head -c 300 /tmp/si_body)"; }
req "{\"id\":$METRIC_ID,\"params\":{\"excluded\":\"cancelled\"}}" >/dev/null; R=$(cat /tmp/si_body)
chk 'J["method"]=="GET" and J["path"]=="db/_table/orders" and J["query"]["fields"]=="SUM(total_amount)" and J["query"]["filter"]=="status != \u0027cancelled\u0027" and J["query"]["limit"]==10 and [{**c,"key":c["key"].lower()} for c in J["columns"]]==[{"key":"sum_total_amount","label":"revenue","aggregate":True}]' "metric: aggregates, filled filter, named columns" "$R"
chk 'len(J["resource"])==1 and float(list(J["resource"][0].values())[0])>0' "the metric's request runs" "$(send "$R")"
KEY1=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["columns"][0]["key"])')
chk 'list(J["resource"][0])==["'"$KEY1"'"]' "the result column has the announced key ($KEY1)" "$(send "$R")"
req '{"kind":"metric","definition":{"table":"orders","aggregates":[{"function":"COUNT","field":"*"}],"group_by":["status"]}}' >/dev/null; R=$(cat /tmp/si_body)
chk 'J["query"]["order"]=="status"' "a grouped metric is ordered by its groups" "$R"
chk 'len(J["resource"])>1 and [r["status"] for r in J["resource"]]==sorted(r["status"] for r in J["resource"])' "and its rows come in that order" "$(send "$R")"
req "{\"id\":$TERM_ID,\"limit\":3}" >/dev/null; R=$(cat /tmp/si_body)
chk 'J["query"]=={"filter":"status = \u0027shipped\u0027","limit":3,"include_count":True} and "columns" not in J' "term: its value as a filter" "$R"
chk '0<len(J["resource"])<=3 and J["meta"]["count"]>=1 and all(r["status"]=="shipped" for r in J["resource"])' "the term's request runs and counts" "$(send "$R")"
req '{"kind":"query","definition":{"question":"q","table":"orders","fields":["id","status"],"order":"id desc","limit":2},"limit":50}' >/dev/null; R=$(cat /tmp/si_body)
chk 'J["query"]=={"fields":"id,status","order":"id desc","limit":2,"include_count":True}' "unsaved query: built, the lower limit wins" "$R"
chk 'len(J["resource"])==2 and set(J["resource"][0])=={"id","status"}' "the query's request runs" "$(send "$R")"
refused "{\"id\":$METRIC_ID}" "param excluded needs a value" "missing param named"
refused "{\"id\":$METRIC_ID,\"params\":{\"excluded\":\"x') or (1=1\"}}" "param excluded must not contain" "a value that breaks out of its quotes refused"
refused '{"kind":"query","definition":{"question":"q","table":"orders","filter":"id > {d}","params":[{"name":"d","type":"date"}]},"params":{"d":"2025-13-45"}}' "param d must be a date" "a date that does not exist refused"
refused '{"kind":"metric","definition":{"table":"orders","aggregates":[{"function":"SUM","field":"amount"}]}}' "column orders.amount does not exist" "unknown column refused"
refused '{"kind":"metric","definition":{"table":"orders"}}' "aggregates needs at least one" "bad definition refused"
refused '{"kind":"note","definition":{"text":"x"}}' "A note has nothing to run" "note refused"
refused '{"kind":"term","definition":{"meaning":"m","maps_to":{"table":"orders","field":"status"}}}' "mapped to a value or a filter" "term without a value or filter refused"
refused "{\"id\":$TERM_ID,\"limit\":101}" "limit must be 1..100" "limit over 100 refused"
refused '{}' "Send the id of an entry" "empty body refused"

echo "== role scoping: a key that can read only customers"
DBID=$(php /tmp/mq.php "SELECT id FROM service WHERE name='db'")
ROLE=$(api -X POST "$B/api/v2/system/role?fields=id" -d "{\"resource\":[{\"name\":\"semantic_itest_role\",\"is_active\":true,\"role_service_access_by_role_id\":[{\"service_id\":$DBID,\"component\":\"_spec\",\"verb_mask\":1,\"requestor_mask\":1},{\"service_id\":$DBID,\"component\":\"_table/customers\",\"verb_mask\":1,\"requestor_mask\":1}]}]}" | python3 -c 'import sys,json;print(json.load(sys.stdin)["resource"][0]["id"])')
APP=$(api -X POST "$B/api/v2/system/app?fields=id,api_key" -d "{\"resource\":[{\"name\":\"semantic_itest_app\",\"is_active\":true,\"type\":0,\"role_id\":$ROLE}]}")
KEY=$(echo "$APP" | python3 -c 'import sys,json;print(json.load(sys.stdin)["resource"][0]["api_key"])'); APPID=$(echo "$APP" | python3 -c 'import sys,json;print(json.load(sys.stdin)["resource"][0]["id"])')
M=$(model -H "X-DreamFactory-API-Key: $KEY")
chk 'list(J["tables"])==["customers"]' "role sees only customers" "$M"
chk '[q["name"] for q in J["semantics"].get("verified_queries",[]) if q["name"].startswith("itest")]==["itest customer by email"] and not any(m["name"].startswith("itest") for m in J["semantics"].get("metrics",[])) and "glossary" not in J["semantics"]' "only the customers entry reaches that role" "$M"
chk 'J["semantics"]["omitted"]>=2 and "revenue" not in json.dumps(J["semantics"])' "out-of-scope entries counted, not named" "$M"

echo "== table-less entries and related tables are scoped"
REL=$(api "$B/api/v2/db/_schema/customers" | python3 -c 'import sys,json;print(next((r["name"] for r in json.load(sys.stdin).get("related",[]) if r.get("ref_table")=="orders"), ""))')
R=$(api -X POST "$B/api/v2/system/semantic/db" -d "{\"resource\":[
 {\"kind\":\"note\",\"name\":\"itest global note\",\"definition\":{\"text\":\"itest-global-secret\",\"severity\":\"info\"}},
 {\"kind\":\"note\",\"name\":\"itest wide note\",\"definition\":{\"text\":\"itest-wide-text\",\"severity\":\"info\",\"service_wide\":true}},
 {\"kind\":\"query\",\"name\":\"itest customers with orders\",\"definition\":{\"question\":\"Customers and their orders\",\"table\":\"customers\",\"fields\":[\"id\"],\"related\":\"$REL\"}}]}")
SCOPED=$(echo "$R" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin)["resource"]))')
for id in $SCOPED; do api -X POST "$B/api/v2/system/semantic/db/$id/approve" >/dev/null; done
[ -n "$REL" ] && [ $(echo $SCOPED | wc -w) = 3 ] && ok "table-less notes and a related query created ($REL)" || bad "scoping entries created" "$REL $R"
M=$(model -H "X-DreamFactory-API-Key: $KEY")
chk '"itest-wide-text" in json.dumps(J["semantics"]) and "itest-global-secret" not in json.dumps(J["semantics"])' "role reading one table sees the service_wide note, not the unscoped one" "$M"
chk 'not any(q["name"]=="itest customers with orders" for q in J["semantics"].get("verified_queries",[]))' "query reaching orders through related is hidden from that role" "$M"
M=$(model "${A[@]}")
chk '"itest-wide-text" in json.dumps(J["semantics"]) and "itest-global-secret" in json.dumps(J["semantics"]) and any(q["name"]=="itest customers with orders" for q in J["semantics"]["verified_queries"])' "admin (reads every table) sees all three" "$M"
api -X DELETE "$B/api/v2/system/app/$APPID" >/dev/null; api -X DELETE "$B/api/v2/system/role/$ROLE" >/dev/null

echo "== per-service access to the catalog"
SEMALL='{"service_id":'$(php /tmp/mq.php "SELECT id FROM service WHERE name='system'")',"component":"semantic/*","verb_mask":31,"requestor_mask":1}'
BASE='{"service_id":'$DBID',"component":"_spec","verb_mask":1,"requestor_mask":1},{"service_id":'$DBID',"component":"_table/customers","verb_mask":1,"requestor_mask":1}'
RA=$(role semantic_itest_ra "[$SEMALL,$BASE]"); read AA KA <<<"$(appkey semantic_itest_aa $RA)"
RB=$(role semantic_itest_rb "[$SEMALL,$BASE,{\"service_id\":$DBID,\"component\":\"_schema\",\"verb_mask\":1,\"requestor_mask\":1}]"); read AB KB <<<"$(appkey semantic_itest_ab $RB)"
RC=$(role semantic_itest_rc "[$SEMALL,$BASE,{\"service_id\":$DBID,\"component\":\"_schema\",\"verb_mask\":9,\"requestor_mask\":1}]"); read AC KC <<<"$(appkey semantic_itest_ac $RC)"
RD=$(role semantic_itest_rd "[${SEMALL/mask\":31/mask\":1},$BASE,{\"service_id\":$DBID,\"component\":\"_schema\",\"verb_mask\":1,\"requestor_mask\":1}]"); read AD KD <<<"$(appkey semantic_itest_ad $RD)"
kc(){ local k=$1; shift; curl -s -o /tmp/si_body -w '%{http_code}' -H "X-DreamFactory-API-Key: $k" -H "Content-Type: application/json" "$@"; }
c=$(kc $KA "$B/api/v2/system/semantic/db"); [ "$c" = 403 ] && ok "system/semantic alone does not open db's catalog (403)" || bad "catalog read needs db access" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KA "$B/api/v2/system/semantic"); [ "$c" = 200 ] && ! grep -q '"service":"db"' /tmp/si_body && ok "overview leaves out services the role cannot read" || bad "overview filtered" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KB "$B/api/v2/system/semantic/db"); [ "$c" = 200 ] && ok "GET on db _schema opens the catalog for reading" || bad "catalog read with _schema GET" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KA -X POST "$B/api/v2/system/semantic/db/_request" -d "{\"id\":$QUERY_ID}"); [ "$c" = 403 ] && ok "_request needs read access to db (403)" || bad "_request needs read access" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KB -X POST "$B/api/v2/system/semantic/db/_request" -d "{\"id\":$QUERY_ID,\"params\":{\"email\":\"a@b.c\"}}"); [ "$c" = 200 ] && ok "_request needs no more than read access" || bad "_request with _schema GET" "$c $(head -c 300 /tmp/si_body)"
echo "== entries on tables the role cannot read (it reads customers, not orders)"
QC=$(echo $SCOPED | cut -d' ' -f3)
asb(){ kc $KB "$@" >/dev/null; cat /tmp/si_body; }
L=$(asb "$B/api/v2/system/semantic/db"); echo "$L" > /tmp/si_list
chk '{e["name"] for e in J["resource"] if e["name"].startswith("itest ")}=={"itest customer by email","itest global note","itest wide note"}' "the list has only entries on readable tables, or on none" "$L"
X=$(asb "$B/api/v2/system/semantic/db/_export")
chk '{e["name"] for e in J["entries"] if e["name"].startswith("itest ")}=={"itest customer by email","itest global note","itest wide note"}' "so does the export" "$X"
O=$(asb "$B/api/v2/system/semantic")
chk '{k:sum(v.values()) for k,v in [r for r in J["resource"] if r["service"]=="db"][0]["counts"].items()}=={k:sum(1 for e in json.loads(open("/tmp/si_list").read())["resource"] if e["kind"]==k) for k in {e["kind"] for e in json.loads(open("/tmp/si_list").read())["resource"]}}' "and the counts match the list" "$O"
for p in "GET $METRIC_ID" "GET $QC" "PATCH $METRIC_ID" "DELETE $METRIC_ID" "POST $METRIC_ID/approve"; do
  c=$(kc $KC -X ${p%% *} "$B/api/v2/system/semantic/db/${p#* }" -d '{"description":"by role"}'); [ "$c" = 404 ] && ok "${p%% *} on a hidden entry: not found" || bad "${p%% *} on a hidden entry" "$c $(head -c 300 /tmp/si_body)"
done
c=$(kc $KB -X POST "$B/api/v2/system/semantic/db/_request" -d "{\"id\":$METRIC_ID}"); [ "$c" = 404 ] && ok "_request by id of a hidden entry: not found" || bad "_request by id of a hidden entry" "$c $(head -c 300 /tmp/si_body)"
for t in orders nosuch; do
  c=$(kc $KB -X POST "$B/api/v2/system/semantic/db/_request" -d "{\"kind\":\"query\",\"definition\":{\"question\":\"q\",\"table\":\"$t\",\"fields\":[\"nope\"],\"related\":\"nope\"}}")
  chk 'J["error"]["message"]=="table '$t' does not exist"' "_request on table $t: does not exist, and no more" "$(cat /tmp/si_body)"
done
c=$(kc $KB -X POST "$B/api/v2/system/semantic/db/_request" -d "{\"kind\":\"query\",\"definition\":{\"question\":\"q\",\"table\":\"customers\",\"related\":\"$REL\"}}")
[ "$c" = 400 ] && grep -q "related $REL is not a relationship of customers" /tmp/si_body && ! grep -q "known:.*$REL" /tmp/si_body && ok "nor does _request know a relationship to a hidden table" || bad "relationship to a hidden table" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KC -X POST "$B/api/v2/system/semantic/db/_import" -d '{"entries":[{"kind":"metric","name":"itest revenue","definition":{"table":"customers","aggregates":[{"function":"COUNT","field":"*"}]}},{"kind":"term","name":"itest role import","definition":{"meaning":"m","maps_to":{"table":"customers"}}}]}')
chk 'J["created"]==1 and J["updated"]==0 and [f["name"] for f in J["failed"]]==["itest revenue"]' "_import leaves a hidden entry alone and stores the others" "$(cat /tmp/si_body)"
c=$(kc $KC -X POST "$B/api/v2/system/semantic/db/_validate"); [ "$c" = 200 ] && ! grep -q "itest revenue" /tmp/si_body && ok "_validate works for the role and names no hidden entry" || bad "_validate by role" "$c $(head -c 300 /tmp/si_body)"
RF=$(role semantic_itest_rf "[$SEMALL,{\"service_id\":$DBID,\"component\":\"_table/*\",\"verb_mask\":1,\"requestor_mask\":1}]"); read AF KF <<<"$(appkey semantic_itest_af $RF)"
c=$(kc $KF "$B/api/v2/system/semantic/db"); L=$(cat /tmp/si_body); D=$(api "$B/api/v2/system/semantic/db")
python3 -c 'import json,sys; a,b=[[e["id"] for e in json.loads(x)["resource"]] for x in sys.argv[1:]]; sys.exit(0 if a and a==b else 1)' "$L" "$D" && ok "_table/* sees every entry, as an administrator does" || bad "_table/* sees every entry" "$c ${L:0:200}"
api -X DELETE "$B/api/v2/system/app/$AF" >/dev/null; api -X DELETE "$B/api/v2/system/role/$RF" >/dev/null
c=$(kc $KD -X POST "$B/api/v2/system/semantic/db/_request" -H 'X-HTTP-Method: GET' -d '{"kind":"query","definition":{"question":"q","table":"customers"}}'); [ "$c" = 200 ] && ok "_request as X-HTTP-Method: GET with only GET on system/semantic" || bad "_request with only GET" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KA "$B/api/v2/system/semantic?all=true"); [ "$c" = 200 ] && ! grep -q '"service":"db"' /tmp/si_body && ok "all=true leaves out databases the role cannot read" || bad "all=true filtered" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KB -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"term","name":"itest by role","definition":{"meaning":"m"}}'); [ "$c" = 403 ] && ok "writing needs PATCH on db _schema (403)" || bad "catalog write needs _schema PATCH" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KC -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"term","name":"itest by role","definition":{"meaning":"m"}}'); [ "$c" = 200 ] && ok "PATCH on db _schema allows writing" || bad "catalog write with _schema PATCH" "$c $(head -c 300 /tmp/si_body)"
BYROLE=$(python3 -c 'import json;print(json.load(open("/tmp/si_body"))["resource"][0]["id"])' 2>/dev/null); [ -n "$BYROLE" ] && api -X DELETE "$B/api/v2/system/semantic/db/$BYROLE" >/dev/null
c=$(kc $KC -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"query","name":"itest role orders","definition":{"question":"q","table":"orders","order":"id desc"}}'); [ "$c" = 400 ] && grep -q 'not checked' /tmp/si_body && ok "dry run uses the author's own table access (orders not readable: not checked)" || bad "dry run with the author's access" "$c $(head -c 300 /tmp/si_body)"
c=$(kc $KC -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"query","name":"itest role customers","definition":{"question":"q","table":"customers","order":"id desc"}}'); [ "$c" = 200 ] && ok "dry run passes on a table the author reads" || bad "dry run on a readable table" "$c $(head -c 300 /tmp/si_body)"
BYROLE=$(python3 -c 'import json;print(json.load(open("/tmp/si_body"))["resource"][0]["id"])' 2>/dev/null); [ -n "$BYROLE" ] && api -X DELETE "$B/api/v2/system/semantic/db/$BYROLE" >/dev/null
P=$(curl -s -H "X-DreamFactory-API-Key: $KB" "$B/api/v2/system/semantic/db/_preview")
chk '"itest-global-secret" not in json.dumps(J) and not any(m.get("name","").startswith("itest") for m in (J.get("semantics") or {}).get("metrics",[]))' "_preview is scoped to the caller" "$P"
same "$P" "$(sem -H "X-DreamFactory-API-Key: $KB")" "_preview is exactly ?model=semantics (restricted role)"
for a in $AA $AB $AC $AD; do api -X DELETE "$B/api/v2/system/app/$a" >/dev/null; done
for r in $RA $RB $RC $RD; do api -X DELETE "$B/api/v2/system/role/$r" >/dev/null; done
for id in $SCOPED; do api -X DELETE "$B/api/v2/system/semantic/db/$id" >/dev/null; done

echo "== edit returns to draft"
R=$(api -X PATCH "$B/api/v2/system/semantic/db/$METRIC_ID" -d '{"definition":{"table":"orders","aggregates":[{"function":"AVG","field":"total_amount"}],"unit":"USD"}}')
chk 'J["status"]=="draft" and J["definition"]["aggregates"][0]["function"]=="AVG"' "changed definition back to draft" "$R"
R=$(api -X PATCH "$B/api/v2/system/semantic/db/$TERM_ID" -d '{"description":"only text changed"}')
chk 'J["status"]=="draft"' "description edit returns an approved entry to draft (agents read it)" "$R"
api -X POST "$B/api/v2/system/semantic/db/$TERM_ID/approve" >/dev/null
R=$(api -X PATCH "$B/api/v2/system/semantic/db/$TERM_ID" -d '{"description":"only text changed"}')
chk 'J["status"]=="approved"' "an unchanged description keeps approval" "$R"
R=$(api -X PATCH "$B/api/v2/system/semantic/db/$TERM_ID" -d '{"name":"itest shipped order renamed"}')
chk 'J["status"]=="draft" and J["name"]=="itest shipped order renamed"' "rename returns an approved entry to draft" "$R"
api -X PATCH "$B/api/v2/system/semantic/db/$TERM_ID" -d '{"name":"itest shipped order"}' >/dev/null
api -X POST "$B/api/v2/system/semantic/db/$TERM_ID/approve" >/dev/null
api -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"term","name":"itest other term","definition":{"meaning":"m"}}' >/dev/null
c=$(code -X PATCH "$B/api/v2/system/semantic/db/$TERM_ID" -d '{"name":"ITEST Other Term"}'); [ "$c" = 400 ] && grep -q "already exists" /tmp/si_body && ok "rename onto an existing name (any case) is a 400" || bad "rename onto an existing name" "$c $(head -c 300 /tmp/si_body)"
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"term","name":"ITEST OTHER TERM","definition":{"meaning":"m"}}'); [ "$c" = 400 ] && ok "create with an existing name in another case is a 400" || bad "case-insensitive duplicate on create" "$c"
OTHER=$(api "$B/api/v2/system/semantic/db" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin)["resource"] if e["name"]=="itest other term"))'); for id in $OTHER; do api -X DELETE "$B/api/v2/system/semantic/db/$id" >/dev/null; done
E=$(api "$B/api/v2/system/semantic/db/$TERM_ID"); chk 'J["status"]=="approved" and J["name"]=="itest shipped order"' "term back to its name, approved" "$E"

echo "== non-text values are 400s, not 500s or a vanished block"
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"term","name":"itest list value","definition":{"meaning":"m","maps_to":{"table":"orders","field":"status","value":["a","b"]}}}'); [ "$c" = 400 ] && grep -q "maps_to.value must be a single value" /tmp/si_body && ok "maps_to.value list rejected (400)" || bad "maps_to.value list rejected" "$c $(head -c 300 /tmp/si_body)"
c=$(code -X PATCH "$B/api/v2/system/semantic/db/$TERM_ID" -d '{"description":["x"]}'); [ "$c" = 400 ] && ok "PATCH description list rejected (400)" || bad "PATCH description list rejected" "$c $(head -c 300 /tmp/si_body)"
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"query","name":"itest list filter","definition":{"question":"q","table":"orders","filter":["a"]}}'); [ "$c" = 400 ] && ok "filter list rejected (400)" || bad "filter list rejected" "$c $(head -c 300 /tmp/si_body)"
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"query","name":"itest paging param","definition":{"question":"q","table":"orders","filter":"id > {limit}","params":[{"name":"limit","type":"integer"}]}}'); [ "$c" = 400 ] && grep -q "reserved" /tmp/si_body && ok "param named limit rejected (400)" || bad "param named limit rejected" "$c $(head -c 300 /tmp/si_body)"

echo "== validate"
V=$(api -X POST "$B/api/v2/system/semantic/db/_validate")
chk 'J["checked"]>=2 and J["stale"]==[]' "approved entries still match the schema" "$V"

echo "== free-text parts are proved against the service"
for body in '{"kind":"query","name":"itest bad filter","definition":{"question":"q","table":"orders","filter":"amount > 5"}}' \
            '{"kind":"query","name":"itest bad order","definition":{"question":"q","table":"orders","order":"amount DESC"}}' \
            '{"kind":"query","name":"itest bad related","definition":{"question":"q","table":"orders","related":"nope_rel"}}' \
            '{"kind":"metric","name":"itest bad metric filter","definition":{"table":"orders","aggregates":[{"function":"COUNT","field":"*"}],"filter":"amount > 5"}}'; do
  c=$(code -X POST "$B/api/v2/system/semantic/db" -d "$body"); n=$(echo "$body" | python3 -c 'import sys,json;print(json.load(sys.stdin)["name"])')
  [ "$c" = 400 ] && grep -qE "db rejected|is not a relationship" /tmp/si_body && ok "$n rejected (400)" || bad "$n rejected" "$c $(cat /tmp/si_body)"
done
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"query","name":"itest good params","definition":{"question":"q","table":"customers","filter":"email = {email} and id > {n}","order":"id desc","params":[{"name":"email","type":"string"},{"name":"n","type":"integer"}]}}')
[ "$c" = 200 ] && ok "valid filter with typed params accepted" || bad "valid filter with typed params accepted" "$c $(cat /tmp/si_body)"
GOOD=$(python3 -c 'import json;print(json.load(open("/tmp/si_body"))["resource"][0]["id"])' 2>/dev/null); [ -n "$GOOD" ] && api -X DELETE "$B/api/v2/system/semantic/db/$GOOD" >/dev/null

echo "== stale when the schema moves"
api -X DELETE "$B/api/v2/db/_schema/semantic_itest_tmp" >/dev/null
c=$(code -X POST "$B/api/v2/db/_schema" -d '{"resource":[{"name":"semantic_itest_tmp","field":[{"name":"id","type":"id"},{"name":"code","type":"string"}]}]}')
[ "$c" = 200 ] || bad "temp table created" "$c $(cat /tmp/si_body)"
R=$(api -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"query","name":"itest tmp codes","definition":{"question":"All codes","table":"semantic_itest_tmp","fields":["id","code"]}}')
TMP=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["resource"][0]["id"])')
api -X POST "$B/api/v2/system/semantic/db/$TMP/approve" >/dev/null
M=$(model "${A[@]}"); chk 'any(q["name"]=="itest tmp codes" for q in J["semantics"].get("verified_queries",[]))' "entry on the temp table is served" "$M"
api -X DELETE "$B/api/v2/db/_schema/semantic_itest_tmp" >/dev/null
V=$(api -X POST "$B/api/v2/system/semantic/db/_validate")
chk 'any(s["name"]=="itest tmp codes" and "semantic_itest_tmp does not exist" in s["reason"] for s in J["stale"])' "_validate marks it stale with the reason" "$V"
E=$(api "$B/api/v2/system/semantic/db/$TMP")
chk 'J["status"]=="stale" and J["stale_reason"]' "entry reads stale" "$E"
M=$(model "${A[@]}"); chk 'not any(q["name"]=="itest tmp codes" for q in J["semantics"].get("verified_queries",[]))' "stale entry no longer served" "$M"
c=$(code -X POST "$B/api/v2/system/semantic/db/$TMP/approve"); [ "$c" = 400 ] && ok "cannot re-approve while the table is gone" || bad "cannot re-approve while the table is gone" "$c"
api -X DELETE "$B/api/v2/system/semantic/db/$TMP" >/dev/null

echo "== notes"
R=$(api -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"note","name":"itest zero totals","definition":{"text":"Orders with total_amount = 0 are test rows; exclude them from revenue.","applies_to":[{"table":"orders","field":"total_amount"}]}}')
chk 'J["resource"][0]["definition"]["severity"]=="warning"' "note created (warning by default)" "$R"
NOTE_ID=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["resource"][0]["id"])')
api -X POST "$B/api/v2/system/semantic/db/$NOTE_ID/approve" >/dev/null
M=$(model "${A[@]}")
chk 'any(w.startswith("itest zero totals (orders.total_amount): Orders with total_amount = 0") for w in J["semantics"]["warnings"]) and list(J["semantics"])[:2]==["guidance","warnings"]' "approved note is a warning ahead of the glossary" "$M"
chk '[g for g in J["semantics"]["glossary"] if g["term"]=="itest shipped order"][0]["value"]=="shipped"' "glossary mapping is inlined (table/field/value)" "$M"
R=$(api -X PATCH "$B/api/v2/system/semantic/db/$NOTE_ID" -d '{"name":"orders with total_amount = 0 are test rows…"}'); api -X POST "$B/api/v2/system/semantic/db/$NOTE_ID/approve" >/dev/null
chk '"orders.total_amount: Orders with total_amount = 0 are test rows; exclude them from revenue." in J["semantics"]["warnings"]' "a name that repeats the text is not sent twice" "$(model "${A[@]}")"
api -X PATCH "$B/api/v2/system/semantic/db/$NOTE_ID" -d '{"name":"itest zero totals"}' >/dev/null; api -X POST "$B/api/v2/system/semantic/db/$NOTE_ID/approve" >/dev/null
c=$(code -X POST "$B/api/v2/system/semantic/db" -d '{"kind":"note","name":"itest bad note","definition":{"text":"x","applies_to":[{"table":"nope"}]}}')
[ "$c" = 400 ] && grep -q "table nope does not exist" /tmp/si_body && ok "note on a missing table rejected (400)" || bad "note on a missing table rejected" "$c $(cat /tmp/si_body)"

echo "== export / import round trip"
X=$(api "$B/api/v2/system/semantic/db/_export")
chk 'J["service"]=="db" and sum(1 for e in J["entries"] if e["name"].startswith("itest "))>=4 and all("id" not in e for e in J["entries"])' "_export lists entries without ids" "$X"
echo "$X" | python3 -c 'import sys,json;d=json.load(sys.stdin);d["entries"]=[e for e in d["entries"] if e["name"].startswith("itest ")];json.dump(d,open("/tmp/si_export.json","w"))'
for id in $IDS $NOTE_ID; do api -X DELETE "$B/api/v2/system/semantic/db/$id" >/dev/null; done
I=$(api -X POST "$B/api/v2/system/semantic/db/_import?approve=true" --data-binary @/tmp/si_export.json)
chk 'J["created"]>=4 and J["failed"]==[] and J["approved"]>=3' "_import recreates and approves the exported entries" "$I"
I=$(api -X POST "$B/api/v2/system/semantic/db/_import?approve=true" --data-binary @/tmp/si_export.json)
chk 'J["created"]==0 and J["unchanged"]>=4 and J["failed"]==[]' "re-import is a no-op" "$I"
python3 -c 'import json;json.dump({"entries":[{"kind":"note","name":"itest huge note","description":"d"*70000,"definition":{"text":"t","applies_to":[{"table":"orders"}]}},{"kind":"note","name":"itest small note","definition":{"text":"t","applies_to":[{"table":"orders"}]}}]},open("/tmp/si_huge.json","w"))'
c=$(code -X POST "$B/api/v2/system/semantic/db/_import" --data-binary @/tmp/si_huge.json)
[ "$c" = 200 ] && python3 -c 'import json,sys;J=json.load(open("/tmp/si_body"));sys.exit(0 if J["created"]==1 and [f["name"] for f in J["failed"]]==["itest huge note"] else 1)' && ok "a database error fails only its entry (200, reported under failed)" || bad "database error per entry" "$c $(head -c 300 /tmp/si_body)"
I=$(api -X POST "$B/api/v2/system/semantic/db/_import" -d '{"entries":[{"kind":"metric","name":"itest broken import","definition":{"table":"orders","aggregates":[]},"status":"approved"},{"kind":"term","name":"itest shipped order","description":"edited by import","definition":{"meaning":"An order that has left the warehouse","synonyms":["dispatched"],"maps_to":{"table":"orders","field":"status","value":"shipped"}}}]}')
chk 'len(J["failed"])==1 and J["failed"][0]["name"]=="itest broken import" and J["updated"]==1' "a bad entry is reported, the good one updated" "$I"
L=$(api "$B/api/v2/system/semantic/db")
chk 'any(e["name"]=="itest shipped order" and e["source"]=="imported" and e["description"]=="edited by import" for e in J["resource"])' "imported entries carry source=imported" "$L"
IDS=$(echo "$L" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin)["resource"] if e["name"].startswith("itest ")))')

echo "== seed from descriptions, labels and comments"
api -X PATCH "$B/api/v2/db/_schema/orders/_field/status" -d '{"description":"Order status: pending, processing, shipped or cancelled.","label":"Order status"}' >/dev/null
api -X PATCH "$B/api/v2/db/_schema/orders" -d '{"description":"One row per customer order (itest)."}' >/dev/null
S=$(api -X POST "$B/api/v2/system/semantic/db/_seed?dry_run=true")
chk 'J["dry_run"] and J["created"]==0 and any(e["name"]=="Order status" and e["definition"]["maps_to"]=={"table":"orders","field":"status"} for e in J["entries"]) and any(e["name"]=="orders" and e["definition"]["meaning"].startswith("One row per customer order") for e in J["entries"])' "dry run lists the column and table candidates" "$S"
S=$(api -X POST "$B/api/v2/system/semantic/db/_seed")
chk 'J["created"]>=2 and all(e["status"]=="draft" and e["source"]=="seeded" for e in J["entries"])' "seed creates draft terms with source=seeded" "$S"
SEEDED=$(echo "$S" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin)["entries"]))')
S=$(api -X POST "$B/api/v2/system/semantic/db/_seed")
chk 'J["created"]==0 and J["skipped"]>=2' "a second seed skips what exists" "$S"
for id in $SEEDED; do api -X DELETE "$B/api/v2/system/semantic/db/$id" >/dev/null; done
api -X PATCH "$B/api/v2/db/_schema/orders/_field/status" -d '{"description":"","label":""}' >/dev/null
api -X PATCH "$B/api/v2/db/_schema/orders" -d '{"description":""}' >/dev/null
S=$(api -X POST "$B/api/v2/system/semantic/db/_seed?dry_run=true")
chk 'not any(e["name"] in ("Order status","orders") for e in J["entries"])' "descriptions cleared again, nothing left to seed from orders" "$S"

cat > /tmp/semantic_ai_fixture.py <<'PYF'
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
REPLY = {"entries": [
  {"kind": "term", "name": "itest ai cancelled order", "description": "Order cancelled before shipping", "confidence": 0.9,
   "definition": {"meaning": "An order whose status is cancelled", "maps_to": {"table": "orders", "field": "status", "value": "cancelled"}}},
  {"kind": "note", "name": "itest ai zero totals", "description": "Suspicious rows", "confidence": 0.6,
   "definition": {"text": "Orders with total_amount = 0 look like test rows.", "severity": "warning", "applies_to": [{"table": "orders", "field": "total_amount"}]}},
  {"kind": "metric", "name": "itest ai revenue", "description": "Sum of order totals", "confidence": 0.8,
   "definition": {"table": "orders", "aggregates": [{"function": "SUM", "field": "total_amount", "alias": "revenue"}]}},
  {"kind": "metric", "name": "itest ai bogus", "description": "names a column that does not exist", "confidence": 0.3,
   "definition": {"table": "orders", "aggregates": [{"function": "SUM", "field": "amount"}]}}
]}
class H(BaseHTTPRequestHandler):
    def do_POST(self):
        n = int(self.headers.get("Content-Length", 0))
        raw = self.rfile.read(n) or b"{}"
        open("/tmp/semantic_ai_last.json", "wb").write(raw)
        body = json.loads(raw)
        saw_model = any('"orders"' in (m.get("content") or "") for m in body.get("messages", []))
        content = "```json\n" + json.dumps(REPLY) + "\n```" if saw_model else '{"entries": []}'
        out = {"id": "fx", "object": "chat.completion", "model": body.get("model", "fixture"),
               "choices": [{"index": 0, "message": {"role": "assistant", "content": content}, "finish_reason": "stop"}],
               "usage": {"prompt_tokens": 123, "completion_tokens": 45}}
        data = json.dumps(out).encode()
        self.send_response(200); self.send_header("Content-Type", "application/json"); self.send_header("Content-Length", str(len(data))); self.end_headers(); self.wfile.write(data)
    def log_message(self, *a): pass
HTTPServer(("127.0.0.1", 8098), H).serve_forever()
PYF
echo "== draft with an AI connection (fixture provider)"
python3 /tmp/semantic_ai_fixture.py & FIXPID=$!
sleep 1
api -X DELETE "$B/api/v2/system/service?filter=name%3Dsemantic_itest_ai" >/dev/null 2>&1
c=$(code -X POST "$B/api/v2/system/service?fields=id" -d '{"resource":[{"name":"semantic_itest_ai","label":"itest AI","type":"ai_connection","is_active":true,"config":{"provider":"openai_compatible","base_url":"http://127.0.0.1:8098","api_key":"fixture","default_model":"fixture-1","max_tokens":4000}}]}')
[ "$c" = 200 -o "$c" = 201 ] && ok "AI connection service created" || bad "AI connection service created" "$c $(cat /tmp/si_body)"
AIID=$(python3 -c 'import json;print(json.load(open("/tmp/si_body"))["resource"][0]["id"])' 2>/dev/null)
c=$(code -X POST "$B/api/v2/system/semantic/db/_draft" -d '{}')
[ "$c" = 400 ] && grep -q "ai_service is required" /tmp/si_body && ok "_draft needs ai_service (400)" || bad "_draft needs ai_service" "$c $(cat /tmp/si_body)"
rm -f /tmp/semantic_ai_last.json
D=$(api -X POST "$B/api/v2/system/semantic/db/_draft" -d '{"ai_service":"semantic_itest_ai","dry_run":true,"tables":["orders"],"max_tokens":999999}')
chk 'J["dry_run"] and J["proposed"]==4 and J["created"]==0 and len(J["entries"])==3 and J["rejected"][0]["name"]=="itest ai bogus" and "orders.amount does not exist" in J["rejected"][0]["reason"] and J["input_tokens"]==123' "dry run screens the model reply against the schema" "$D"
ROW=$(api "$B/api/v2/db/_table/orders?limit=1")
cat > /tmp/si_prompt_check.py <<'PYC'
import json, sys
row = json.loads(sys.argv[1])["resource"][0]
prompt = " ".join(m.get("content") or "" for m in json.load(open("/tmp/semantic_ai_last.json")).get("messages", []))
values = [str(v) for k, v in row.items() if k != "status" and isinstance(v, str) and len(v) >= 6]
leaked = [v for v in values if v in prompt]
sys.exit(0 if values and not leaked and "sample_data" not in prompt and "enum_values" not in prompt else 1)
PYC
python3 /tmp/si_prompt_check.py "$ROW" && ok "by default no sample rows or enum values reach the LLM" || bad "by default no sample rows or enum values reach the LLM" "$ROW"
chk 'json.load(open("/tmp/semantic_ai_last.json")).get("max_tokens")==16000' "max_tokens is capped at 16000" '{}'
N=$(php /tmp/mq.php "SELECT COUNT(*) FROM ai_usage_log WHERE service_id=$AIID AND resource='semantic_draft' AND status='success'")
[ "${N:-0}" -ge 1 ] && ok "drafting is logged in df-ai's usage log ($N row)" || bad "drafting is logged in df-ai's usage log" "$N"
api -X POST "$B/api/v2/system/semantic/db/_draft" -d '{"ai_service":"semantic_itest_ai","dry_run":true,"tables":["orders"],"include_samples":true}' >/dev/null
chk '"sample_data" in open("/tmp/semantic_ai_last.json").read()' "include_samples:true sends the sample rows" '{}'
# A hard-stop budget of $0 on the connection: drafting must be refused before the provider is called.
php /tmp/mq.php "INSERT INTO ai_budget (dimension_type, dimension_id, period, budget_usd, hard_stop, label, is_active, created_at, updated_at) VALUES ('service', $AIID, 'monthly', 0, 1, 'semantic itest cap', 1, NOW(), NOW())" >/dev/null
rm -f /tmp/semantic_ai_last.json
c=$(code -X POST "$B/api/v2/system/semantic/db/_draft" -d '{"ai_service":"semantic_itest_ai","dry_run":true,"tables":["orders"]}')
php /tmp/mq.php "DELETE FROM ai_budget WHERE label='semantic itest cap'" >/dev/null
[ "$c" = 429 ] && [ ! -f /tmp/semantic_ai_last.json ] && ok "the connection's hard-stop budget applies to drafting (429, provider not called)" || bad "budget applies to drafting" "$c $(head -c 300 /tmp/si_body)"
D=$(api -X POST "$B/api/v2/system/semantic/db/_draft" -d '{"ai_service":"semantic_itest_ai"}')
chk 'J["created"]==3 and all(e["status"]=="draft" and e["source"]=="drafted" for e in J["entries"]) and any("AI draft, confidence 0.9" in (e["description"] or "") for e in J["entries"]) and J["model"]=="fixture-1"' "drafted entries stored as drafts with source=drafted" "$D"
DRAFTED=$(echo "$D" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin)["entries"]))')
D=$(api -X POST "$B/api/v2/system/semantic/db/_draft" -d '{"ai_service":"semantic_itest_ai"}')
chk 'J["created"]==0 and len(J["rejected"])==4' "a repeat run rejects the names that now exist" "$D"
M=$(model "${A[@]}")
chk 'not any(g["term"].startswith("itest ai") for g in J.get("semantics",{}).get("glossary",[]))' "drafts stay out of the model until approved" "$M"
for id in $DRAFTED; do api -X DELETE "$B/api/v2/system/semantic/db/$id" >/dev/null; done
api -X DELETE "$B/api/v2/system/service/$AIID" >/dev/null
kill $FIXPID 2>/dev/null

echo "== cleanup"
IDS=$(api "$B/api/v2/system/semantic/db" | python3 -c 'import sys,json;print(" ".join(str(e["id"]) for e in json.load(sys.stdin).get("resource",[]) if e["name"].startswith("itest ")))')
for id in $IDS; do api -X DELETE "$B/api/v2/system/semantic/db/$id" >/dev/null; done
L=$(api "$B/api/v2/system/semantic/db")
chk 'not any(e["name"].startswith("itest") for e in J["resource"])' "entries deleted" "$L"
echo "== RESULT: $PASSN passed, $FAILN failed"
INNER
$COMPOSE cp "$SYSDB_QUERY" $WEB:/tmp/mq.php >/dev/null 2>&1
$COMPOSE cp /tmp/semantic-itest-inner.sh $WEB:/tmp/semantic-itest-inner.sh >/dev/null 2>&1
$COMPOSE exec -T -e EMAIL="$EMAIL" -e PASS="$PASS" -e DF_BASE="$DF_BASE" $WEB bash /tmp/semantic-itest-inner.sh </dev/null
$COMPOSE exec -T $WEB sh -c "cd $APP_DIR && php artisan tinker /tmp/semantic_itest_admin_teardown.php 2>/dev/null" </dev/null | grep TEARDOWN
