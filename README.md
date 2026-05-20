# Better Queue

Zabbix 7.0 frontend module that replaces `/zabbix.php?action=queue.details` with a grouped queue details view.

## Features

- Groups delayed queue items by host.
- Host groups are collapsed by default, can be expanded inline and remember their expanded state.
- Shows host summaries with item count, max delay, oldest scheduled check and proxy distribution.
- Sorts hosts by max delay descending by default, with filter controls for other sort modes.
- Sorts items inside each host by largest delay first.
- Adds filters for host name, item name, proxy and minimum delay using Zabbix time units like `10m`, `1h` or `2d`.
- Keeps the stock Zabbix Queue submenu.

## Install

Copy this directory to the Zabbix frontend modules directory, usually:

```text
ui/modules/zabbix-module-better-queue
```

Then enable **Better Queue** in **Administration -> General -> Modules**.

The module intentionally registers the same `queue.details` action as the stock page. Zabbix 7.0 allows module routes to overwrite built-in routes, so the existing Queue details menu entry opens this view after the module is enabled.
