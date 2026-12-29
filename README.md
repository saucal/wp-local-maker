# WP Local Maker

Ever got into a situation where downloading a full database backup of a site is just too hard on your localhost? Loading a 1+ GB sql dump into mysql is killing it's resources?

Enters **WP Local Maker**, the tool that will create a copy of the database with a reduced amount of certain data types. Eg: Do you have a large WooCommerce + WooCommerce Subscriptions site? Do you really need all 300k+ orders on your local to develop the new theme redesign?

## How this works

The way the plugin works, is that it goes through every table on the database, and copies the data entirely by default. If any module of the plugin setup a special handling of a certain table, that module will determine what data to copy.

The modular structure of the plugin allows other plugins to extend it's functionality. This way, some modules are bundled by default, and some are ok to keep as external plugins (eg: some specific custom table handling for a specific site).

Each module is intended as an organizational element for specific plugins. Eg: there's a module for WooCommerce, another for WooCommerce Subscriptions, another for Gravity Forms, etc.

All of the processing is done through as-optimized-as-possible queries to MySQL to move data from the original tables, into structural mirrors that will contain the data to be. 

## Let's try it

All of the functionality of the plugin is made available through WP CLI, and the plugin itself does nothing in any other context.

To install it as a WP-CLI package run:

```sh
wp package install saucal/wp-local-maker:@master
```

The command to run is:

```sh
wp backup export
```

Use the help option to get further details

```sh
wp backup export --help
```

## Vanish: read-only PII-free export

`wp vanish` exports a copy of the database without customer data, and never writes to the database it reads. It runs no statement that writes data: only reads plus session and transaction statements (`SET`, `START TRANSACTION`, `SAVEPOINT`, `ROLLBACK TO SAVEPOINT`, `RELEASE SAVEPOINT`, `UNLOCK TABLES`). The PHP session is READ ONLY; the `mysqldump` binary sessions are not. Each site has a manifest that names its own tables; the general rules cover the rest.

### Manifest

The manifest is a JSON file, described by [`vanish-manifest.schema.json`](vanish-manifest.schema.json). Pass it with `--manifest=<path>`, or as base64 with `--manifest-json=<base64>`. A minimal manifest:

```json
{
	"version": 1,
	"project": "example-site",
	"host": "pressable",
	"tables": {
		"example_settings": { "mode": "full" },
		"example_log": { "mode": "none" },
		"example_favorites": { "mode": "users", "column": "user_id" },
		"example_gallery": { "mode": "posts", "column": "post_id" },
		"example_items": { "mode": "where", "where": "status = 'public'" }
	},
	"drop_post_types": [ "example_quote" ],
	"drop_options": [ "example_api_%" ],
	"drop_meta_keys": { "postmeta": [ "_example_phone" ], "usermeta": [], "termmeta": [], "sitemeta": [] },
	"allow_emails": [ "shop@example.com" ],
	"allow_email_domains": [ "example.com" ],
	"allow_ip_keys": [ "options:example_db_versions", "postmeta:_example_required", "example_releases.build" ]
}
```

- `version`, `project`, `host` (`kinsta`, `pressable`, `saucal` or `vip`) and `tables` are required. `scan` and `notes` are optional.
- A `tables` key is the table name without the table prefix and blog number: `example_log` covers `wp_example_log` and `wp_2_example_log`.
- Modes: `full` (every row), `none` (structure only), `users` (rows whose `column` holds an exported user ID), `posts` (rows whose `column` holds an exported post ID of the same blog), `where` (rows that match the SQL predicate).
- `drop_post_types` adds blocked post types. `drop_options` and `drop_meta_keys` take SQL `LIKE` patterns of option names and meta keys to leave out; `drop_meta_keys` has one list per meta table: `postmeta`, `usermeta`, `termmeta` and `sitemeta` (network meta). The `postmeta` keys `_wp_attached_file` and `_wp_attachment_metadata` are always exported, whatever a pattern says, and scan and verify do not report the emails or IPs in them: without them a site shows no images.
- `allow_emails` and `allow_email_domains` are addresses that the value scans accept.
- `allow_ip_keys` names exact option rows (`options:<option_name>`), meta rows (`postmeta:`, `termmeta:` or `sitemeta:<meta_key>`), rows of a plugin table with a `meta_key` or `option_name` column (`<table key>:<meta_key or option_name>`) and plugin table columns (`<table key>.<column>`) where the value scans do not count IPs, such as 4-part version strings under keys like `required`. No patterns. Core tables, tables a general rule owns, `meta_value` and `option_value` columns, and tables with a `meta_key` or `option_name` column on any blog take no column form. Emails in them still count. `vanish-manifest.schema.json` checks the shape only; `wp vanish` rejects the core, rule-owned and key-value forms when it loads the manifest.
- An unknown key or mode, a wrong version, a missing `column` or `where`, a key that matches no table, or a key a general rule owns stops the command with an error that names the key.

### General rules

- Users: only staff and their meta. Staff are network super admins and users who hold, on any blog, a staff role (`administrator`, `editor`, `author`, `contributor`, `shop_manager`, `wpseo_manager`, `wpseo_editor`) or a role or direct grant of `manage_options`, `manage_woocommerce`, `edit_others_posts`, `edit_users` or `moderate_comments`; a role or capability set to false does not count. Session tokens are left out. Role-less users (see Posts) are left out too.
- Posts: posts written by any other existing user with a role on any blog are dropped. Posts by a deleted user, or by a role-less user (no role or capability set to true on any blog), are kept; the scan reports them per post type (`deleted_authors`, `roleless_authors`) to choose `drop_post_types`. Order, subscription, form entry, log, lead and similar post types are blocked. A post is dropped when a post up its parent chain has a blocked post type, is dropped by the author rule, or does not exist; attachments keep their own rules. Coupons, revisions, trashed posts and auto-drafts are not exported, except a trashed parent of an exported post. The export keeps the 50 newest `post` posts and the 500 newest unattached attachments.
- Structure only: comments, orders (HPOS and posts), order items and stats, payment tokens, customers, sessions, Action Scheduler data, LearnDash student data, form entries, logs, translation strings, OAuth tokens (clients re-authorize on the copy) and the other rule tables.
- Kept: the other core tables, the WooCommerce configuration tables (attributes, tax rates, shipping zones, download directories, the product attributes lookup of exported products), LearnDash quiz definitions and the third-party tables this plugin plans.
- Options: transients and WooCommerce sessions are left out. Network meta (`sitemeta`): transients are left out.

### Default-deny

A table that neither a general rule nor the manifest names is exported as structure only, with one `Not in the manifest, structure only: <table>` line on STDERR. When such a table has a PII column (an email, order, customer or buyer ID, or IP column), the export stops before it writes anything and names the table and the column. Add the table to the manifest to go on.

### Scan

`wp vanish scan [--manifest=<path>]` prints JSON on STDOUT and progress on STDERR. It prints no value except email domains, never the part before the @. Per table it gives the row count, the PII columns, per column the count of values that hold a customer email or an IP, and per column the domains of those emails with a count each (`email_domains`). For a table that a rule or the manifest plans, it reads every row the export keeps. For a table that neither names, it reads the whole table and stops at 20,000 matched values per column. Per post type it counts the posts, the posts by non-staff authors with a role, the posts by deleted users (`deleted_authors`), the posts by role-less users (`roleless_authors`), and the exported posts with a customer email in `post_content` (`emails`). Per table, `ip_context` tells where each counted IP sits, without the value: `{"<column, or option name or meta key>": {"<context>": <n>}}`, where the context is the serialized or JSON parent key (`ip`, `last_ip`, `required`), `[array key]`, `[whole value]` or `[list item]`. A list index, an integer key below 1000000000, or a parent key with other characters than letters, digits, `_`, `.`, `/` and `-` or with 3 or more digit groups (`81_2_69`, `81.2.69`), counts as `[list item]`; an integer key from 1000000000 up (a Unix timestamp) is shown. An option name or meta key that would be a `[list item]` parent key shows as `[list item]`, in `ip_context` and in `options` and `meta_keys`, the counts of the option names and meta keys that hold customer emails or IPs; the draft drops keep the exact names. `drops` lists each `drop_meta_keys` and `drop_options` pattern of the manifest by table key (`postmeta`, `usermeta`, `termmeta`, `sitemeta`, `options`) as `{"rows": <n>, "hits": <k>}`: the rows the pattern removes from the export, summed over blogs, and how many of them hold a customer email or IP; `hits` counts customer emails and IPs only; names, phones and addresses are not counted. Use `ip_context` to choose between a drop and `allow_ip_keys`. `staff` counts the distinct users each staff role covers by role name (`{"<role>": <n>}`), plus `[direct capability]` for users with a directly granted staff capability and `[super admin]` for super admins who are staff for no other reason; a user can count under several keys. `draft` is a manifest with a mode and a note for each table the rules leave open: `none` for a PII column or a hit, else `users` or `posts` on a user or post column, else `full`. A table the manifest lists whose exported rows hold customer emails or IPs gets `"conflict": true` and the reason `manifest <mode>, but customer emails or IPs in <columns>`; the draft turns its `full` entry into `none` and keeps a `where`, `users` or `posts` entry. Review the draft before you use it.

### Verify

`wp vanish verify --manifest=<path> [--dbname=<db>]` checks an imported copy. It checks the blocked post types, the users and the rule tables, then scans every text column. It fails on an email that is not a staff user's email or login, not allowed by the manifest, not on `example.com`, `example.org` or `example.net`, and not on the site's own domain. It also fails on any IP in an IP column. In any other text column it fails on a public IPv4 address that is a whole string: the whole value, a whole serialized or JSON string (array keys included), or an item of a comma, space or newline list of IPs and CIDRs. An address after `/` or a letter, inside a longer dotted run such as `1.2.3.4.5`, or under a serialized or JSON key with `ver` at a word start (`version`, `db_version`, `_ver`, not `server_ip`) does not count. The IP check skips columns whose name contains `version`, rows whose `meta_key` or `option_name` contains `version`, `usermeta` (staff rows only), and the option rows, meta rows and columns in `allow_ip_keys`. It prints counts and email domains only: `<table>.<column>: <n> emails (<domain> <k>, ...)`, with ` by post type: <type> <k>, ...` after the `post_content` line of a posts table, and `<table>.<column>: <n> IPs (<option name or meta key> <k>, ...)`, where a label that would be a `[list item]` parent key (see Scan) prints as `[list item]`.

### Run it

Pressable and other SSH hosts: copy the plugin to a folder on the host and run it with the plugin skipped and required, so WordPress is not loaded. The export streams to STDOUT through the `mysqldump` binary, or through the bundled mysqldump-php with `--compat-mode` (needs the `pdo_mysql` PHP extension). Stream the output to your machine; write nothing on the host:

    set -o pipefail
    ssh <alias> 'cd <wp root> && wp --skip-plugins=wp-local-maker --require=<path>/wp-local-maker.php vanish export - --manifest=<path>' | gzip > vanish.sql.gz
    ssh <alias> 'cd <wp root> && wp --skip-plugins=wp-local-maker --require=<path>/wp-local-maker.php vanish scan' > scan.json

When WordPress is loaded on these hosts, `wp vanish` exits with an error.

VIP (`VIP_GO_ENV` is defined): the plugin is in the site repository and WordPress is loaded. `wp vanish` reads through `$wpdb` (from the primary on HyperDB) and asks for a READ ONLY session (a warning on STDERR when the database refuses it). The export dumps with the bundled mysqldump-php, writes `uploads/wplm/vanish-<32 hex characters>.zip` (one secret name per site, made from its salts; one entry, `vanish.sql`), and prints the file URL as its only STDOUT line. It runs no shell command. Pass the manifest as base64:

    vip @<app>.<env> --yes -- wp vanish export --manifest-json=<base64>

The file is public to anyone with its URL. Delete it after the download, and also when a later step fails:

    vip @<app>.<env> --yes -- wp vanish cleanup

Each export also deletes the file an earlier one left. Run one export per site at a time. `--dbname` is not supported on VIP.

# Support Level

**Active:** SAU/CAL is actively working on this, and we expect to continue work for the foreseeable future including keeping tested up to the most recent version of WordPress and PHP. Bug reports, feature requests, questions, and pull requests are welcome.
