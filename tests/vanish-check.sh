#!/usr/bin/env bash
# Local docker checks of wp vanish with a site manifest: scan, check, canary, readonly.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
export DOCKER_CONTEXT="${DOCKER_CONTEXT:-orbstack}"
DB_C="docker-environment-db-1"
CANARY="wplm-canary@canary-check.invalid"
IN_MANIFEST="/tmp/wplm/manifest.json"
GUARD="--exec=set_error_handler(function(\$n,\$s){return \$n===E_WARNING&&strpos(\$s,'Constant WPINC already defined')!==false;});defined('WPINC')||define('WPINC','wp-includes');"
LOADED="--exec=WP_CLI::add_wp_hook('plugins_loaded',function(){require '/tmp/wplm/wp-local-maker.php';});"
READS='^(SELECT |SHOW |SET SESSION TRANSACTION (READ ONLY|ISOLATION LEVEL REPEATABLE READ)$|START TRANSACTION (WITH CONSISTENT SNAPSHOT|/\*!40100 WITH CONSISTENT SNAPSHOT \*/)$|SAVEPOINT sp$|ROLLBACK TO SAVEPOINT sp$|RELEASE SAVEPOINT sp$|UNLOCK TABLES$|SET NAMES utf8mb4$|SET SQL_QUOTE_SHOW_CREATE=1$|SET SESSION character_set_results = |SET @@SQL_MODE=|SET TIME_ZONE=|SET @@MAX_STATEMENT_TIME=|SET WAIT_TIMEOUT=DEFAULT)'

die() {
	echo "FAIL $1 $2"
	exit 1
}

usage() {
	echo "usage: $0 scan <site> <out.json> | check <site> <manifest> | canary <site> <manifest> | readonly <site> <manifest>" >&2
	exit 2
}

wp_raw() {
	docker-wp-cli "$SITE" "$@" --skip-plugins=wp-local-maker --require=/tmp/wplm/wp-local-maker.php
}

wp_site() {
	wp_raw "$@" 2>/dev/null
}

sql() {
	local db="$1"
	shift
	docker exec "$DB_C" sh -c 'exec mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B "$@"' sh "$db" "$@"
}

sql_import() {
	docker exec -i "$DB_C" sh -c 'exec mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" "$1"' sh "$1"
}

load_plugin() {
	docker exec "$SITE_C" mkdir -p /tmp/wplm/includes || exit 1
	docker cp "$ROOT/includes/." "$SITE_C:/tmp/wplm/includes" || exit 1
	docker cp "$ROOT/wp-local-maker.php" "$SITE_C:/tmp/wplm/wp-local-maker.php" || exit 1
}

setup() {
	W="${TMPDIR:-/tmp}/wplm-check-$SITE"
	mkdir -p "$W"
	load_plugin
	SRC="$(wp_site config get DB_NAME)"
	DBUSER="$(wp_site config get DB_USER)"
	PREFIX="$(wp_site config get table_prefix)"
	SCR="wplm_check_$SITE"
	[ -n "$SRC" ] && [ -n "$DBUSER" ] && [ -n "$PREFIX" ] || die SETUP "cannot read DB_NAME, DB_USER or prefix of $SITE"
}

load_manifest() {
	jq -e '.tables | type == "object"' "$MANIFEST" >/dev/null 2>&1 || die SETUP "$MANIFEST is not a manifest"
	docker cp "$MANIFEST" "$SITE_C:$IN_MANIFEST" || die SETUP "cannot copy $MANIFEST"
}

export_dump() {
	local start=$SECONDS rc
	wp_raw vanish export - --manifest="$IN_MANIFEST" >"$W/vanish.sql" 2>"$W/vanish.err"
	rc=$?
	echo "TIME EXPORT $SITE $((SECONDS - start))s rc=$rc $(wc -c <"$W/vanish.sql" | tr -d ' ') bytes"
	return "$rc"
}

verify() {
	local start=$SECONDS rc
	wp_raw "$@" vanish verify --manifest="$IN_MANIFEST" --dbname="$SCR" >"$W/verify.out" 2>&1
	rc=$?
	echo "TIME VERIFY $SITE $((SECONDS - start))s rc=$rc"
	return "$rc"
}

checksums() {
	sql "$SRC" -e "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" | cut -f1 | LC_ALL=C sort >"$W/base.txt"
	[ -s "$W/base.txt" ] || return 1
	sql "$SRC" -e "CHECKSUM TABLE $(sed 's/.*/`&`/' "$W/base.txt" | paste -sd, -)"
}

cmd_scan() {
	local start=$SECONDS
	wp_raw vanish scan >"$W/scan.json" 2>"$W/scan.err" || die SCAN "wp vanish scan failed: $(tail -c 300 "$W/scan.err")"
	jq -e '.draft.tables | type == "object"' "$W/scan.json" >/dev/null || die SCAN "stdout is not a scan report"
	jq '.draft' "$W/scan.json" >"$1" || die SCAN "cannot write $1"
	echo "TIME SCAN $SITE $((SECONDS - start))s"
	echo "PASS SCAN $SITE $(jq '.tables | length' "$1") draft entries, report $W/scan.json, draft $1"
}

cmd_check() {
	local start t bad=""
	checksums >"$W/sum-before.txt" || die CHECK "cannot checksum $SRC"
	export_dump || die CHECK "export failed: $(grep -m1 -a 'Error' "$W/vanish.err" | cut -c1-300)"
	checksums >"$W/sum-after.txt" || die CHECK "cannot checksum $SRC"
	cmp -s "$W/sum-before.txt" "$W/sum-after.txt" || die CHECK "source checksums changed: $(diff "$W/sum-before.txt" "$W/sum-after.txt" | grep '^>' | head -3 | paste -sd' ' -)"
	echo "PASS CHECK $SITE source checksums unchanged ($(wc -l <"$W/base.txt" | tr -d ' ') tables)"
	LC_ALL=C grep -a -o '^CREATE TABLE `[^`]*`' "$W/vanish.sql" | cut -d'`' -f2 | LC_ALL=C sort -u >"$W/created.txt"
	bad="$(LC_ALL=C comm -23 "$W/base.txt" "$W/created.txt" | head -5 | paste -sd' ' -)"
	[ -z "$bad" ] || die CHECK "no CREATE TABLE for: $bad"
	for t in $(sed -n 's/^Not in the manifest, structure only: //p' "$W/vanish.err"); do
		jq -e --arg k "$(echo "$t" | sed -E "s/^${PREFIX}([0-9]+_)?//")" '.tables | has($k)' "$MANIFEST" >/dev/null && bad="$bad $t"
	done
	[ -z "$bad" ] || die CHECK "default-none warning for listed tables:$bad"
	echo "PASS CHECK $SITE $(wc -l <"$W/created.txt" | tr -d ' ') CREATE TABLE, $(grep -c '^Not in the manifest' "$W/vanish.err") default-none warnings"
	start=$SECONDS
	sql mysql -e "DROP DATABASE IF EXISTS \`$SCR\`; CREATE DATABASE \`$SCR\`; GRANT ALL ON \`$SCR\`.* TO '$DBUSER'@'%'" || die CHECK "cannot create $SCR"
	sql_import "$SCR" <"$W/vanish.sql" || die CHECK "import into $SCR failed"
	echo "TIME IMPORT $SITE $((SECONDS - start))s"
	verify || die CHECK "verify failed: $(grep -v '^Verify' "$W/verify.out" | head -20 | paste -sd'|' -) $(grep -o 'Verify failed:.*' "$W/verify.out" | cut -c1-300)"
	echo "PASS CHECK $SITE"
	verify "$GUARD" || die CHECK "verify failed under the staging sync guard: $(grep -o 'Error:.*' "$W/verify.out" | cut -c1-300)"
	docker-wp-cli "$SITE" --skip-plugins=wp-local-maker "$LOADED" vanish verify --manifest="$IN_MANIFEST" --dbname="$SCR" >"$W/loaded.out" 2>&1 && die CHECK "verify ran with WordPress loaded"
	grep -q '^Error: WordPress is loaded' "$W/loaded.out" || die CHECK "no refusal with WordPress loaded: $(tail -c 300 "$W/loaded.out")"
	echo "PASS CHECK $SITE verify runs under the staging sync guard and refuses a loaded WordPress"
}

cmd_canary() {
	local k t col=""
	[ -n "$(sql "$SCR" -e "SHOW TABLES" 2>/dev/null)" ] || die CANARY "no scratch copy $SCR: run check first"
	for k in $(jq -r '.tables | to_entries[] | select(.value.mode == "full") | .key' "$MANIFEST"); do
		t="$PREFIX$k"
		col="$(sql information_schema -e "SELECT COLUMN_NAME FROM COLUMNS WHERE TABLE_SCHEMA = '$SCR' AND TABLE_NAME = '$t' AND DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext') AND COALESCE(CHARACTER_MAXIMUM_LENGTH, 255) >= 64 ORDER BY ORDINAL_POSITION LIMIT 1")"
		[ -n "$col" ] && sql "$SCR" -e "INSERT INTO \`$t\` (\`$col\`) VALUES ('$CANARY')" 2>/dev/null && break
		col=""
	done
	[ -n "$col" ] || die CANARY "no full table of $SCR takes a canary row"
	echo "SEED CANARY $SCR $t.$col"
	verify && die CANARY "verify passed with a canary in $t.$col"
	grep -qF "$t.$col: " "$W/verify.out" || die CANARY "verify did not name $t.$col: $(head -c 300 "$W/verify.out")"
	grep -qF "$CANARY" "$W/verify.out" && die CANARY "verify printed the canary address"
	echo "BLOCKED CANARY verify: $(grep -F "$t.$col: " "$W/verify.out")"
	t="${PREFIX}zz_vanish_canary"
	sql "$SRC" -e "CREATE TABLE IF NOT EXISTS \`$t\` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, email VARCHAR(190) NOT NULL DEFAULT '')" || die CANARY "cannot create $t in $SRC"
	echo "SEED CANARY $SRC $t"
	export_dump && die CANARY "export passed with $t unlisted"
	[ ! -s "$W/vanish.sql" ] || die CANARY "blocked export wrote $(wc -c <"$W/vanish.sql" | tr -d ' ') bytes to stdout"
	grep -qF "$t: not in the manifest and has PII column email" "$W/vanish.err" || die CANARY "no PII-column message for $t: $(tail -c 300 "$W/vanish.err")"
	echo "BLOCKED CANARY export: $(grep -o 'Export blocked:.*' "$W/vanish.err" | cut -c1-200)"
	echo "PASS CANARY $SITE"
}

log_restore() {
	sql mysql -e "SET GLOBAL general_log = $LOG_ON; SET GLOBAL log_output = '$LOG_OUT'"
}

cmd_readonly() {
	local start mine bad rc
	read -r LOG_ON LOG_OUT <<<"$(sql mysql -e "SELECT @@general_log, @@log_output")"
	[ -n "$LOG_OUT" ] || die READONLY "cannot read the general log settings"
	start="$(sql mysql -e "SELECT NOW(6)")"
	trap log_restore EXIT
	sql mysql -e "SET GLOBAL log_output = 'TABLE'; SET GLOBAL general_log = 1" || die READONLY "cannot enable the general log"
	export_dump
	rc=$?
	log_restore
	trap - EXIT
	echo "INFO READONLY general_log=$LOG_ON log_output=$LOG_OUT restored"
	[ "$rc" = 0 ] || die READONLY "export failed: $(grep -m1 -a 'Error' "$W/vanish.err" | cut -c1-300)"
	mine="event_time >= '$start' AND thread_id IN (SELECT thread_id FROM mysql.general_log WHERE event_time >= '$start' AND command_type = 'Connect' AND user_host LIKE '%[${DBUSER}] @%')"
	sql mysql -e "SELECT command_type, argument FROM mysql.general_log WHERE $mine AND command_type NOT IN ('Connect', 'Quit')" >"$W/readonly.tsv" || die READONLY "cannot read the general log"
	echo "INFO READONLY $(sql mysql -e "SELECT COUNT(DISTINCT thread_id) FROM mysql.general_log WHERE $mine") connections, $(wc -l <"$W/readonly.tsv" | tr -d ' ') statements"
	grep -q '^Query	SELECT' "$W/readonly.tsv" || die READONLY "the log holds no SELECT of $DBUSER"
	bad="$(cut -f1 "$W/readonly.tsv" | sort -u | grep -vx 'Query\|Init DB')"
	[ -z "$bad" ] || die READONLY "command types outside the list: $bad"
	bad="$(awk -F'\t' '$1 == "Query" { print $2 }' "$W/readonly.tsv" | sed -E 's#^/\*M?![0-9]+ ##' | grep -viE "$READS" | sort | uniq -c | sort -rn | head -5 | cut -c1-160)"
	[ -z "$bad" ] || die READONLY "statements outside the list: $bad"
	bad="$(grep -iE 'INTO (OUT|DUMP)FILE|FOR UPDATE|LOCK IN SHARE MODE|@@GLOBAL|SET GLOBAL' "$W/readonly.tsv" | head -3 | cut -c1-160)"
	[ -z "$bad" ] || die READONLY "locking, file or global statements: $bad"
	echo "PASS READONLY $SITE"
}

[ $# -eq 3 ] || usage
MODE="$1"
SITE="$2"
SITE_C="docker-environment-site-$SITE-1"
case "$MODE" in
scan)
	setup
	cmd_scan "$3"
	;;
check | canary | readonly)
	MANIFEST="$3"
	setup
	load_manifest
	"cmd_$MODE"
	;;
*) usage ;;
esac
