# Better Queue Collector

`better_queue_sender.py` runs centrally on the Zabbix web/frontend server, reads Zabbix queue details and pushes per-host trapper values through the Zabbix API `history.push` method.

## Required Zabbix Items

Add these trapper items to the hosts, preferably through a template:

```text
queue.items
queue.max_delay
queue.oldest_nextcheck
queue.details
```

Minimum required item for your requested trigger:

```text
queue.items
```

Example trigger:

```text
last(/Template Better Queue/queue.items)>100
```

## Authentication

The queue request requires a Super admin session/API token. Create an API token for a dedicated Super admin user and pass it as `ZBX_API_TOKEN`.

## Example

```sh
export ZBX_API_URL="http://localhost/zabbix/api_jsonrpc.php"
export ZBX_API_TOKEN="<api-token>"

python3 /usr/share/zabbix/modules/zabbix-module-better-queue/scripts/better_queue_sender.py \
  --zabbix-server 127.0.0.1 \
  --zabbix-port 10051 \
  --queue-limit 20000 \
  --verbose
```

Dry run:

```sh
python3 scripts/better_queue_sender.py --dry-run --verbose
```

## Windows Dev Run

From the module directory in PowerShell:

```powershell
$env:ZBX_API_URL = "http://localhost/zabbix/api_jsonrpc.php"
$env:ZBX_API_TOKEN = "<api-token>"

python .\scripts\better_queue_sender.py `
  --zabbix-server 127.0.0.1 `
  --zabbix-port 10051 `
  --queue-limit 20000 `
  --dry-run `
  --verbose
```

To send values instead of only printing them, remove `--dry-run`.

## Important

The script pushes values to the Zabbix host technical name and item key through `history.push`. It also stores previously reported hosts in a state file and pushes `0` when a host disappears from the queue, so triggers can recover.

`queue.details` is a text trapper item containing compact JSON with the queued item names, keys, scheduled check timestamps and delay seconds. It is used by the frontend **Queue status** page to show item-level details to users who do not have access to Administration queue details.

Default state file:

```text
/var/tmp/zabbix-better-queue-state.json
```

Run it every minute from cron or a systemd timer.

## Daily Template Apply

`apply_queue_template.py` ensures the `Queue` template is linked to every host. It is dry-run by default.

Linux dry run:

```sh
export ZBX_API_URL="http://localhost/zabbix/api_jsonrpc.php"
export ZBX_API_TOKEN="<api-token>"

python3 /usr/share/zabbix/modules/zabbix-module-better-queue/scripts/apply_queue_template.py --verbose
```

Linux apply:

```sh
python3 /usr/share/zabbix/modules/zabbix-module-better-queue/scripts/apply_queue_template.py --execute --verbose
```

Windows dev dry run:

```powershell
$env:ZBX_API_URL = "http://localhost/zabbix/api_jsonrpc.php"
$env:ZBX_API_TOKEN = "<api-token>"

python .\scripts\apply_queue_template.py --verbose
```

Windows dev apply:

```powershell
python .\scripts\apply_queue_template.py --execute --verbose
```

By default it includes enabled and disabled hosts. To include only enabled hosts, set:

```sh
export BQ_INCLUDE_DISABLED=0
```
