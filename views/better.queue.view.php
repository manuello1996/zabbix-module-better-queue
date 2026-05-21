<?php declare(strict_types = 0);

/**
 * @var CView $this
 * @var array $data
 */

$html_page = (new CHtmlPage())
	->setTitle(_('Queue status'));

$sort_select = (new CSelect('filter_sort'))
	->setValue($data['filter']['sort'])
	->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
	->addOption(new CSelectOption('count', _('Queue items')))
	->addOption(new CSelectOption('max_delay', _('Max delay')))
	->addOption(new CSelectOption('oldest_nextcheck', _('Oldest scheduled check')))
	->addOption(new CSelectOption('lastclock', _('Last update')))
	->addOption(new CSelectOption('host', _('Host')));

$sortorder_select = (new CSelect('filter_sortorder'))
	->setValue($data['filter']['sortorder'])
	->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
	->addOption(new CSelectOption(ZBX_SORT_DOWN, _('Descending')))
	->addOption(new CSelectOption(ZBX_SORT_UP, _('Ascending')));

$filter = (new CFilter())
	->addVar('action', 'better.queue.view')
	->setResetUrl((new CUrl('zabbix.php'))->setArgument('action', 'better.queue.view'))
	->setActiveTab($data['active_tab'])
	->addFilterTab(_('Filter'), [
		(new CFormGrid())
			->addClass(CFormGrid::ZBX_STYLE_FORM_GRID_LABEL_WIDTH_TRUE)
			->addItem([
				new CLabel(_('Host'), 'filter_host'),
				new CFormField(
					(new CTextBox('filter_host', $data['filter']['host']))
						->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
						->setAttribute('autofocus', 'autofocus')
				)
			])
			->addItem([
				new CLabel(_('Minimum queue items'), 'filter_min_items'),
				new CFormField(
					(new CNumericBox('filter_min_items', $data['filter']['min_items'], 10))
						->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
				)
			]),
		(new CFormGrid())
			->addClass(CFormGrid::ZBX_STYLE_FORM_GRID_LABEL_WIDTH_TRUE)
			->addItem([
				new CLabel(_('Show empty hosts'), 'filter_show_empty'),
				new CFormField(
					(new CCheckBox('filter_show_empty', 1))
						->setUncheckedValue('0')
						->setChecked((bool) $data['filter']['show_empty'])
				)
			])
			->addItem([
				new CLabel(_('Sort by'), 'filter_sort'),
				new CFormField($sort_select)
			]),
		(new CFormGrid())
			->addClass(CFormGrid::ZBX_STYLE_FORM_GRID_LABEL_WIDTH_TRUE)
			->addItem([
				new CLabel(_('Sort order'), 'filter_sortorder'),
				new CFormField($sortorder_select)
			])
	]);

$table = (new CTableInfo())->setHeader([
	_('Host'),
	_('Queue items'),
	_('Max delay'),
	_('Oldest scheduled check'),
	_('Last update')
]);

foreach ($data['rows'] as $row) {
	$hostid = $row['hostid'];

	if ($data['can_view_hosts']) {
		$host = new CLink($row['host'], (new CUrl('zabbix.php'))
			->setArgument('action', 'host.dashboard.view')
			->setArgument('hostid', $hostid)
		);
	}
	elseif ($data['can_view_latest_data']) {
		$host = new CLink($row['host'], (new CUrl('zabbix.php'))
			->setArgument('action', 'latest.view')
			->setArgument('hostids', [$hostid])
			->setArgument('filter_set', '1')
		);
	}
	else {
		$host = $row['host'];
	}

	$max_delay = $row['max_delay'] > 0 ? zbx_date2age(time() - $row['max_delay']) : '0';
	$oldest_nextcheck = $row['oldest_nextcheck'] > 0
		? zbx_date2str(DATE_TIME_FORMAT_SECONDS, $row['oldest_nextcheck'])
		: '-';
	$last_update = $row['lastclock'] > 0
		? _s('%1$s ago', zbx_date2age($row['lastclock']))
		: '-';
	$toggle = (new CTag('button', true, $row['details'] ? '+' : ''))
		->setAttribute('type', 'button')
		->setAttribute('aria-expanded', 'false')
		->setAttribute('data-hostid', $hostid)
		->addClass('js-bq-status-toggle')
		->addStyle('margin-right: 8px; min-width: 26px;');
	$host_cell = $row['details']
		? [$toggle, $host, BR(), (new CSpan($row['host_technical']))->addClass(ZBX_STYLE_GREY)]
		: [$host, BR(), (new CSpan($row['host_technical']))->addClass(ZBX_STYLE_GREY)];

	$table->addRow((new CRow([
		(new CCol($host_cell))
			->addClass(ZBX_STYLE_WORDBREAK),
		$row['count'],
		$max_delay,
		$oldest_nextcheck,
		$last_update
	]))
		->addClass($row['details'] ? 'js-bq-status-host' : '')
		->setAttribute('data-hostid', $hostid)
		->addStyle($row['details'] ? 'cursor: pointer;' : ''));

	if (!$row['details']) {
		continue;
	}

	$details_table = (new CTableInfo())->setHeader([
		_('Scheduled check'),
		_('Delayed by'),
		_('Name')
	]);

	foreach ($row['details'] as $detail) {
		$name = $detail['key'] !== ''
			? [$detail['name'], BR(), (new CSpan($detail['key']))->addClass(ZBX_STYLE_GREY)]
			: $detail['name'];

		$details_table->addRow([
			$detail['nextcheck'] > 0 ? zbx_date2str(DATE_TIME_FORMAT_SECONDS, $detail['nextcheck']) : '-',
			$detail['delay'] > 0 ? zbx_date2age(time() - $detail['delay']) : '0',
			(new CCol($name))->addClass(ZBX_STYLE_WORDBREAK)
		]);
	}

	if ($row['details_truncated']) {
		$details_table->addRow([
			(new CCol(_s('Displaying %1$s of %2$s queued items', count($row['details']), $row['details_total'])))
				->setColSpan(3)
				->addClass(ZBX_STYLE_GREY)
		]);
	}

	$table->addRow((new CRow([
		(new CCol($details_table))->setColSpan(5)
	]))
		->addClass('js-bq-status-detail')
		->setAttribute('data-hostid', $hostid)
		->addStyle('display: none;'));
}

$toggle_script = <<<'JAVASCRIPT'
const storage_key = 'better-queue-status.expanded-hosts';
const getExpandedHosts = () => {
	try {
		return new Set(JSON.parse(localStorage.getItem(storage_key)) || []);
	}
	catch (error) {
		return new Set();
	}
};
const saveExpandedHosts = (hosts) => {
	try {
		localStorage.setItem(storage_key, JSON.stringify([...hosts]));
	}
	catch (error) {
	}
};
const expanded_hosts = getExpandedHosts();
const setHostExpanded = (hostid, expanded) => {
	document.querySelectorAll('.js-bq-status-host').forEach((header) => {
		if (header.dataset.hostid !== hostid) {
			return;
		}

		const toggle = header.querySelector('.js-bq-status-toggle');
		if (toggle !== null) {
			toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
			toggle.textContent = expanded ? '-' : '+';
		}
	});

	document.querySelectorAll('.js-bq-status-detail').forEach((row) => {
		if (row.dataset.hostid === hostid) {
			row.style.display = expanded ? '' : 'none';
		}
	});
};

document.querySelectorAll('.js-bq-status-host').forEach((header) => {
	setHostExpanded(header.dataset.hostid, expanded_hosts.has(header.dataset.hostid));

	header.addEventListener('click', (event) => {
		if (event.target.closest('a')) {
			return;
		}

		const hostid = header.dataset.hostid;
		const expanded = header.querySelector('.js-bq-status-toggle').getAttribute('aria-expanded') === 'true';
		const next_expanded = !expanded;

		setHostExpanded(hostid, next_expanded);

		if (next_expanded) {
			expanded_hosts.add(hostid);
		}
		else {
			expanded_hosts.delete(hostid);
		}

		saveExpandedHosts(expanded_hosts);
	});
});
JAVASCRIPT;

(new CScriptTag($toggle_script))
	->setOnDocumentReady()
	->show();

$html_page
	->addItem($filter)
	->addItem($table)
	->addItem(
		(new CDiv())
			->addClass(ZBX_STYLE_TABLE_PAGING)
			->addItem((new CDiv())
				->addClass(ZBX_STYLE_PAGING_BTN_CONTAINER)
				->addItem((new CDiv())
					->addClass(ZBX_STYLE_TABLE_STATS)
					->addItem(_s('Displaying %1$s hosts from collected queue data', count($data['rows'])))
				)
			)
	);

$html_page->show();
