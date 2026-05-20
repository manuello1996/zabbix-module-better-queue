<?php declare(strict_types = 0);

namespace Modules\BetterQueue\Actions;

use API;
use CArrayHelper;
use CController;
use CControllerResponseData;
use CControllerResponseFatal;
use CRoleHelper;
use CSessionHelper;
use CSettingsHelper;
use CZabbixServer;

class QueueDetails extends CController {
	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput() {
		$fields = [
			'filter_host' => 'string',
			'filter_item' => 'string',
			'filter_proxyid' => 'string',
			'filter_min_delay' => 'string',
			'filter_sort' => 'in host,count,max_delay,min_nextcheck',
			'filter_sortorder' => 'in '.ZBX_SORT_UP.','.ZBX_SORT_DOWN,
			'filter_set' => 'in 1',
			'filter_rst' => 'in 1'
		];

		$ret = $this->validateInput($fields);

		if ($ret && $this->hasInput('filter_proxyid')) {
			$proxyid = $this->getInput('filter_proxyid');
			$ret = ($proxyid === '' || $proxyid === '0' || ctype_digit($proxyid));
		}

		if ($ret && $this->hasInput('filter_min_delay')) {
			$min_delay = trim($this->getInput('filter_min_delay'));
			$ret = ($min_delay === '' || timeUnitToSeconds($min_delay) !== null);
		}

		if (!$ret) {
			$this->setResponse(new CControllerResponseFatal());
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_ADMINISTRATION_QUEUE);
	}

	protected function doAction(): void {
		global $ZBX_SERVER, $ZBX_SERVER_PORT;

		$filter = [
			'host' => trim($this->getInput('filter_host', '')),
			'item' => trim($this->getInput('filter_item', '')),
			'proxyid' => $this->getInput('filter_proxyid', ''),
			'min_delay' => trim($this->getInput('filter_min_delay', '')),
			'min_delay_seconds' => 0,
			'sort' => $this->getInput('filter_sort', 'max_delay'),
			'sortorder' => $this->getInput('filter_sortorder', ZBX_SORT_DOWN)
		];
		$filter['min_delay_seconds'] = $filter['min_delay'] === '' ? 0 : (int) timeUnitToSeconds($filter['min_delay']);

		$zabbix_server = new CZabbixServer($ZBX_SERVER, $ZBX_SERVER_PORT,
			timeUnitToSeconds(CSettingsHelper::get(CSettingsHelper::CONNECT_TIMEOUT)),
			timeUnitToSeconds(CSettingsHelper::get(CSettingsHelper::SOCKET_TIMEOUT)), ZBX_SOCKET_BYTES_LIMIT
		);

		$queue_data = $zabbix_server->getQueue(CZabbixServer::QUEUE_DETAILS, CSessionHelper::getId(),
			CSettingsHelper::get(CSettingsHelper::SEARCH_LIMIT)
		);

		$items = [];
		$hosts = [];
		$proxies = [];

		if ($zabbix_server->getError()) {
			$queue_data = [];

			error($zabbix_server->getError());
			show_error_message(_('Cannot display item queue.'));
		}
		else {
			$queue_data = array_column($queue_data, null, 'itemid');

			if ($queue_data) {
				$items = CArrayHelper::renameObjectsKeys(API::Item()->get([
					'output' => ['hostid', 'name_resolved'],
					'selectHosts' => ['name'],
					'itemids' => array_keys($queue_data),
					'webitems' => true,
					'preservekeys' => true
				]), ['name_resolved' => 'name']);

				if (count($queue_data) != count($items)) {
					$items += API::DiscoveryRule()->get([
						'output' => ['hostid', 'name'],
						'selectHosts' => ['name'],
						'itemids' => array_diff(array_keys($queue_data), array_keys($items)),
						'preservekeys' => true
					]);
				}

				$hosts = API::Host()->get([
					'output' => ['proxyid', 'assigned_proxyid'],
					'hostids' => array_unique(array_column($items, 'hostid')),
					'preservekeys' => true
				]);

				$proxyids = array_flip(array_merge(array_column($hosts, 'proxyid'),
					array_column($hosts, 'assigned_proxyid'))
				);
				unset($proxyids[0]);

				$proxies = $proxyids
					? API::Proxy()->get([
						'output' => ['proxyid', 'name'],
						'proxyids' => array_keys($proxyids),
						'preservekeys' => true
					])
					: [];
			}
		}

		$groups = $this->prepareGroups($queue_data, $items, $hosts, $proxies, $filter);
		$total_count = $zabbix_server->getTotalCount();

		$response = new CControllerResponseData([
			'filter' => $filter,
			'proxies' => $this->getProxyFilterOptions($proxies),
			'groups' => $groups,
			'loaded_count' => count($queue_data),
			'filtered_count' => array_sum(array_column($groups, 'count')),
			'total_count' => $total_count == null ? 0 : $total_count,
			'active_tab' => $this->isFilterSet($filter) ? 1 : 0
		]);

		$response->setTitle(_('Queue'));

		$this->setResponse($response);
	}

	private function prepareGroups(array $queue_data, array $items, array $hosts, array $proxies, array $filter): array {
		$groups = [];
		$now = time();

		foreach ($queue_data as $itemid => $item_queue_data) {
			if (!array_key_exists($itemid, $items)) {
				continue;
			}

			$item = $items[$itemid];
			$host = reset($item['hosts']);
			$host_name = $host['name'];
			$item_host = $hosts[$item['hostid']];
			$proxyid = $this->getHostProxyId($item_host, $proxies);
			$proxy_name = $proxyid !== '0' ? $proxies[$proxyid]['name'] : _('Proxy is not assigned yet.');
			$delay = max(0, $now - (int) $item_queue_data['nextcheck']);

			if (!$this->matchesFilter($host_name, $item['name'], $proxyid, $delay, $filter)) {
				continue;
			}

			$hostid = $item['hostid'];
			if (!array_key_exists($hostid, $groups)) {
				$groups[$hostid] = [
					'hostid' => $hostid,
					'host' => $host_name,
					'count' => 0,
					'max_delay' => 0,
					'min_nextcheck' => null,
					'proxy_counts' => [],
					'proxy_summary' => '',
					'rows' => []
				];
			}

			$groups[$hostid]['count']++;
			$groups[$hostid]['max_delay'] = max($groups[$hostid]['max_delay'], $delay);
			$groups[$hostid]['min_nextcheck'] = $groups[$hostid]['min_nextcheck'] === null
				? (int) $item_queue_data['nextcheck']
				: min($groups[$hostid]['min_nextcheck'], (int) $item_queue_data['nextcheck']);

			if (!array_key_exists($proxyid, $groups[$hostid]['proxy_counts'])) {
				$groups[$hostid]['proxy_counts'][$proxyid] = [
					'name' => $proxyid === '0' ? _('No proxy') : $proxy_name,
					'count' => 0
				];
			}
			$groups[$hostid]['proxy_counts'][$proxyid]['count']++;

			$groups[$hostid]['rows'][] = [
				'nextcheck' => (int) $item_queue_data['nextcheck'],
				'delay' => $delay,
				'item' => $item['name'],
				'proxyid' => $proxyid,
				'proxy' => $proxy_name
			];
		}

		foreach ($groups as &$group) {
			$proxy_summary = [];

			foreach ($group['proxy_counts'] as $proxy) {
				$proxy_summary[] = $proxy['count'] > 1
					? _s('%1$s (%2$s)', $proxy['name'], $proxy['count'])
					: $proxy['name'];
			}

			$group['proxy_summary'] = implode(', ', $proxy_summary);

			usort($group['rows'], static function(array $left, array $right): int {
				return $right['delay'] <=> $left['delay'];
			});
		}
		unset($group);

		$this->sortGroups($groups, $filter['sort'], $filter['sortorder']);

		return array_values($groups);
	}

	private function sortGroups(array &$groups, string $sort, string $sortorder): void {
		uasort($groups, static function(array $left, array $right) use ($sort, $sortorder): int {
			switch ($sort) {
				case 'count':
				case 'max_delay':
				case 'min_nextcheck':
					$result = $left[$sort] <=> $right[$sort];
					break;

				case 'host':
				default:
					$result = strcasecmp($left['host'], $right['host']);
					break;
			}

			if ($result !== 0) {
				return $sortorder === ZBX_SORT_DOWN ? -$result : $result;
			}

			return strcasecmp($left['host'], $right['host']);
		});
	}

	private function getHostProxyId(array $host, array $proxies): string {
		if (array_key_exists($host['proxyid'], $proxies)) {
			return (string) $host['proxyid'];
		}

		if (array_key_exists($host['assigned_proxyid'], $proxies)) {
			return (string) $host['assigned_proxyid'];
		}

		return '0';
	}

	private function matchesFilter(string $host, string $item, string $proxyid, int $delay, array $filter): bool {
		if ($filter['host'] !== '' && stripos($host, $filter['host']) === false) {
			return false;
		}

		if ($filter['item'] !== '' && stripos($item, $filter['item']) === false) {
			return false;
		}

		if ($filter['proxyid'] !== '' && $filter['proxyid'] !== $proxyid) {
			return false;
		}

		return $delay >= $filter['min_delay_seconds'];
	}

	private function getProxyFilterOptions(array $proxies): array {
		$options = [];

		foreach ($proxies as $proxyid => $proxy) {
			$options[(string) $proxyid] = $proxy['name'];
		}

		asort($options, SORT_NATURAL | SORT_FLAG_CASE);

		return $options;
	}

	private function isFilterSet(array $filter): bool {
		return $filter['host'] !== ''
			|| $filter['item'] !== ''
			|| $filter['proxyid'] !== ''
			|| $filter['min_delay'] !== ''
			|| $filter['sort'] !== 'max_delay'
			|| $filter['sortorder'] !== ZBX_SORT_DOWN;
	}
}
