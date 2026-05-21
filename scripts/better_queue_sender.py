#!/usr/bin/env python3
"""
Collect Zabbix item queue details, group queued items by host and send per-host
queue metrics to Zabbix trapper items through history.push.

The script is intended to run centrally on the Zabbix web/frontend server. It
uses the Zabbix server queue protocol for the same queue source used by the UI,
then resolves item IDs and pushes history through the JSON-RPC API.
"""

from __future__ import annotations

import argparse
import json
import os
import socket
import struct
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any


ZABBIX_HEADER = b"ZBXD\x01"


class BetterQueueError(RuntimeError):
    pass


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Push per-host Zabbix queue metrics to trapper items."
    )
    parser.add_argument("--api-url", default=os.getenv("ZBX_API_URL", "http://localhost/zabbix/api_jsonrpc.php"))
    parser.add_argument("--api-token", default=os.getenv("ZBX_API_TOKEN"))
    parser.add_argument("--api-user", default=os.getenv("ZBX_API_USER"))
    parser.add_argument("--api-password", default=os.getenv("ZBX_API_PASSWORD"))
    parser.add_argument("--zabbix-server", default=os.getenv("ZBX_SERVER", "127.0.0.1"))
    parser.add_argument("--zabbix-port", type=int, default=int(os.getenv("ZBX_SERVER_PORT", "10051")))
    parser.add_argument("--queue-limit", type=int, default=int(os.getenv("BQ_QUEUE_LIMIT", "10000")))
    parser.add_argument("--state-file", default=os.getenv("BQ_STATE_FILE", "/var/tmp/zabbix-better-queue-state.json"))
    parser.add_argument("--count-key", default=os.getenv("BQ_COUNT_KEY", "queue.items"))
    parser.add_argument("--max-delay-key", default=os.getenv("BQ_MAX_DELAY_KEY", "queue.max_delay"))
    parser.add_argument("--oldest-check-key", default=os.getenv("BQ_OLDEST_CHECK_KEY", "queue.oldest_nextcheck"))
    parser.add_argument("--details-key", default=os.getenv("BQ_DETAILS_KEY", "queue.details"))
    parser.add_argument(
        "--details-limit-per-host",
        type=int,
        default=int(os.getenv("BQ_DETAILS_LIMIT_PER_HOST", "500")),
        help="Maximum queued item details to store per host in the text trapper item."
    )
    parser.add_argument("--no-max-delay", action="store_true")
    parser.add_argument("--no-oldest-check", action="store_true")
    parser.add_argument("--no-details", action="store_true")
    parser.add_argument("--connect-timeout", type=float, default=float(os.getenv("BQ_CONNECT_TIMEOUT", "5")))
    parser.add_argument("--read-timeout", type=float, default=float(os.getenv("BQ_READ_TIMEOUT", "30")))
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--verbose", action="store_true")

    return parser.parse_args()


def zabbix_packet(payload: dict[str, Any]) -> bytes:
    raw = json.dumps(payload, separators=(",", ":")).encode()
    return ZABBIX_HEADER + struct.pack("<Q", len(raw)) + raw


def read_zabbix_packet(sock: socket.socket) -> dict[str, Any]:
    header = read_exact(sock, 13)
    if not header.startswith(ZABBIX_HEADER):
        raise BetterQueueError("Invalid Zabbix response header.")

    length = struct.unpack("<Q", header[5:13])[0]
    payload = read_exact(sock, length)

    try:
        return json.loads(payload.decode())
    except json.JSONDecodeError as exc:
        raise BetterQueueError(f"Invalid JSON response from Zabbix server: {exc}") from exc


def read_exact(sock: socket.socket, length: int) -> bytes:
    chunks: list[bytes] = []
    remaining = length

    while remaining:
        chunk = sock.recv(remaining)
        if not chunk:
            raise BetterQueueError("Connection closed while reading Zabbix response.")

        chunks.append(chunk)
        remaining -= len(chunk)

    return b"".join(chunks)


def request_zabbix_server(
    host: str,
    port: int,
    payload: dict[str, Any],
    connect_timeout: float,
    read_timeout: float
) -> dict[str, Any]:
    with socket.create_connection((host, port), timeout=connect_timeout) as sock:
        sock.settimeout(read_timeout)
        sock.sendall(zabbix_packet(payload))
        return read_zabbix_packet(sock)


class ZabbixApi:
    def __init__(self, url: str, token: str | None, user: str | None, password: str | None, timeout: float):
        self.url = url
        self.auth = token
        self.user = user
        self.password = password
        self.timeout = timeout
        self.request_id = 1

    def login(self) -> str:
        if self.auth:
            return self.auth

        if not self.user or not self.password:
            raise BetterQueueError("Provide --api-token or --api-user and --api-password.")

        self.auth = self.call("user.login", {
            "username": self.user,
            "password": self.password
        }, with_auth=False)

        return self.auth

    def call(self, method: str, params: Any, with_auth: bool = True) -> Any:
        request: dict[str, Any] = {
            "jsonrpc": "2.0",
            "method": method,
            "params": params,
            "id": self.request_id
        }
        self.request_id += 1

        if with_auth:
            request["auth"] = self.login()

        body = json.dumps(request).encode()
        http_request = urllib.request.Request(
            self.url,
            data=body,
            headers={"Content-Type": "application/json-rpc"},
            method="POST"
        )

        try:
            with urllib.request.urlopen(http_request, timeout=self.timeout) as response:
                result = json.loads(response.read().decode())
        except urllib.error.URLError as exc:
            raise BetterQueueError(f"Zabbix API request failed: {exc}") from exc
        except json.JSONDecodeError as exc:
            raise BetterQueueError(f"Zabbix API returned invalid JSON: {exc}") from exc

        if "error" in result:
            error = result["error"]
            raise BetterQueueError(
                f"Zabbix API {method} failed: {error.get('message', 'error')} {error.get('data', '')}".strip()
            )

        return result.get("result")


def get_queue_details(args: argparse.Namespace, auth: str) -> tuple[list[dict[str, Any]], int]:
    response = request_zabbix_server(
        args.zabbix_server,
        args.zabbix_port,
        {
            "request": "queue.get",
            "sid": auth,
            "type": "details",
            "limit": args.queue_limit
        },
        args.connect_timeout,
        args.read_timeout
    )

    if response.get("response") != "success":
        raise BetterQueueError(f"queue.get failed: {response.get('info', 'unknown error')}")

    return response.get("data", []), int(response.get("total", 0))


def chunks(values: list[str], size: int) -> list[list[str]]:
    return [values[index:index + size] for index in range(0, len(values), size)]


def get_item_details(api: ZabbixApi, itemids: list[str]) -> dict[str, dict[str, str]]:
    details_by_itemid: dict[str, dict[str, str]] = {}

    for itemid_chunk in chunks(itemids, 500):
        items = api.call("item.get", {
            "output": ["itemid", "name", "key_"],
            "selectHosts": ["host"],
            "itemids": itemid_chunk,
            "webitems": True
        })
        for item in items:
            hosts = item.get("hosts") or []
            if hosts:
                details_by_itemid[str(item["itemid"])] = {
                    "host": hosts[0]["host"],
                    "name": item.get("name", ""),
                    "key": item.get("key_", "")
                }

        missing = [itemid for itemid in itemid_chunk if itemid not in details_by_itemid]
        if not missing:
            continue

        discovery_rules = api.call("discoveryrule.get", {
            "output": ["itemid", "name", "key_"],
            "selectHosts": ["host"],
            "itemids": missing
        })
        for item in discovery_rules:
            hosts = item.get("hosts") or []
            if hosts:
                details_by_itemid[str(item["itemid"])] = {
                    "host": hosts[0]["host"],
                    "name": item.get("name", ""),
                    "key": item.get("key_", "")
                }

    return details_by_itemid


def group_queue_by_host(queue_data: list[dict[str, Any]], details_by_itemid: dict[str, dict[str, str]]) -> dict[str, dict[str, Any]]:
    now = int(time.time())
    grouped: dict[str, dict[str, Any]] = {}

    for row in queue_data:
        itemid = str(row["itemid"])
        item = details_by_itemid.get(itemid)
        if item is None:
            continue

        host = item["host"]
        nextcheck = int(row["nextcheck"])
        delay = max(0, now - nextcheck)

        if host not in grouped:
            grouped[host] = {
                "count": 0,
                "max_delay": 0,
                "oldest_nextcheck": nextcheck,
                "items": []
            }

        grouped[host]["count"] += 1
        grouped[host]["max_delay"] = max(grouped[host]["max_delay"], delay)
        grouped[host]["oldest_nextcheck"] = min(grouped[host]["oldest_nextcheck"], nextcheck)
        grouped[host]["items"].append({
            "itemid": itemid,
            "name": item["name"],
            "key": item["key"],
            "nextcheck": nextcheck,
            "delay": delay
        })

    return grouped


def load_previous_hosts(path: str) -> set[str]:
    state_path = Path(path)
    if not state_path.exists():
        return set()

    try:
        data = json.loads(state_path.read_text())
    except (OSError, json.JSONDecodeError):
        return set()

    return set(data.get("hosts", []))


def save_current_hosts(path: str, hosts: set[str]) -> None:
    state_path = Path(path)
    state_path.parent.mkdir(parents=True, exist_ok=True)
    state_path.write_text(json.dumps({"hosts": sorted(hosts)}, indent=2) + "\n")


def build_details_value(metrics: dict[str, Any], limit: int) -> str:
    items = sorted(metrics.get("items", []), key=lambda item: (-item["delay"], item["name"].lower()))
    limited_items = items[:max(0, limit)]

    return json.dumps({
        "total": metrics["count"],
        "truncated": len(items) > len(limited_items),
        "items": limited_items
    }, separators=(",", ":"))


def build_history_values(args: argparse.Namespace, grouped: dict[str, dict[str, Any]], previous_hosts: set[str]) -> list[dict[str, Any]]:
    values: list[dict[str, Any]] = []
    all_hosts = set(grouped) | previous_hosts
    clock = int(time.time())

    for host in sorted(all_hosts):
        metrics = grouped.get(host, {"count": 0, "max_delay": 0, "oldest_nextcheck": 0, "items": []})

        values.append({"host": host, "key": args.count_key, "value": metrics["count"], "clock": clock})

        if not args.no_max_delay:
            values.append({"host": host, "key": args.max_delay_key, "value": metrics["max_delay"], "clock": clock})

        if not args.no_oldest_check:
            values.append({
                "host": host,
                "key": args.oldest_check_key,
                "value": metrics["oldest_nextcheck"],
                "clock": clock
            })

        if not args.no_details:
            values.append({
                "host": host,
                "key": args.details_key,
                "value": build_details_value(metrics, args.details_limit_per_host),
                "clock": clock
            })

    return values


def push_history(api: ZabbixApi, values: list[dict[str, Any]]) -> Any:
    result = api.call("history.push", values)
    if not isinstance(result, dict) or result.get("response") != "success":
        raise BetterQueueError(f"history.push failed: {result}")

    errors = [
        entry.get("error")
        for entry in result.get("data", [])
        if isinstance(entry, dict) and entry.get("error")
    ]
    if errors:
        sample = "; ".join(errors[:5])
        raise BetterQueueError(f"history.push reported {len(errors)} item error(s): {sample}")

    return result


def print_verbose_summary(
    queue_data: list[dict[str, Any]],
    total: int,
    details_by_itemid: dict[str, dict[str, str]],
    grouped: dict[str, dict[str, Any]],
    previous_hosts: set[str],
    values: list[dict[str, Any]]
) -> None:
    unresolved = len(queue_data) - len(details_by_itemid)

    print("Better Queue collector")
    print(f"  queue items loaded : {len(queue_data)}")
    print(f"  queue items total  : {total}")
    if total > len(queue_data):
        print(f"  warning            : queue total exceeds --queue-limit by {total - len(queue_data)}", file=sys.stderr)

    print(f"  resolved items     : {len(details_by_itemid)}")
    if unresolved > 0:
        print(f"  unresolved items   : {unresolved}", file=sys.stderr)

    print(f"  affected hosts     : {len(grouped)}")
    print(f"  recovery hosts     : {len(previous_hosts - set(grouped))}")
    print(f"  history.push values: {len(values)}")

    if grouped:
        print("  top hosts:")
        top_hosts = sorted(
            grouped.items(),
            key=lambda item: (-item[1]["count"], -item[1]["max_delay"], item[0].lower())
        )[:10]

        for host, metrics in top_hosts:
            print(
                f"    {host}: count={metrics['count']} "
                f"max_delay={metrics['max_delay']}s oldest_nextcheck={metrics['oldest_nextcheck']} "
                f"details={min(metrics['count'], 10)} sampled"
            )


def print_history_push_result(result: Any) -> None:
    data = result.get("data", []) if isinstance(result, dict) else []
    accepted = sum(1 for entry in data if isinstance(entry, dict) and "error" not in entry)

    print("history.push")
    print(f"  response: {result.get('response') if isinstance(result, dict) else result}")
    print(f"  accepted: {accepted}")


def main() -> int:
    args = parse_args()
    api = ZabbixApi(args.api_url, args.api_token, args.api_user, args.api_password, args.read_timeout)

    try:
        auth = api.login()
        queue_data, total = get_queue_details(args, auth)
        itemids = [str(row["itemid"]) for row in queue_data]
        details_by_itemid = get_item_details(api, itemids) if itemids else {}
        grouped = group_queue_by_host(queue_data, details_by_itemid)
        previous_hosts = load_previous_hosts(args.state_file)
        values = build_history_values(args, grouped, previous_hosts)

        if args.verbose:
            print_verbose_summary(queue_data, total, details_by_itemid, grouped, previous_hosts, values)

        if args.dry_run:
            print(json.dumps(values, indent=2))
        elif values:
            response = push_history(api, values)
            if args.verbose:
                print_history_push_result(response)
        elif args.verbose:
            print("history.push skipped: no values to push")

        if not args.dry_run:
            save_current_hosts(args.state_file, set(grouped))

        return 0

    except BetterQueueError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
