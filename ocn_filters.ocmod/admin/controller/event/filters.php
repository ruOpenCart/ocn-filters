<?php
namespace Opencart\Admin\Controller\Extension\OcnFilters\Event;

class Filters extends \Opencart\System\Engine\Controller {
	public function menuStyle(): void {
		if ($this->user->hasPermission('access','extension/ocn_filters/module/filters')) {
			$this->document->addStyle('../extension/ocn_filters/admin/view/stylesheet/menu.css?v=160');
		}
	}
}
