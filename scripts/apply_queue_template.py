#!/usr/bin/env python3
"""
Ensure the Queue template is linked to all monitored and unmonitored Zabbix hosts.

This script is intended to run daily. It uses only the Zabbix JSON-RPC API and
does not add macros.
"""

from __future__ import annotations

import argparse
import json
import os
import sys
import urllib.error
import urllib.request
from typing import Any


class ZabbixApiError(RuntimeError):
    pass


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="Link the Queue template to all Zabbix hosts.")
    parser.add_argument("--api-url", default=os.getenv("ZBX_API_URL", "http://localhost/zabbix/api_jsonrpc.php"))
    parser.add_argument("--api-token", default=os.getenv("ZBX_API_TOKEN"))
    parser.add_argument("--api-user", default=os.getenv("ZBX_API_USER"))
    parser.add_argument("--api-password", default=os.getenv("ZBX_API_PASSWORD"))
    parser.add_argument("--template", default=os.getenv("BQ_TEMPLATE_NAME", "Queue"))
    parser.add_argument("--timeout", type=float, default=float(os.getenv("BQ_API_TIMEOUT", "30")))
    parser.add_argument("--batch-size", type=int, default=int(os.getenv("BQ_APPLY_BATCH_SIZE", "100")))
    parser.add_argument("--include-disabled", action="store_true", default=os.getenv("BQ_INCLUDE_DISABLED", "1") != "0")
    parser.add_argument("--execute", action="store_true", help="Apply changes. Without this flag the script only reports.")
    parser.add_argument("--verbose", action="store_true")

    return parser.parse_args()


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
            raise ZabbixApiError("Provide --api-token or --api-user and --api-password.")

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
            raise ZabbixApiError(f"Zabbix API request failed: {exc}") from exc
        except json.JSONDecodeError as exc:
            raise ZabbixApiError(f"Zabbix API returned invalid JSON: {exc}") from exc

        if "error" in result:
            error = result["error"]
            raise ZabbixApiError(
                f"Zabbix API {method} failed: {error.get('message', 'error')} {error.get('data', '')}".strip()
            )

        return result.get("result")


def get_template(api: ZabbixApi, template_name: str) -> dict[str, str]:
    templates = api.call("template.get", {
        "output": ["templateid", "host", "name"],
        "filter": {
            "host": [template_name]
        }
    })

    if not templates:
        templates = api.call("template.get", {
            "output": ["templateid", "host", "name"],
            "filter": {
                "name": [template_name]
            }
        })

    if not templates:
        raise ZabbixApiError(f'Template "{template_name}" was not found.')

    if len(templates) > 1:
        matches = ", ".join(f"{template['host']} ({template['templateid']})" for template in templates)
        raise ZabbixApiError(f'Template "{template_name}" is ambiguous: {matches}')

    return templates[0]


def get_hosts(api: ZabbixApi, include_disabled: bool) -> list[dict[str, Any]]:
    status = ["0", "1"] if include_disabled else ["0"]

    return api.call("host.get", {
        "output": ["hostid", "host", "name", "status"],
        "selectParentTemplates": ["templateid", "host", "name"],
        "filter": {
            "status": status
        },
        "sortfield": "host"
    })


def chunks(values: list[dict[str, Any]], size: int) -> list[list[dict[str, Any]]]:
    return [values[index:index + size] for index in range(0, len(values), size)]


def link_template(api: ZabbixApi, templateid: str, hosts: list[dict[str, Any]], batch_size: int) -> int:
    updated = 0

    for host_batch in chunks(hosts, batch_size):
        api.call("host.massadd", {
            "hosts": [{"hostid": host["hostid"]} for host in host_batch],
            "templates": [{"templateid": templateid}]
        })
        updated += len(host_batch)

    return updated


def main() -> int:
    args = parse_args()
    api = ZabbixApi(args.api_url, args.api_token, args.api_user, args.api_password, args.timeout)

    try:
        template = get_template(api, args.template)
        hosts = get_hosts(api, args.include_disabled)
        missing = [
            host for host in hosts
            if template["templateid"] not in {
                parent_template["templateid"]
                for parent_template in host.get("parentTemplates", [])
            }
        ]

        print("Queue template apply")
        print(f"  template        : {template['host']} ({template['templateid']})")
        print(f"  hosts checked   : {len(hosts)}")
        print(f"  hosts missing   : {len(missing)}")
        print(f"  mode            : {'execute' if args.execute else 'dry-run'}")

        if args.verbose and missing:
            print("  missing hosts:")
            for host in missing:
                state = "disabled" if str(host["status"]) == "1" else "enabled"
                print(f"    {host['host']} ({host['hostid']}, {state})")

        if args.execute and missing:
            updated = link_template(api, template["templateid"], missing, args.batch_size)
            print(f"  hosts updated   : {updated}")

        return 0

    except ZabbixApiError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
