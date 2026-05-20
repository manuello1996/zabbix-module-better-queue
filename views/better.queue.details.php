<?php declare(strict_types = 0);

/**
 * @var CView $this
 * @var array $data
 */

$html_page = (new CHtmlPage())
	->setTitle(_('Queue details'))
	->setTitleSubmenu([
		'main_section' => [
			'items' => [
				(new CUrl('zabbix.php'))
					->setArgument('action', 'queue.overview')
					->getUrl() => _('Queue overview'),
				(new CUrl('zabbix.php'))
					->setArgument('action', 'queue.overview.proxy')
					->getUrl() => _('Queue overview by proxy'),
				(new CUrl('zabbix.php'))
					->setArgument('action', 'queue.details')
					->getUrl() => _('Queue details')
			]
		]
	])
	->setDocUrl(CDocHelper::getUrl(CDocHelper::QUEUE_DETAILS));

$proxy_select = (new CSelect('filter_proxyid'))
	->setValue($data['filter']['proxyid'])
	->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
	->addOption(new CSelectOption('', _('Any')))
	->addOption(new CSelectOption('0', _('No proxy')));

foreach ($data['proxies'] as $proxyid => $proxy_name) {
	$proxy_select->addOption(new CSelectOption($proxyid, $proxy_name));
}

$sort_select = (new CSelect('filter_sort'))
	->setValue($data['filter']['sort'])
	->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
	->addOption(new CSelectOption('max_delay', _('Max delay')))
	->addOption(new CSelectOption('count', _('Item count')))
	->addOption(new CSelectOption('min_nextcheck', _('Oldest scheduled check')))
	->addOption(new CSelectOption('host', _('Host')));

$sortorder_select = (new CSelect('filter_sortorder'))
	->setValue($data['filter']['sortorder'])
	->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
	->addOption(new CSelectOption(ZBX_SORT_DOWN, _('Descending')))
	->addOption(new CSelectOption(ZBX_SORT_UP, _('Ascending')));

$filter = (new CFilter())
	->addVar('action', 'queue.details')
	->setResetUrl((new CUrl('zabbix.php'))->setArgument('action', 'queue.details'))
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
				new CLabel(_('Name'), 'filter_item'),
				new CFormField(
					(new CTextBox('filter_item', $data['filter']['item']))
						->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
				)
			]),
		(new CFormGrid())
			->addClass(CFormGrid::ZBX_STYLE_FORM_GRID_LABEL_WIDTH_TRUE)
			->addItem([
				new CLabel(_('Proxy'), 'filter_proxyid'),
				new CFormField($proxy_select)
			])
			->addItem([
				new CLabel(_('Minimum delay'), 'filter_min_delay'),
				new CFormField(
					(new CTextBox('filter_min_delay', $data['filter']['min_delay']))
						->setWidth(ZBX_TEXTAREA_FILTER_SMALL_WIDTH)
						->setAttribute('placeholder', '10m, 1h, 2d')
				)
			]),
		(new CFormGrid())
			->addClass(CFormGrid::ZBX_STYLE_FORM_GRID_LABEL_WIDTH_TRUE)
			->addItem([
				new CLabel(_('Sort by'), 'filter_sort'),
				new CFormField($sort_select)
			])
			->addItem([
				new CLabel(_('Sort order'), 'filter_sortorder'),
				new CFormField($sortorder_select)
			])
	]);

$table = (new CTableInfo())->setHeader([
	_('Host'),
	_('Items'),
	_('Max delay'),
	_('Oldest scheduled check'),
	_('Proxy')
]);

foreach ($data['groups'] as $group) {
	$hostid = $group['hostid'];
	$toggle = (new CTag('button', true, '+'))
		->setAttribute('type', 'button')
		->setAttribute('aria-expanded', 'false')
		->setAttribute('data-hostid', $hostid)
		->addClass('js-bq-host-toggle')
		->addStyle('margin-right: 8px; min-width: 26px;');

	$table->addRow((new CRow([
		(new CCol([
			$toggle,
			(new CTag('strong', true, $group['host']))
		])),
		(new CCol(_s(_n('%1$s item', '%1$s items', $group['count']), $group['count']))),
		(new CCol(zbx_date2age(time() - $group['max_delay']))),
		(new CCol(zbx_date2str(DATE_TIME_FORMAT_SECONDS, $group['min_nextcheck']))),
		(new CCol($group['proxy_summary']))->addClass(ZBX_STYLE_WORDBREAK)
	]))
		->addClass('js-bq-host-header')
		->setAttribute('data-hostid', $hostid)
		->addStyle('cursor: pointer;'));

	$items_table = (new CTableInfo())->setHeader([
		_('Scheduled check'),
		_('Delayed by'),
		_('Name')
	]);

	foreach ($group['rows'] as $row) {
		$items_table->addRow([
			zbx_date2str(DATE_TIME_FORMAT_SECONDS, $row['nextcheck']),
			zbx_date2age($row['nextcheck']),
			$row['item']
		]);
	}

	$table->addRow((new CRow([
		(new CCol($items_table))->setColSpan(5)
	]))
		->addClass('js-bq-host-detail')
		->setAttribute('data-hostid', $hostid)
		->addStyle('display: none;'));
}

$collapse_script = <<<'JAVASCRIPT'
const storage_key = 'better-queue.expanded-hosts';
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
	document.querySelectorAll('.js-bq-host-header').forEach((header) => {
		if (header.dataset.hostid !== hostid) {
			return;
		}

		const toggle = header.querySelector('.js-bq-host-toggle');
		toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
		toggle.textContent = expanded ? '-' : '+';
	});

	document.querySelectorAll('.js-bq-host-detail').forEach((row) => {
		if (row.dataset.hostid === hostid) {
			row.style.display = expanded ? '' : 'none';
		}
	});
};

document.querySelectorAll('.js-bq-host-header').forEach((header) => {
	setHostExpanded(header.dataset.hostid, expanded_hosts.has(header.dataset.hostid));

	header.addEventListener('click', (event) => {
		if (event.target.closest('button') && !event.target.classList.contains('js-bq-host-toggle')) {
			return;
		}

		const hostid = header.dataset.hostid;
		const toggle = header.querySelector('.js-bq-host-toggle');
		const expanded = toggle.getAttribute('aria-expanded') === 'true';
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

(new CScriptTag($collapse_script))
	->setOnDocumentReady()
	->show();

$html_page
	->addItem($filter)
	->addItem($table);

if ($data['total_count'] != 0) {
	$html_page->addItem(
		(new CDiv())
			->addClass(ZBX_STYLE_TABLE_PAGING)
			->addItem((new CDiv())
				->addClass(ZBX_STYLE_PAGING_BTN_CONTAINER)
				->addItem((new CDiv())
					->addClass(ZBX_STYLE_TABLE_STATS)
					->addItem(_s('Displaying %1$s of %2$s loaded (%3$s found)',
						$data['filtered_count'], $data['loaded_count'], $data['total_count']
					))
				)
			)
	);
}

$html_page->show();
