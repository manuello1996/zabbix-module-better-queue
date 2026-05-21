<?php declare(strict_types = 0);

namespace Modules\BetterQueue;

use APP;
use CMenuItem;
use CRoleHelper;
use CWebUser;
use Zabbix\Core\CModule;

class Module extends CModule {
	public function init(): void {
		if (!CWebUser::checkAccess(CRoleHelper::UI_MONITORING_HOSTS)
				&& !CWebUser::checkAccess(CRoleHelper::UI_MONITORING_LATEST_DATA)) {
			return;
		}

		$monitoring = APP::Component()->get('menu.main')->find(_('Monitoring'));

		if ($monitoring !== null) {
			$monitoring->getSubMenu()->insertAfter(
				CWebUser::checkAccess(CRoleHelper::UI_MONITORING_LATEST_DATA) ? _('Latest data') : _('Hosts'),
				(new CMenuItem(_('Queue status')))->setAction('better.queue.view')
			);
		}
	}
}
