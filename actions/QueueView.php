<?php declare(strict_types = 0);

namespace Modules\BetterQueue\Actions;

use API;
use CController;
use CControllerResponseData;
use CControllerResponseFatal;
use CRoleHelper;
use CWebUser;

class QueueView extends CController {
	private const KEY_QUEUE_ITEMS = 'queue.items';
	private const KEY_QUEUE_MAX_DELAY = 'queue.max_delay';
	private const KEY_QUEUE_OLDEST_NEXTCHECK = 'queue.oldest_nextcheck';
	private const KEY_QUEUE_DETAILS = 'queue.details';

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput() {
		$fields = [
			'filter_host' => 'string',
			'filter_min_items' => 'ge 0',
			'filter_show_empty' => 'in 0,1',
			'filter_sort' => 'in count,max_delay,oldest_nextcheck,lastclock,host',
			'filter_sortorder' => 'in '.ZBX_SORT_UP.','.ZBX_SORT_DOWN,
			'filter_set' => 'in 1',
			'filter_rst' => 'in 1'
		];

		$ret = $this->validateInput($fields);

		if (!$ret) {
			$this->setResponse(new CControllerResponseFatal());
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_MONITORING_HOSTS)
			|| $this->checkAccess(CRoleHelper::UI_MONITORING_LATEST_DATA);
	}

	protected function doAction(): void {
		$filter = [
			'host' => trim($this->getInput('filter_host', '')),
			'min_items' => (int) $this->getInput('filter_min_items', 0),
			'show_empty' => (int) $this->getInput('filter_show_empty', 0),
			'sort' => $this->getInput('filter_sort', 'count'),
			'sortorder' => $this->getInput('filter_sortorder', ZBX_SORT_DOWN)
		];

		$rows = $this->prepareRows($this->getQueueItems(), $filter);

		$response = new CControllerResponseData([
			'filter' => $filter,
			'rows' => $rows,
			'can_view_hosts' => CWebUser::checkAccess(CRoleHelper::UI_MONITORING_HOSTS),
			'can_view_latest_data' => CWebUser::checkAccess(CRoleHelper::UI_MONITORING_LATEST_DATA),
			'active_tab' => $this->isFilterSet($filter) ? 1 : 0
		]);

		$response->setTitle(_('Queue status'));

		$this->setResponse($response);
	}

	private function getQueueItems(): array {
		return API::Item()->get([
			'output' => ['itemid', 'hostid', 'key_', 'name', 'lastvalue', 'lastclock'],
			'selectHosts' => ['hostid', 'host', 'name'],
			'filter' => [
				'key_' => [
					self::KEY_QUEUE_ITEMS,
					self::KEY_QUEUE_MAX_DELAY,
					self::KEY_QUEUE_OLDEST_NEXTCHECK,
					self::KEY_QUEUE_DETAILS
				]
			],
			'webitems' => true,
			'preservekeys' => true
		]);
	}

	private function prepareRows(array $items, array $filter): array {
		$rows = [];

		foreach ($items as $item) {
			$host = reset($item['hosts']);
			$hostid = $item['hostid'];

			if (!array_key_exists($hostid, $rows)) {
				$rows[$hostid] = [
					'hostid' => $hostid,
					'host' => $host['name'],
					'host_technical' => $host['host'],
					'count' => 0,
					'max_delay' => 0,
					'oldest_nextcheck' => 0,
					'lastclock' => 0,
					'details' => [],
					'details_total' => 0,
					'details_truncated' => false,
					'itemids' => []
				];
			}

			$rows[$hostid]['lastclock'] = max($rows[$hostid]['lastclock'], (int) $item['lastclock']);
			$rows[$hostid]['itemids'][$item['key_']] = $item['itemid'];

			switch ($item['key_']) {
				case self::KEY_QUEUE_ITEMS:
					$rows[$hostid]['count'] = (int) $item['lastvalue'];
					break;

				case self::KEY_QUEUE_MAX_DELAY:
					$rows[$hostid]['max_delay'] = (int) $item['lastvalue'];
					break;

				case self::KEY_QUEUE_OLDEST_NEXTCHECK:
					$rows[$hostid]['oldest_nextcheck'] = (int) $item['lastvalue'];
					break;

				case self::KEY_QUEUE_DETAILS:
					$details = $this->decodeDetails($item['lastvalue']);
					$rows[$hostid]['details'] = $details['items'];
					$rows[$hostid]['details_total'] = $details['total'];
					$rows[$hostid]['details_truncated'] = $details['truncated'];
					break;
			}
		}

		$rows = array_filter($rows, static function(array $row) use ($filter): bool {
			if ($filter['host'] !== ''
					&& stripos($row['host'], $filter['host']) === false
					&& stripos($row['host_technical'], $filter['host']) === false) {
				return false;
			}

			if (!$filter['show_empty'] && $row['count'] === 0) {
				return false;
			}

			return $row['count'] >= $filter['min_items'];
		});

		$this->sortRows($rows, $filter['sort'], $filter['sortorder']);

		return array_values($rows);
	}

	private function decodeDetails($value): array {
		$details = json_decode((string) $value, true);

		if (!is_array($details)) {
			return [
				'items' => [],
				'total' => 0,
				'truncated' => false
			];
		}

		$items = [];
		foreach (($details['items'] ?? []) as $item) {
			if (!is_array($item)) {
				continue;
			}

			$items[] = [
				'itemid' => (string) ($item['itemid'] ?? ''),
				'name' => (string) ($item['name'] ?? ''),
				'key' => (string) ($item['key'] ?? ''),
				'nextcheck' => (int) ($item['nextcheck'] ?? 0),
				'delay' => (int) ($item['delay'] ?? 0)
			];
		}

		return [
			'items' => $items,
			'total' => (int) ($details['total'] ?? count($items)),
			'truncated' => (bool) ($details['truncated'] ?? false)
		];
	}

	private function sortRows(array &$rows, string $sort, string $sortorder): void {
		uasort($rows, static function(array $left, array $right) use ($sort, $sortorder): int {
			switch ($sort) {
				case 'count':
				case 'max_delay':
				case 'oldest_nextcheck':
				case 'lastclock':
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

	private function isFilterSet(array $filter): bool {
		return $filter['host'] !== ''
			|| $filter['min_items'] !== 0
			|| $filter['show_empty'] !== 0
			|| $filter['sort'] !== 'count'
			|| $filter['sortorder'] !== ZBX_SORT_DOWN;
	}
}
